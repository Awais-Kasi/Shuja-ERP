<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Inventory\InventoryException;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\ExchangeRate;
use App\Models\GoodsReceipt;
use App\Models\PurchaseBill;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Payments\BillPayments;
use App\Payments\PaymentException;
use App\Purchasing\PurchaseBillService;
use App\Purchasing\PurchasingException;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseBillController extends Controller
{
    public function index(Request $request): Response
    {
        // Filters stay in the URL (?q=&from=&to=) so the pager keeps them.
        $q = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 100) : '';
        $from = $this->dateFilter($request, 'from');
        $to = $this->dateFilter($request, 'to');

        $bills = PurchaseBill::query()
            ->with('supplier:id,code,name')
            ->withPostedReturns()
            ->when($q !== '', function ($query) use ($q) {
                // LOWER(..) LIKE works the same on Postgres and SQLite (like global search).
                $needle = '%'.mb_strtolower($q).'%';
                $query->where(fn ($w) => $w
                    ->whereRaw('LOWER(number) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(supplier_invoice_no) LIKE ?', [$needle])
                    ->orWhereHas('supplier', fn ($s) => $s
                        ->whereRaw('LOWER(name) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(code) LIKE ?', [$needle])));
            })
            ->when($from, fn ($query) => $query->whereDate('bill_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('bill_date', '<=', $to))
            ->orderByDesc('bill_date')->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (PurchaseBill $b) => [
                'id' => $b->id,
                'number' => $b->number,
                'supplier_invoice_no' => $b->supplier_invoice_no,
                'date' => $b->bill_date->toDateString(),
                'supplier' => $b->supplier->name,
                'status' => $b->status,
                'total' => (float) $b->total,
                // Net of goods sent back, so it matches the Khata.
                'balance' => $b->status === 'posted' ? round($b->balanceDue(), 2) : 0.0,
            ]);

        return Inertia::render('purchase/bills/index', [
            'bills' => $bills,
            'filters' => ['q' => $q, 'from' => $from, 'to' => $to],
        ]);
    }

    /** A real Y-m-d date from the query string, or null when missing/garbled. */
    private function dateFilter(Request $request, string $key): ?string
    {
        $value = $request->query($key);
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    public function create(Request $request, TenantManager $tenant): Response|RedirectResponse
    {
        $prefill = null;
        $grnId = $request->integer('goods_receipt_id') ?: null;
        if ($grnId) {
            $grn = GoodsReceipt::with('lines.item:id,code,name', 'supplier:id,name')->find($grnId);
            // An old link / second tab must not open a bill form for a receipt that
            // is already billed or was cancelled.
            if ($grn && (! $grn->isPosted() || $grn->billed)) {
                $billNo = PurchaseBill::where('goods_receipt_id', $grn->id)->where('status', 'posted')->value('number');

                return redirect()->route('purchase.receipts.show', $grn)->with('error', $grn->isCancelled()
                    ? "Maal-aamad {$grn->number} cancel ho chuki hai — is ka bill nahi ban sakta."
                    : ($billNo ? "Maal-aamad {$grn->number} ka bill {$billNo} pehle hi ban chuka hai." : "Maal-aamad {$grn->number} ka bill pehle hi ban chuka hai."));
            }
            if ($grn) {
                $prefill = [
                    'goods_receipt_id' => $grn->id,
                    'receipt_number' => $grn->number,
                    'supplier_id' => $grn->supplier_id,
                    'supplier_name' => $grn->supplier?->name,
                    'lines' => $grn->lines->map(fn ($l) => [
                        'item_id' => $l->item_id,
                        'item_label' => $l->item->code.' — '.$l->item->name,
                        'quantity' => (float) $l->quantity,
                        'rate' => (float) $l->rate,
                    ])->values(),
                ];
            }
        }

        return Inertia::render('purchase/bills/create', [
            'suppliers' => Supplier::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'unbilledReceipts' => GoodsReceipt::where('status', 'posted')->where('billed', false)->with('supplier:id,name')
                ->orderByDesc('id')->get(['id', 'number', 'supplier_id'])
                ->map(fn ($g) => ['id' => $g->id, 'label' => $g->number.' · '.$g->supplier->name]),
            'accounts' => Account::where('is_group', false)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($a) => ['id' => $a->id, 'label' => $a->code.' — '.$a->name]),
            'prefill' => $prefill,
            'today' => now()->toDateString(),
            ...$this->currencyProps($tenant),
        ]);
    }

    /** Base currency plus the latest known rate for each foreign currency, for the form. */
    private function currencyProps(TenantManager $tenant): array
    {
        $base = $tenant->get()->base_currency;
        $rates = [$base => 1.0];
        foreach (ExchangeRate::where('base_code', $base)->orderByDesc('rate_date')->orderByDesc('id')->get(['quote_code', 'rate']) as $r) {
            $rates[$r->quote_code] ??= (float) $r->rate;
        }

        return ['baseCurrency' => $base, 'currencies' => array_keys($rates), 'rates' => $rates];
    }

    public function store(Request $request, PurchaseBillService $service, TenantManager $tenant): RedirectResponse
    {
        // Every id must be one of THIS company's records.
        $scoped = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $tenant->id());
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', $scoped('suppliers')],
            'goods_receipt_id' => ['nullable', 'integer', $scoped('goods_receipts')],
            'bill_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:bill_date'],
            'supplier_invoice_no' => ['nullable', 'string', 'max:100'],
            'currency' => ['nullable', 'string', 'size:3'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'memo' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['nullable', 'integer', $scoped('items')],
            'lines.*.account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())->where('is_group', false)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            // 0 is allowed for a free (bonus) line; the bill total must still be above 0.
            'lines.*.rate' => ['required', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ], [], [
            'supplier_id' => 'Supplier',
            'goods_receipt_id' => 'Maal-aamad',
            'bill_date' => 'Bill ki tareekh',
            'due_date' => 'Paisa dene ki tareekh',
            'tax_amount' => 'Tax',
            'lines' => 'Maal',
            'lines.*.item_id' => 'Maal',
            'lines.*.quantity' => 'Tadaad',
            'lines.*.rate' => 'Rate',
        ]);

        $base = $tenant->get()->base_currency;
        $currency = $validated['currency'] ?? $base;
        $fxRate = $currency === $base ? 1 : ($validated['fx_rate'] ?? 1);

        $bill = DB::transaction(function () use ($validated, $tenant, $currency, $fxRate) {
            $bill = PurchaseBill::create([
                'company_id' => $tenant->id(),
                'supplier_id' => $validated['supplier_id'],
                'goods_receipt_id' => $validated['goods_receipt_id'] ?? null,
                'bill_date' => $validated['bill_date'],
                'due_date' => $validated['due_date'] ?? null,
                'supplier_invoice_no' => $validated['supplier_invoice_no'] ?? null,
                'currency' => $currency,
                'fx_rate' => $fxRate,
                'tax_amount' => $validated['tax_amount'] ?? 0,
                'status' => 'draft',
                'memo' => $validated['memo'] ?? null,
            ]);

            foreach ($validated['lines'] as $line) {
                $bill->lines()->create([
                    'company_id' => $tenant->id(),
                    'item_id' => $line['item_id'] ?? null,
                    'account_id' => $line['account_id'] ?? null,
                    'quantity' => $line['quantity'],
                    'rate' => $line['rate'],
                    'amount' => round($line['quantity'] * $line['rate'], 4),
                    'description' => $line['description'] ?? null,
                ]);
            }

            return $bill;
        });

        try {
            $service->post($bill);
        } catch (PurchasingException|InventoryException|PostingException $e) {
            $bill->delete();

            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return redirect()->route('purchase.bills.show', $bill)->with('success', "Bill {$bill->number} pakka ho gaya.");
    }

    /**
     * "Galti? Bill cancel karein". With cancel_receipt the bill's maal-aamad is
     * cancelled too (goods leave the godown) — together that undoes a whole Nai
     * Khareed; undo_payments also undoes a Paisa Diya made only for this bill.
     */
    public function cancel(Request $request, PurchaseBill $bill, PurchaseBillService $service): RedirectResponse
    {
        $cancelReceipt = $request->boolean('cancel_receipt');
        try {
            $result = $service->cancel($bill, $request->boolean('undo_payments'), $cancelReceipt);
        } catch (InventoryException $e) {
            // Only the "maal bhi wapas" part failed: the goods were used / sold.
            $receiptNo = $bill->goodsReceipt()->value('number');

            return back()->with('error', $cancelReceipt
                ? "Bill cancel nahi hua — maal-aamad {$receiptNo} ka maal stock se nahi nikal saka ({$e->getMessage()}). Maal istemal ya farokht ho chuka hai to \"Maal-aamad bhi cancel karein\" ka nishan hata kar sirf bill cancel karein."
                : 'Bill cancel nahi hua — '.$e->getMessage());
        } catch (PurchasingException|PaymentException|PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        $parts = ["Bill {$bill->number} cancel ho gaya."];
        $parts[] = $result['receipt']
            ? "Maal-aamad {$result['receipt']} bhi cancel ho gayi — maal stock se nikal gaya."
            : ($bill->goods_receipt_id ? 'Maal godown mein hi hai — us ka naya bill ban sakta hai.' : '');
        if ($result['reversed'] !== []) {
            $parts[] = 'Adaigi '.implode(', ', $result['reversed']).' bhi wapas ho gayi.';
        }
        $freed = round($result['freed'], 2);
        if ($freed > 0.005) {
            // Freed money first pays the supplier's other open bills; the rest stays as advance.
            $applied = min($freed, round($result['applied'] ?? 0, 2));
            $left = round($freed - $applied, 2);
            $parts[] = match (true) {
                $left <= 0.005 => 'Is bill par diya Rs '.number_format($freed, 0).' supplier ke doosre baqi bill(on) mein lag gaya.',
                $applied > 0.005 => 'Is bill par diya Rs '.number_format($freed, 0).' mein se Rs '.number_format($applied, 0).' doosre baqi bill mein lag gaya, Rs '.number_format($left, 0).' supplier ke paas advance (peshgi) hai.',
                default => 'Is bill par diya Rs '.number_format($freed, 0).' supplier ke paas advance (peshgi) ban kar raha — agle bill mein lag jayega.',
            };
        }

        return redirect()->route('purchase.bills.show', $bill)->with('success', trim(implode(' ', array_filter($parts))));
    }

    public function show(PurchaseBill $bill): Response
    {
        $bill->load(['supplier:id,code,name', 'lines.item:id,code,name', 'lines.account:id,code,name', 'cancelJournal:id,number', 'goodsReceipt:id,number,status,warehouse_id']);

        return Inertia::render('purchase/bills/show', [
            'bill' => [
                'id' => $bill->id,
                'number' => $bill->number,
                'supplier_invoice_no' => $bill->supplier_invoice_no,
                'date' => $bill->bill_date->toDateString(),
                'due_date' => $bill->due_date?->toDateString(),
                'supplier' => $bill->supplier->code.' — '.$bill->supplier->name,
                'status' => $bill->status,
                'currency' => $bill->currency,
                'fx_rate' => (float) $bill->fx_rate,
                'subtotal' => (float) $bill->subtotal,
                'tax_amount' => (float) $bill->tax_amount,
                'total' => (float) $bill->total,
                'supplier_id' => $bill->supplier_id,
                // Paid so far and what is still owed (net of goods sent back) — the Khata's view.
                'amount_paid' => round((float) $bill->amount_paid, 2),
                'balance' => $bill->isPosted() ? round($bill->balanceDue(), 2) : 0.0,
                'journal_id' => $bill->journal_id,
                // "Galti? Bill cancel karein": what the dialog needs to say.
                'can_cancel' => $bill->isPosted(),
                'cancelled_at' => $bill->cancelled_at?->toDateString(),
                'cancel_journal_id' => $bill->cancel_journal_id,
                'cancel_journal' => $bill->cancelJournal?->number,
                'open_returns' => $bill->returns()->where('status', 'posted')->pluck('number'),
                'payments' => $bill->isPosted() ? BillPayments::ownPayments($bill) : [],
                'receipt' => $bill->goodsReceipt ? [
                    'id' => $bill->goodsReceipt->id,
                    'number' => $bill->goodsReceipt->number,
                    'status' => $bill->goodsReceipt->status,
                    // Are all its goods still in the godown? Then "maal bhi wapas" can be ticked by default.
                    'goods_in_stock' => $this->receiptGoodsInStock($bill->goodsReceipt),
                ] : null,
                'lines' => $bill->lines->map(fn ($l) => [
                    'label' => $l->item ? $l->item->code.' — '.$l->item->name : ($l->account ? $l->account->code.' — '.$l->account->name : '—'),
                    'quantity' => (float) $l->quantity,
                    'rate' => (float) $l->rate,
                    'amount' => (float) $l->amount,
                ]),
            ],
        ]);
    }

    /** True when every item of the receipt is still in its godown in at least the received quantity. */
    private function receiptGoodsInStock(GoodsReceipt $grn): bool
    {
        $needed = $grn->lines()->get(['item_id', 'quantity'])
            ->groupBy('item_id')->map(fn ($ls) => (float) $ls->sum('quantity'));
        if ($needed->isEmpty()) {
            return false;
        }
        $onHand = StockBalance::where('warehouse_id', $grn->warehouse_id)->whereIn('item_id', $needed->keys())
            ->pluck('quantity', 'item_id');

        return $needed->every(fn ($qty, $itemId) => (float) ($onHand[$itemId] ?? 0) + 1e-9 >= $qty);
    }
}
