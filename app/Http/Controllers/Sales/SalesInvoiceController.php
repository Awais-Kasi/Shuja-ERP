<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Inventory\InventoryException;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\Item;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use App\Payments\BillPayments;
use App\Payments\PaymentException;
use App\Payments\PaymentService;
use App\Sales\SalesException;
use App\Sales\SalesInvoiceService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SalesInvoiceController extends Controller
{
    public function index(Request $request): Response
    {
        // Filters stay in the URL (?q=&from=&to=) so the pager keeps them.
        $q = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 100) : '';
        $from = $this->dateFilter($request, 'from');
        $to = $this->dateFilter($request, 'to');

        $invoices = SalesInvoice::query()
            ->with('customer:id,code,name')
            ->withPostedReturns()
            ->when($q !== '', function ($query) use ($q) {
                // LOWER(..) LIKE works the same on Postgres and SQLite (like global search).
                $needle = '%'.mb_strtolower($q).'%';
                $query->where(fn ($w) => $w
                    ->whereRaw('LOWER(number) LIKE ?', [$needle])
                    ->orWhereHas('customer', fn ($c) => $c
                        ->whereRaw('LOWER(name) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(code) LIKE ?', [$needle])));
            })
            ->when($from, fn ($query) => $query->whereDate('invoice_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('invoice_date', '<=', $to))
            ->orderByDesc('invoice_date')->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (SalesInvoice $i) => [
                'id' => $i->id,
                'number' => $i->number,
                'date' => $i->invoice_date->toDateString(),
                'customer' => $i->customer->name,
                'status' => $i->status,
                'total' => (float) $i->total,
                // Net of goods taken back, so it matches the Khata.
                'balance' => $i->status === 'posted' ? round($i->balanceDue(), 2) : 0.0,
            ]);

        return Inertia::render('sales/invoices/index', [
            'invoices' => $invoices,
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

    public function create(Request $request, TenantManager $tenant): Response
    {
        $prefill = null;
        $soId = $request->integer('sales_order_id') ?: null;
        if ($soId) {
            $so = SalesOrder::with('lines.item:id,code,name')->find($soId);
            if ($so) {
                $prefill = [
                    'sales_order_id' => $so->id,
                    'number' => $so->number,
                    'customer_id' => $so->customer_id,
                    'warehouse_id' => $so->warehouse_id,
                    'lines' => $so->lines
                        ->filter(fn ($l) => (float) $l->delivered_qty < (float) $l->quantity)
                        ->map(fn ($l) => [
                            'sales_order_line_id' => $l->id,
                            'item_id' => $l->item_id,
                            'item_label' => $l->item ? $l->item->code.' — '.$l->item->name : '—',
                            'quantity' => (float) $l->quantity - (float) $l->delivered_qty,
                            'rate' => (float) $l->rate,
                        ])->values(),
                ];
            }
        }

        return Inertia::render('sales/invoices/create', [
            'customers' => Customer::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            // 'rate' = the saved sale price, filled in when the maal is picked.
            'items' => Item::where('is_active', true)->where('is_sellable', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'sale_price'])
                ->map(fn ($i) => ['id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'rate' => (float) $i->sale_price]),
            'openOrders' => SalesOrder::where('status', 'confirmed')->with('customer:id,name')->orderByDesc('id')
                ->get(['id', 'number', 'customer_id'])->map(fn ($o) => ['id' => $o->id, 'label' => $o->number.' · '.($o->customer?->name ?? '—')]),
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

    public function store(Request $request, SalesInvoiceService $service, TenantManager $tenant): RedirectResponse
    {
        // Only this business's records — a stray id is a plain validation error, not a crash.
        $scoped = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $tenant->id());
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', $scoped('customers')],
            'warehouse_id' => ['required', 'integer', $scoped('warehouses')],
            'sales_order_id' => ['nullable', 'integer', $scoped('sales_orders')],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'memo' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'integer', $scoped('items')],
            'lines.*.sales_order_line_id' => ['nullable', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.rate' => ['required', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ], [
            'due_date.after_or_equal' => 'Paisa dene ki tareekh bill ki tareekh se pehle nahi ho sakti.',
        ], [
            'invoice_date' => 'Bill ki tareekh',
            'due_date' => 'Paisa dene ki tareekh',
        ]);

        $base = $tenant->get()->base_currency;
        $currency = $validated['currency'] ?? $base;
        $fxRate = $currency === $base ? 1 : ($validated['fx_rate'] ?? 1);

        $invoice = DB::transaction(function () use ($validated, $tenant, $currency, $fxRate) {
            $invoice = SalesInvoice::create([
                'company_id' => $tenant->id(),
                'customer_id' => $validated['customer_id'],
                'warehouse_id' => $validated['warehouse_id'],
                'sales_order_id' => $validated['sales_order_id'] ?? null,
                'invoice_date' => $validated['invoice_date'],
                'due_date' => $validated['due_date'] ?? null,
                'currency' => $currency,
                'fx_rate' => $fxRate,
                'tax_amount' => $validated['tax_amount'] ?? 0,
                'status' => 'draft',
                'memo' => $validated['memo'] ?? null,
            ]);

            foreach ($validated['lines'] as $line) {
                $invoice->lines()->create([
                    'company_id' => $tenant->id(),
                    'item_id' => $line['item_id'],
                    'sales_order_line_id' => $line['sales_order_line_id'] ?? null,
                    'quantity' => $line['quantity'],
                    'rate' => $line['rate'],
                    'amount' => round($line['quantity'] * $line['rate'], 4),
                    'description' => $line['description'] ?? null,
                ]);
            }

            return $invoice;
        });

        try {
            $service->post($invoice);
        } catch (SalesException|InventoryException|PostingException $e) {
            $invoice->delete();

            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return redirect()->route('sales.invoices.show', $invoice)->with('success', "Bill {$invoice->number} pakka ho gaya.");
    }

    /**
     * One-screen "Cash Memo" — pick a customer, add items, optionally take money,
     * all in a single submit. Posts the invoice and (if any) the receipt together.
     */
    public function quickCreate(TenantManager $tenant): Response
    {
        return Inertia::render('sales/quick', [
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'items' => Item::where('is_active', true)->where('is_sellable', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'sale_price'])
                ->map(fn ($i) => ['id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'rate' => (float) $i->sale_price]),
            'accounts' => Account::whereIn('control_type', ['cash', 'bank'])->where('is_group', false)
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'control_type']),
            'today' => now()->toDateString(),
            'baseCurrency' => $tenant->get()->base_currency,
            // Pre-select the built-in "Cash Walk-in" customer for phutkar sales.
            'defaultCustomerId' => Customer::where('code', 'CASH')->value('id'),
        ]);
    }

    public function quickStore(Request $request, SalesInvoiceService $service, PaymentService $payments, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $tenant->id())],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $tenant->id())],
            'invoice_date' => ['required', 'date'],
            'memo' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'integer', Rule::exists('items', 'id')->where('company_id', $tenant->id())],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.rate' => ['required', 'numeric', 'min:0'],
            'amount_received' => ['nullable', 'numeric', 'min:0'],
            'account_id' => ['nullable', 'integer', 'required_with:amount_received', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
        ]);

        $invoice = DB::transaction(function () use ($validated, $tenant) {
            $invoice = SalesInvoice::create([
                'company_id' => $tenant->id(),
                'customer_id' => $validated['customer_id'],
                'warehouse_id' => $validated['warehouse_id'],
                'invoice_date' => $validated['invoice_date'],
                'currency' => $tenant->get()->base_currency,
                'fx_rate' => 1,
                'tax_amount' => 0,
                'status' => 'draft',
                'memo' => $validated['memo'] ?? null,
            ]);

            foreach ($validated['lines'] as $line) {
                $invoice->lines()->create([
                    'company_id' => $tenant->id(),
                    'item_id' => $line['item_id'],
                    'quantity' => $line['quantity'],
                    'rate' => $line['rate'],
                    'amount' => round($line['quantity'] * $line['rate'], 4),
                ]);
            }

            return $invoice;
        });

        try {
            $service->post($invoice);
        } catch (SalesException|InventoryException|PostingException $e) {
            $invoice->delete();

            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        // Optionally take money against this very invoice, in one go.
        $received = round((float) ($validated['amount_received'] ?? 0), 2);
        if ($received > 0.005 && ! empty($validated['account_id'])) {
            $payment = null;
            try {
                // An old advance may already have paid part of this bill (see
                // AdvanceApplier) — only what is still owed is tied to it; the
                // rest stays on the Khata as an advance.
                $allocation = min($received, round($invoice->fresh()->balanceDue(), 2));
                $payment = DB::transaction(function () use ($validated, $received, $allocation, $invoice, $tenant) {
                    $payment = Payment::create([
                        'company_id' => $tenant->id(),
                        'direction' => 'receive',
                        'party_type' => $invoice->customer->getMorphClass(),
                        'party_id' => $invoice->customer_id,
                        'payment_date' => $validated['invoice_date'],
                        'account_id' => $validated['account_id'],
                        'amount' => $received,
                        'currency' => $tenant->get()->base_currency,
                        'fx_rate' => 1,
                        'memo' => "Bikri {$invoice->number} ka paisa",
                        'status' => 'draft',
                        'created_by' => optional(auth()->user())->id,
                    ]);
                    if ($allocation > 0.005) {
                        $payment->allocations()->create([
                            'company_id' => $tenant->id(),
                            'allocatable_type' => (new SalesInvoice)->getMorphClass(),
                            'allocatable_id' => $invoice->id,
                            'amount' => $allocation,
                        ]);
                    }

                    return $payment;
                });
                $payments->post($payment);
            } catch (PaymentException|PostingException $e) {
                // Never leave a numberless draft behind in the Paisa Aaya list.
                if ($payment && $payment->fresh()?->status === 'draft') {
                    $payment->allocations()->delete();
                    $payment->delete();
                }

                return redirect()->route('sales.invoices.show', $invoice)
                    ->with('error', "Bikri {$invoice->number} pakki ho gayi, lekin paisa darj nahi hua ({$e->getMessage()}). Paisa Aaya se dobara darj karein.");
            }
        }

        return redirect()->route('sales.invoices.show', $invoice)->with('success', "Bikri {$invoice->number} pakki ho gayi.");
    }

    /**
     * "Galti? Bill cancel karein" — the goods go back into stock and the ulta
     * voucher undoes the sale. Money taken on it stays as the gahak's advance,
     * unless undo_receipts also undoes a Paisa Aaya made only for this bill.
     */
    public function cancel(Request $request, SalesInvoice $invoice, SalesInvoiceService $service): RedirectResponse
    {
        try {
            $result = $service->cancel($invoice, $request->boolean('undo_receipts'));
        } catch (SalesException|InventoryException|PaymentException|PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        $parts = ["Bill {$invoice->number} cancel ho gaya — maal wapas stock mein aa gaya."];
        if ($result['reversed'] !== []) {
            $parts[] = 'Raseed '.implode(', ', $result['reversed']).' bhi wapas ho gayi.';
        }
        if ($result['freed'] > 0.005) {
            $parts[] = 'Is bill par aaya Rs '.number_format($result['freed'], 0).' gahak ke khate mein advance ban kar raha.';
        }

        return redirect()->route('sales.invoices.show', $invoice)->with('success', implode(' ', $parts));
    }

    /** Print-ready A4 invoice document (browser Print / Save-PDF, no PDF library). */
    public function print(SalesInvoice $invoice, TenantManager $tenant): Response
    {
        $invoice->load(['customer', 'lines.item:id,code,name']);
        $company = $tenant->get();

        return Inertia::render('sales/invoices/print', [
            'company' => [
                'name' => $company?->name,
                'legal_name' => $company?->legal_name,
                'address' => $company?->address,
                'tax_no' => $company?->tax_registration_no,
                'base_currency' => $company?->base_currency ?? 'PKR',
            ],
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'status' => $invoice->status,
                'currency' => $invoice->currency ?: ($company?->base_currency ?? 'PKR'),
                'fx_rate' => (float) $invoice->fx_rate,
                'subtotal' => (float) $invoice->subtotal,
                'tax_amount' => (float) $invoice->tax_amount,
                'total' => (float) $invoice->total,
                'amount_paid' => (float) $invoice->amount_paid,
                // Same net-of-returns Baqi as the bill page, so the printed bill agrees.
                'returned' => round($invoice->returnedTotal(), 2),
                'balance' => round($invoice->balanceDue(), 2),
                'memo' => $invoice->memo,
                'customer' => [
                    'code' => $invoice->customer->code,
                    'name' => $invoice->customer->name,
                    'legal_name' => $invoice->customer->legal_name,
                    'address' => $invoice->customer->address,
                    'tax_no' => $invoice->customer->tax_registration_no,
                    'email' => $invoice->customer->email,
                    'phone' => $invoice->customer->phone,
                ],
                'lines' => $invoice->lines->map(fn ($l) => [
                    'item' => $l->item->code.' — '.$l->item->name,
                    'description' => $l->description,
                    'quantity' => (float) $l->quantity,
                    'rate' => (float) $l->rate,
                    'amount' => (float) $l->amount,
                ]),
            ],
        ]);
    }

    public function show(SalesInvoice $invoice, TenantManager $tenant): Response
    {
        $invoice->load(['customer:id,code,name,phone', 'warehouse:id,code,name', 'lines.item:id,code,name', 'cancelJournal:id,number']);

        return Inertia::render('sales/invoices/show', [
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'customer' => $invoice->customer->code.' — '.$invoice->customer->name,
                // For the "WhatsApp par bhejein" button.
                'customer_name' => $invoice->customer->name,
                'customer_phone' => $invoice->customer->phone,
                'company_name' => $tenant->get()?->name,
                // WhatsApp text says "Rs" only for a base-currency bill.
                'base_currency' => $tenant->get()?->base_currency,
                'warehouse' => $invoice->warehouse->code.' — '.$invoice->warehouse->name,
                'status' => $invoice->status,
                'currency' => $invoice->currency,
                'fx_rate' => (float) $invoice->fx_rate,
                'subtotal' => (float) $invoice->subtotal,
                'tax_amount' => (float) $invoice->tax_amount,
                'total' => (float) $invoice->total,
                'amount_paid' => (float) $invoice->amount_paid,
                'returned' => round($invoice->returnedTotal(), 2),
                // Net of goods taken back, so the page and WhatsApp text match the Khata.
                'balance' => round($invoice->balanceDue(), 2),
                'cogs_total' => (float) $invoice->cogs_total,
                'journal_id' => $invoice->journal_id,
                // "Galti? Bill cancel karein": what the dialog needs to say.
                'can_cancel' => $invoice->isPosted(),
                'cancelled_at' => $invoice->cancelled_at?->toDateString(),
                'cancel_journal_id' => $invoice->cancel_journal_id,
                'cancel_journal' => $invoice->cancelJournal?->number,
                'open_returns' => $invoice->returns()->where('status', 'posted')->pluck('number'),
                'payments' => $invoice->isPosted() ? BillPayments::ownPayments($invoice) : [],
                'lines' => $invoice->lines->map(fn ($l) => [
                    'item' => $l->item->code.' — '.$l->item->name,
                    'quantity' => (float) $l->quantity,
                    'rate' => (float) $l->rate,
                    'amount' => (float) $l->amount,
                ]),
            ],
        ]);
    }
}
