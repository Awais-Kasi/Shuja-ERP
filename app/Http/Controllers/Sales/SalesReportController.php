<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SalesReportController extends Controller
{
    /** Register of posted sales invoices for a period, with tax and base-currency totals. */
    public function register(Request $request): Response
    {
        $from = $request->date('from')?->toDateString() ?? now()->startOfYear()->toDateString();
        $to = $request->date('to')?->toDateString() ?? now()->toDateString();

        // A bill stays in the month it was made even if it is cancelled later; the
        // cancel is its own minus row on the day it happened — so a month already
        // reported never changes afterwards, and the register ties to the ledger.
        $row = fn (SalesInvoice $i, string $date, int $sign, bool $cancel) => [
            'number' => $i->number,
            'date' => $date,
            'customer' => $i->customer ? $i->customer->code.' — '.$i->customer->name : '—',
            'currency' => $i->currency,
            'subtotal' => $sign * (float) $i->subtotal,
            'tax' => $sign * (float) $i->tax_amount,
            'total' => $sign * (float) $i->total,
            'base_total' => $sign * round((float) $i->total * ((float) $i->fx_rate ?: 1), 2),
            'cancel' => $cancel,
        ];

        $invoices = SalesInvoice::query()
            ->whereIn('status', ['posted', 'cancelled'])
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to)
            ->with('customer:id,code,name')
            ->orderBy('invoice_date')->orderBy('id')
            ->get()
            ->map(fn (SalesInvoice $i) => $row($i, $i->invoice_date->toDateString(), 1, false));

        $cancels = SalesInvoice::query()
            ->where('status', 'cancelled')
            ->whereHas('cancelJournal', fn ($q) => $q->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to))
            ->with(['customer:id,code,name', 'cancelJournal:id,entry_date'])
            ->get()
            ->map(fn (SalesInvoice $i) => $row($i, $i->cancelJournal->entry_date->toDateString(), -1, true));

        $rows = $invoices->concat($cancels)->sortBy([['date', 'asc'], ['number', 'asc']])->values();

        return Inertia::render('sales/sales-register', [
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'total' => round($rows->sum('base_total'), 2),
            'count' => $invoices->count(),
        ]);
    }

    public function customerLedger(TenantManager $tenant): Response
    {
        $rows = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('customers as c', 'c.id', '=', 'l.party_id')
            ->where('a.control_type', 'ar')
            ->where('l.party_type', (new Customer)->getMorphClass())
            ->where('j.status', 'posted')
            ->where('j.company_id', $tenant->id())
            ->groupBy('c.id', 'c.code', 'c.name')
            ->select('c.id', 'c.code', 'c.name', DB::raw('SUM(l.base_debit - l.base_credit) as receivable'))
            ->orderBy('c.code')
            ->get()
            ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'receivable' => round((float) $r->receivable, 2)])
            ->filter(fn ($r) => abs($r['receivable']) > 0.005)
            ->values();

        return Inertia::render('sales/customer-ledger', [
            'rows' => $rows,
            'total' => round($rows->sum('receivable'), 2),
        ]);
    }

    /** Full account statement (khata) for one customer: every receivable movement with a running balance. */
    public function customerStatement(Customer $customer, Request $request, TenantManager $tenant): Response
    {
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        $base = fn () => DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.control_type', 'ar')
            ->where('l.party_type', (new Customer)->getMorphClass())
            ->where('l.party_id', $customer->id)
            ->where('j.status', 'posted')
            ->where('j.company_id', $tenant->id());

        $opening = $from
            ? round((float) $base()->whereDate('j.entry_date', '<', $from)->sum(DB::raw('l.base_debit - l.base_credit')), 2)
            : 0.0;

        $q = $base();
        if ($from) {
            $q->whereDate('j.entry_date', '>=', $from);
        }
        if ($to) {
            $q->whereDate('j.entry_date', '<=', $to);
        }
        $lines = $q->orderBy('j.entry_date')->orderBy('j.id')->orderBy('l.id')
            ->select('j.id as journal_id', 'j.entry_date', 'j.number', 'j.reference', 'j.type', 'j.source_type', 'j.source_id', 'j.reverses_id', 'l.description', 'l.base_debit', 'l.base_credit')
            ->get();

        // One row per voucher: a receipt that settled three bills posts three
        // receivable legs, but the owner got one payment.
        $entries = $lines->groupBy('journal_id')->map(function (Collection $legs) {
            $entry = clone $legs->first();
            $entry->description = $legs->pluck('description')->filter()->first();
            $entry->base_debit = round($legs->sum(fn ($x) => (float) $x->base_debit), 4);
            $entry->base_credit = round($legs->sum(fn ($x) => (float) $x->base_credit), 4);

            return $entry;
        })->values();

        $links = $this->documentLinks($entries, $request->user(), $tenant->id());

        $running = $opening;
        $rows = $entries->map(function ($l) use (&$running, $links) {
            $running = round($running + (float) $l->base_debit - (float) $l->base_credit, 2);

            return [
                'date' => $l->entry_date,
                'journal_id' => $l->journal_id,
                'voucher' => $l->number ?: $l->reference,
                'type' => $l->type,
                // Empty when the line has no text: the page shows the plain Urdu type instead.
                'detail' => (string) $l->description,
                // Simple mode opens this (the bill/receipt/return) instead of the voucher.
                'url' => $links[$l->journal_id] ?? null,
                'debit' => round((float) $l->base_debit, 2),
                'credit' => round((float) $l->base_credit, 2),
                'balance' => $running,
            ];
        });

        return Inertia::render('sales/customer-statement', [
            'party' => ['id' => $customer->id, 'code' => $customer->code, 'name' => $customer->name, 'phone' => $customer->phone],
            'opening' => $opening,
            'rows' => $rows,
            'closing' => $running,
            'totalDebit' => round((float) $lines->sum('base_debit'), 2),
            'totalCredit' => round((float) $lines->sum('base_credit'), 2),
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Where each Khata row opens in Simple mode: its sale bill, receipt or return —
     * a reversal opens the record it undid. Two small batch queries for the whole
     * statement (none per row), and only screens this user may open; anything
     * else stays unclickable instead of leading to a "not allowed" page.
     *
     * @param  Collection<int, object>  $lines
     * @return array<int, string> journal id => url
     */
    private function documentLinks(Collection $lines, ?User $user, ?int $companyId): array
    {
        if ($lines->isEmpty() || ! $user) {
            return [];
        }

        // A mirror (reversal) journal has no source of its own: use the one it reverses.
        $reversed = DB::table('journals')->where('company_id', $companyId)
            ->whereIn('id', $lines->pluck('reverses_id')->filter()->unique()->values())
            ->get(['id', 'source_type', 'source_id'])->keyBy('id');
        $sources = $lines->mapWithKeys(function ($l) use ($reversed) {
            $src = $l->source_type ? $l : $reversed->get($l->reverses_id);

            return [$l->journal_id => $src && $src->source_type ? [$src->source_type, (int) $src->source_id] : null];
        })->filter();

        $paymentMorph = (new Payment)->getMorphClass();
        $directions = Payment::whereIn('id', $sources->filter(fn ($s) => $s[0] === $paymentMorph)->map(fn ($s) => $s[1])->unique()->values())
            ->pluck('direction', 'id');

        $granted = $user->is_super_admin ? [] : $user->permissionNames();
        $can = fn (string $ability): bool => $user->is_super_admin || in_array($ability, $granted, true);
        $targets = [
            (new SalesInvoice)->getMorphClass() => ['/sales/invoices/', 'sales.invoice.post'],
            (new SalesReturn)->getMorphClass() => ['/sales/returns/', 'sales.return.create'],
        ];

        $links = [];
        foreach ($sources as $journalId => [$type, $id]) {
            $target = $type === $paymentMorph
                ? ($directions->get($id) === 'receive' ? ['/sales/receipts/', 'sales.receipt.manage'] : null)
                : ($targets[$type] ?? null);
            if ($target && $can($target[1])) {
                $links[$journalId] = $target[0].$id;
            }
        }

        return $links;
    }
}
