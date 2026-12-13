<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Inventory\InventoryException;
use App\Ledger\PostingException;
use App\Models\Item;
use App\Models\PurchaseBill;
use App\Models\PurchaseBillLine;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Purchasing\PurchaseReturnService;
use App\Purchasing\PurchasingException;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseReturnController extends Controller
{
    public function index(): Response
    {
        $returns = PurchaseReturn::with(['supplier:id,code,name'])
            ->orderByDesc('return_date')->orderByDesc('id')->paginate(20)->withQueryString()
            ->through(fn (PurchaseReturn $r) => [
                'id' => $r->id, 'number' => $r->number, 'date' => $r->return_date->toDateString(),
                'supplier' => $r->supplier->name, 'total' => (float) $r->total, 'status' => $r->status,
            ]);

        return Inertia::render('purchase/returns/index', ['returns' => $returns]);
    }

    public function create(TenantManager $tenant): Response
    {
        $base = $tenant->get()->base_currency;
        $bills = PurchaseBill::where('status', 'posted')->whereNotNull('goods_receipt_id')
            ->with(['lines' => fn ($q) => $q->whereNotNull('item_id')->whereColumn('returned_qty', '<', 'quantity'), 'goodsReceipt:id,warehouse_id'])
            ->orderByDesc('bill_date')->get()
            ->filter(fn ($b) => $b->lines->isNotEmpty())
            ->map(fn (PurchaseBill $b) => [
                'id' => $b->id, 'supplier_id' => $b->supplier_id, 'number' => $b->number,
                'warehouse_id' => $b->goodsReceipt?->warehouse_id,
                // A rupee bill's lines come off the Khata at the bill's own price.
                'priced' => ! $b->currency || $b->currency === $base,
                'lines' => $b->lines->map(fn ($l) => [
                    'id' => $l->id, 'item_id' => $l->item_id, 'remaining' => round((float) $l->quantity - (float) $l->returned_qty, 4),
                    'rate' => (float) $l->quantity > 0 ? round((float) $l->amount / (float) $l->quantity, 4) : (float) $l->rate,
                ])->values(),
            ])->values();

        // A switched-off supplier or maal still appears when one of its bills can
        // still be returned against — switching off must not block a return.
        $billSuppliers = $bills->pluck('supplier_id')->unique()->values()->all();
        $billItems = $bills->flatMap(fn ($b) => collect($b['lines'])->pluck('item_id'))->unique()->values()->all();

        return Inertia::render('purchase/returns/create', [
            'suppliers' => Supplier::where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $billSuppliers))
                ->orderBy('code')->get(['id', 'code', 'name']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'items' => Item::where('tracks_inventory', true)
                ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $billItems))
                ->orderBy('code')->get(['id', 'code', 'name']),
            'bills' => $bills,
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request, PurchaseReturnService $service, TenantManager $tenant): RedirectResponse
    {
        $scoped = fn (string $t) => Rule::exists($t, 'id')->where('company_id', $tenant->id());
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', $scoped('suppliers')],
            'purchase_bill_id' => ['nullable', 'integer', $scoped('purchase_bills')],
            'warehouse_id' => ['required', 'integer', $scoped('warehouses')],
            'return_date' => ['required', 'date'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'memo' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'integer', $scoped('items')],
            'lines.*.purchase_bill_line_id' => ['nullable', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ], [], [
            // Plain names for the fields the shared validation file doesn't name.
            'purchase_bill_id' => 'Bill',
            'return_date' => 'Tareekh',
            'tax_amount' => 'Tax',
        ]);

        // The bill (and every bill line) must belong to THIS supplier: a return
        // lowers that bill's Baqi, so it must never land on someone else's bill.
        $billId = $validated['purchase_bill_id'] ?? null;
        if ($billId) {
            $bill = PurchaseBill::find($billId);
            if (! $bill || (int) $bill->supplier_id !== (int) $validated['supplier_id'] || $bill->status !== 'posted') {
                return back()->withErrors(['purchase_bill_id' => 'Yeh bill is supplier ka nahi — sahi bill chunein.'])->withInput();
            }
        }
        $lineIds = collect($validated['lines'])->pluck('purchase_bill_line_id')->filter()->unique();
        if ($lineIds->isNotEmpty() && ! $billId) {
            return back()->withErrors(['lines' => 'Wapsi ki koi cheez is bill ki nahi — screen dobara khol kar bharein.'])->withInput();
        }
        if ($billId) {
            // With a bill chosen, every line is one of ITS lines and keeps that line's
            // maal — so a return is never bigger than what the bill had.
            $billLines = PurchaseBillLine::where('purchase_bill_id', $billId)->whereIn('id', $lineIds)->get()->keyBy('id');
            foreach ($validated['lines'] as $line) {
                $lineId = $line['purchase_bill_line_id'] ?? null;
                if (! $lineId) {
                    return back()->withErrors(['lines' => 'Bill chuna hai to har cheez usi bill se chunein. Bill se bahar ka maal "Bina bill ke" alag wapsi mein likhein.'])->withInput();
                }
                if (! $billLines->has($lineId) || (int) $billLines[$lineId]->item_id !== (int) $line['item_id']) {
                    return back()->withErrors(['lines' => 'Wapsi ki koi cheez is bill ki nahi — screen dobara khol kar bharein.'])->withInput();
                }
            }
        }

        try {
            // Draft + post in ONE transaction: if posting fails (e.g. the goods are no
            // longer in stock), the draft rolls back too — no numberless "Adhoora" return.
            $return = DB::transaction(function () use ($validated, $tenant, $service) {
                $return = PurchaseReturn::create([
                    'company_id' => $tenant->id(),
                    'supplier_id' => $validated['supplier_id'],
                    'purchase_bill_id' => $validated['purchase_bill_id'] ?? null,
                    'warehouse_id' => $validated['warehouse_id'],
                    'return_date' => $validated['return_date'],
                    'tax_amount' => $validated['tax_amount'] ?? 0,
                    'memo' => $validated['memo'] ?? null,
                    'status' => 'draft',
                    'created_by' => optional(auth()->user())->id,
                ]);
                foreach ($validated['lines'] as $line) {
                    $return->lines()->create([
                        'company_id' => $tenant->id(),
                        'purchase_bill_line_id' => $line['purchase_bill_line_id'] ?? null,
                        'item_id' => $line['item_id'],
                        'quantity' => $line['quantity'],
                        'rate' => 0,
                        'amount' => 0,
                    ]);
                }

                return $service->post($return);
            });
        } catch (PurchasingException|InventoryException|PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return redirect()->route('purchase.returns.show', $return)->with('success', "Supplier ko wapsi {$return->number} darj ho gayi.");
    }

    public function show(PurchaseReturn $return): Response
    {
        $return->load(['supplier:id,code,name', 'warehouse:id,code,name', 'bill:id,number', 'lines.item:id,code,name', 'reversalJournal:id,number']);

        return Inertia::render('purchase/returns/show', [
            'purchaseReturn' => [
                'id' => $return->id, 'number' => $return->number, 'date' => $return->return_date->toDateString(),
                'supplier' => $return->supplier->code.' — '.$return->supplier->name,
                'warehouse' => $return->warehouse->code.' — '.$return->warehouse->name,
                'bill' => $return->bill?->number, 'status' => $return->status,
                'subtotal' => (float) $return->subtotal, 'tax_amount' => (float) $return->tax_amount, 'total' => (float) $return->total,
                'journal_id' => $return->journal_id, 'reversal_journal_id' => $return->reversal_journal_id, 'reversal_journal' => $return->reversalJournal?->number,
                'can_reverse' => $return->isPosted(),
                'lines' => $return->lines->map(fn ($l) => ['item' => $l->item->code.' — '.$l->item->name, 'quantity' => (float) $l->quantity, 'cost' => (float) $l->cost]),
            ],
        ]);
    }

    public function reverse(PurchaseReturn $return, PurchaseReturnService $service): RedirectResponse
    {
        try {
            $service->reverse($return);
        } catch (InventoryException $e) {
            return back()->withErrors(['reversal' => 'Wapsi cancel nahi ho sakti — '.$e->getMessage()]);
        } catch (PurchasingException|PostingException $e) {
            return back()->withErrors(['reversal' => $e->getMessage()]);
        }

        return back()->with('success', 'Wapsi cancel ho gayi.');
    }
}
