<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\Payment;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Payments\AdvanceApplier;
use App\Payments\PaymentException;
use App\Payments\PaymentService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Paisa Aaya" (customer receipts, /sales/receipts) and "Paisa Diya" (supplier
 * payments, /purchase/payments) — one controller, the route's direction default
 * says which. Every action checks that the payment belongs to that direction, so
 * the receipts permission can never open or reverse a supplier payment.
 */
class PaymentController extends Controller
{
    private function direction(Request $request): string
    {
        return $request->route('direction') === 'pay' ? 'pay' : 'receive';
    }

    public function index(Request $request): Response
    {
        $direction = $this->direction($request);

        $payments = Payment::where('direction', $direction)
            ->with(['party:id,code,name', 'account:id,code,name', 'allocations.allocatable'])
            ->orderByDesc('payment_date')->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Payment $p) => [
                'id' => $p->id,
                'number' => $p->number,
                'date' => $p->payment_date->toDateString(),
                'party' => $p->party?->name,
                'account' => $p->account->name,
                'account_code' => $p->account->code,
                'amount' => (float) $p->amount,
                'currency' => $p->currency,
                'status' => $p->status,
                'allocations' => $p->allocations->count(),
                // Which bills this money settled, e.g. ["INV-00012", "INV-00015"].
                'documents' => $p->allocations->map(fn ($a) => $a->allocatable?->number)->filter()->values()->all(),
            ]);

        return Inertia::render('payments/index', [
            'direction' => $direction,
            'payments' => $payments,
        ]);
    }

    public function create(Request $request, TenantManager $tenant): Response
    {
        $direction = $this->direction($request);
        $receipt = $direction === 'receive';
        $base = $tenant->get()->base_currency;

        // Each party's Khata balance from posted ledger lines (the figure Udhaar
        // shows), in the base currency. Bills alone can disagree with it — a
        // return or an earlier advance lowers the Khata but not the bill — so the
        // form shows and fills "baqi" from this, not from the bills.
        $partyBalances = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $tenant->id())
            ->where('j.status', 'posted')
            ->where('a.control_type', $receipt ? 'ar' : 'ap')
            ->where('l.party_type', ($receipt ? new Customer : new Supplier)->getMorphClass())
            ->groupBy('l.party_id')
            ->selectRaw('l.party_id, SUM('.($receipt ? 'l.base_debit - l.base_credit' : 'l.base_credit - l.base_debit').') as balance')
            ->pluck('balance', 'party_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->filter(fn ($v) => abs($v) >= 0.005);

        // Active parties, plus any switched-off one that still has money due —
        // switching a party off must never stop its last payment being recorded.
        $parties = ($receipt ? Customer::query() : Supplier::query())
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $partyBalances->keys()->all()))
            ->orderBy('name')->get(['id', 'code', 'name', 'is_active'])
            ->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'is_active' => (bool) $p->is_active]);

        // Deep-link support (e.g. from Udhaar/Khata "Paisa Aaya/Diya"): pre-select
        // the party when ?party=ID is one of the parties above.
        $preselectParty = $request->integer('party') ?: null;
        if ($preselectParty && ! $parties->contains('id', $preselectParty)) {
            $preselectParty = null;
        }

        // Oldest first (date, then id) — the same order the server auto-allocates in.
        $open = $receipt
            ? SalesInvoice::where('status', 'posted')->whereColumn('amount_paid', '<', 'total')->withPostedReturns()
                ->orderBy('invoice_date')->orderBy('id')->get()
            : PurchaseBill::where('status', 'posted')->whereColumn('amount_paid', '<', 'total')->withPostedReturns()
                ->orderBy('bill_date')->orderBy('id')->get();

        $openDocuments = $open->map(fn (SalesInvoice|PurchaseBill $d) => [
            'id' => $d->id,
            'party_id' => $receipt ? $d->customer_id : $d->supplier_id,
            'number' => $d->number,
            'date' => Carbon::parse($receipt ? $d->invoice_date : $d->bill_date)->toDateString(),
            'currency' => $d->currency ?: $base,
            'total' => (float) $d->total,
            // Net of returns — the same cap the server auto-allocates against.
            'outstanding' => $d->balanceDue(),
        ])->filter(fn ($d) => $d['outstanding'] > 0.0001)->values();

        $rates = [$base => 1.0];
        foreach (ExchangeRate::where('base_code', $base)->orderByDesc('rate_date')->orderByDesc('id')->get(['quote_code', 'rate']) as $r) {
            $rates[$r->quote_code] ??= (float) $r->rate;
        }

        return Inertia::render('payments/create', [
            'direction' => $direction,
            'parties' => $parties,
            'accounts' => Account::whereIn('control_type', ['cash', 'bank'])->where('is_group', false)->where('is_active', true)
                ->orderBy('code')->get(['id', 'code', 'name', 'control_type']),
            'openDocuments' => $openDocuments,
            'partyBalances' => (object) $partyBalances->all(),
            'today' => now()->toDateString(),
            'baseCurrency' => $base,
            'currencies' => array_keys($rates),
            'rates' => $rates,
            'preselectParty' => $preselectParty,
        ]);
    }

    public function store(Request $request, PaymentService $service, TenantManager $tenant): RedirectResponse
    {
        $direction = $this->direction($request);
        $receipt = $direction === 'receive';
        $partyTable = $receipt ? 'customers' : 'suppliers';
        $docTable = $receipt ? 'sales_invoices' : 'purchase_bills';

        $validated = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists($partyTable, 'id')->where('company_id', $tenant->id())],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:255'],
            'memo' => ['nullable', 'string', 'max:500'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.id' => ['required', 'integer', Rule::exists($docTable, 'id')->where('company_id', $tenant->id())],
            'allocations.*.amount' => ['required', 'numeric', 'gt:0'],
            // Sent by the form when the bill table was left untouched: settle the
            // party's oldest bills first. Manual allocations always win over it.
            'auto_allocate' => ['nullable', 'boolean'],
        ]);

        $partyClass = $receipt ? Customer::class : Supplier::class;
        $docClass = $receipt ? SalesInvoice::class : PurchaseBill::class;

        $base = $tenant->get()->base_currency;
        $currency = $validated['currency'] ?? $base;
        $fxRate = $currency === $base ? 1 : ($validated['fx_rate'] ?? 1);

        $manual = collect($validated['allocations'] ?? [])->contains(fn ($a) => ($a['amount'] ?? 0) > 0);
        $autoAllocate = $request->boolean('auto_allocate') && ! $manual;

        $payment = DB::transaction(function () use ($validated, $direction, $tenant, $partyClass, $docClass, $currency, $fxRate) {
            $party = $partyClass::findOrFail($validated['party_id']);
            $payment = Payment::create([
                'company_id' => $tenant->id(),
                'direction' => $direction,
                'party_type' => $party->getMorphClass(),
                'party_id' => $party->id,
                'payment_date' => $validated['payment_date'],
                'account_id' => $validated['account_id'],
                'amount' => $validated['amount'],
                'currency' => $currency,
                'fx_rate' => $fxRate,
                'reference' => $validated['reference'] ?? null,
                'memo' => $validated['memo'] ?? null,
                'status' => 'draft',
                'created_by' => optional(auth()->user())->id,
            ]);

            foreach ($validated['allocations'] ?? [] as $alloc) {
                if (($alloc['amount'] ?? 0) <= 0) {
                    continue;
                }
                $payment->allocations()->create([
                    'company_id' => $tenant->id(),
                    'allocatable_type' => (new $docClass)->getMorphClass(),
                    'allocatable_id' => $alloc['id'],
                    'amount' => $alloc['amount'],
                ]);
            }

            return $payment;
        });

        try {
            $service->post($payment, $autoAllocate);
        } catch (PaymentException|PostingException $e) {
            $payment->allocations()->delete();
            $payment->delete();

            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return redirect()->route($receipt ? 'sales.receipts.show' : 'purchase.payments.show', $payment)
            ->with('success', $receipt ? 'Paisa aaya — darj ho gaya.' : 'Paisa diya — darj ho gaya.');
    }

    public function show(Request $request, Payment $payment, TenantManager $tenant): Response
    {
        abort_unless($payment->direction === $this->direction($request), 404);

        $payment->load(['party', 'account:id,code,name,control_type', 'allocations.allocatable', 'reversalJournal:id,number']);

        return Inertia::render('payments/show', [
            'direction' => $payment->direction,
            'payment' => [
                'id' => $payment->id,
                'number' => $payment->number,
                'date' => $payment->payment_date->toDateString(),
                'party' => $payment->party ? $payment->party->code.' — '.$payment->party->name : null,
                'party_id' => $payment->party_id,
                'party_name' => $payment->party?->name,
                'party_phone' => $payment->party?->phone,
                'party_balance' => $this->partyBalance($payment, $tenant),
                'account' => $payment->account->code.' — '.$payment->account->name,
                'account_name' => $payment->account->name,
                'account_type' => $payment->account->control_type,
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'fx_rate' => (float) $payment->fx_rate,
                'unapplied' => $payment->unappliedAmount(),
                'reference' => $payment->reference,
                'memo' => $payment->memo,
                'status' => $payment->status,
                'journal_id' => $payment->journal_id,
                'reversal_journal_id' => $payment->reversal_journal_id,
                'reversal_journal' => $payment->reversalJournal?->number,
                'can_reverse' => $payment->status === 'posted',
                'allocations' => $payment->allocations->map(fn ($a) => [
                    'document_id' => $a->allocatable_id,
                    'document' => $a->allocatable?->number,
                    'amount' => (float) $a->amount,
                ]),
            ],
        ]);
    }

    public function reverse(Request $request, Payment $payment, PaymentService $service): RedirectResponse
    {
        // The receipts route must never reverse a supplier payment (or vice versa):
        // each direction has its own permission.
        abort_unless($payment->direction === $this->direction($request), 404);

        $settledBills = $payment->allocations()->exists();

        try {
            $service->reverse($payment);
        } catch (PaymentException|PostingException $e) {
            return back()->withErrors(['reversal' => $e->getMessage()]);
        }

        // Bills this money paid are open again — any other advance now pays them.
        $this->settleParty($payment);

        return back()->with('success', $settledBills
            ? 'Entry wapas ho gayi — bills dobara khul gaye.'
            : 'Entry wapas ho gayi.');
    }

    /** Re-balance the party's open bills against their advances (see AdvanceApplier). */
    private function settleParty(Payment $payment): void
    {
        $party = $payment->party()->first();

        if ($party instanceof Customer) {
            app(AdvanceApplier::class)->settleCustomer($party);
        } elseif ($party instanceof Supplier) {
            app(AdvanceApplier::class)->settleSupplier($party);
        }
    }

    /**
     * The party's Khata balance right now, from posted ledger lines (the same
     * figure Udhaar shows): what the customer still owes us, or what we still
     * owe the supplier. Negative means an advance.
     */
    private function partyBalance(Payment $payment, TenantManager $tenant): ?float
    {
        if (! $payment->party) {
            return null;
        }

        $receipt = $payment->isReceipt();

        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $tenant->id())
            ->where('j.status', 'posted')
            ->where('a.control_type', $receipt ? 'ar' : 'ap')
            ->where('l.party_type', $payment->party->getMorphClass())
            ->where('l.party_id', $payment->party_id)
            ->sum(DB::raw($receipt ? 'l.base_debit - l.base_credit' : 'l.base_credit - l.base_debit')), 2);
    }
}
