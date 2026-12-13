<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PurchaseBill;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseReportController extends Controller
{
    /** Register of posted supplier bills for a period, with tax and base-currency totals. */
    public function register(Request $request): Response
    {
        $from = $this->dateFilter($request, 'from') ?? now()->startOfYear()->toDateString();
        $to = $this->dateFilter($request, 'to') ?? now()->toDateString();

        $bills = PurchaseBill::query()
            ->where('status', 'posted')
            ->whereDate('bill_date', '>=', $from)
            ->whereDate('bill_date', '<=', $to)
            ->with('supplier:id,code,name')
            ->orderBy('bill_date')->orderBy('id')
            ->get()
            ->map(fn (PurchaseBill $b) => [
                'id' => $b->id,
                'number' => $b->number,
                'supplier_invoice_no' => $b->supplier_invoice_no,
                'date' => $b->bill_date->toDateString(),
                'supplier' => $b->supplier->code.' — '.$b->supplier->name,
                'currency' => $b->currency,
                'subtotal' => (float) $b->subtotal,
                'tax' => (float) $b->tax_amount,
                'total' => (float) $b->total,
                'base_total' => round((float) $b->total * ((float) $b->fx_rate ?: 1), 2),
            ]);

        return Inertia::render('purchase/purchase-register', [
            'from' => $from,
            'to' => $to,
            'rows' => $bills->values(),
            'total' => round($bills->sum('base_total'), 2),
            'count' => $bills->count(),
        ]);
    }

    public function supplierLedger(TenantManager $tenant): Response
    {
        $rows = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('suppliers as s', 's.id', '=', 'l.party_id')
            ->where('a.control_type', 'ap')
            ->where('l.party_type', (new Supplier)->getMorphClass())
            ->where('j.status', 'posted')
            ->where('j.company_id', $tenant->id())
            ->groupBy('s.id', 's.code', 's.name')
            ->select('s.id', 's.code', 's.name', DB::raw('SUM(l.base_credit - l.base_debit) as payable'))
            ->orderBy('s.code')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'payable' => round((float) $r->payable, 2),
            ])
            ->filter(fn ($r) => abs($r['payable']) > 0.005)
            ->values();

        return Inertia::render('purchase/supplier-ledger', [
            'rows' => $rows,
            'total' => round($rows->sum('payable'), 2),
        ]);
    }

    /** Full account statement (khata) for one supplier: every payable movement with a running balance. */
    public function supplierStatement(Supplier $supplier, Request $request, TenantManager $tenant): Response
    {
        $from = $this->dateFilter($request, 'from');
        $to = $this->dateFilter($request, 'to');

        $base = fn () => DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.control_type', 'ap')
            ->where('l.party_type', (new Supplier)->getMorphClass())
            ->where('l.party_id', $supplier->id)
            ->where('j.status', 'posted')
            ->where('j.company_id', $tenant->id());

        $opening = $from
            ? round((float) $base()->whereDate('j.entry_date', '<', $from)->sum(DB::raw('l.base_credit - l.base_debit')), 2)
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

        // One row per voucher: a payment that settled three bills posts three
        // payable legs, but the owner made one payment.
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
            $running = round($running + (float) $l->base_credit - (float) $l->base_debit, 2);

            return [
                'date' => $l->entry_date,
                'journal_id' => $l->journal_id,
                'voucher' => $l->number ?: $l->reference,
                'type' => $l->type,
                // Empty when the line has no text: the page shows the plain Urdu type instead.
                'detail' => (string) $l->description,
                // Simple mode opens this (the bill/payment/return) instead of the voucher.
                'url' => $links[$l->journal_id] ?? null,
                'debit' => round((float) $l->base_debit, 2),
                'credit' => round((float) $l->base_credit, 2),
                'balance' => $running,
            ];
        });

        return Inertia::render('purchase/supplier-statement', [
            'party' => ['id' => $supplier->id, 'code' => $supplier->code, 'name' => $supplier->name, 'phone' => $supplier->phone],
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
     * Where each Khata row opens in Simple mode: its purchase bill, payment or
     * return — a reversal opens the record it undid. Two small batch queries for
     * the whole statement (none per row), and only screens this user may open;
     * anything else stays unclickable instead of leading to a "not allowed" page.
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
            (new PurchaseBill)->getMorphClass() => ['/purchase/bills/', 'purchase.bill.post'],
            (new PurchaseReturn)->getMorphClass() => ['/purchase/returns/', 'purchase.return.create'],
        ];

        $links = [];
        foreach ($sources as $journalId => [$type, $id]) {
            $target = $type === $paymentMorph
                ? ($directions->get($id) === 'pay' ? ['/purchase/payments/', 'purchase.payment.manage'] : null)
                : ($targets[$type] ?? null);
            if ($target && $can($target[1])) {
                $links[$journalId] = $target[0].$id;
            }
        }

        return $links;
    }

    /**
     * A real Y-m-d date from the query string, or null when missing / garbled — a
     * typed or half-edited URL must show the report, never a crash page.
     */
    private function dateFilter(Request $request, string $key): ?string
    {
        $value = $request->query($key);
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
