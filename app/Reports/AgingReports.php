<?php

namespace App\Reports;

use App\Models\Company;
use App\Models\Customer;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aged receivables / payables — open invoices and bills bucketed by how far past due
 * they are as of a date. Foreign-currency documents are converted to the base ledger
 * currency at their booking rate, so the report ties to the AR/AP control balance.
 */
class AgingReports
{
    private const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];

    public function __construct(private readonly TenantManager $tenant) {}

    private function company(): ?Company
    {
        return $this->tenant->get();
    }

    public function receivables(string $asOf): array
    {
        $invoices = $this->openDocuments(SalesInvoice::query(), 'invoice_date', $asOf)
            ->with('customer:id,code,name')
            ->get();
        $paid = $this->paidAsOf($invoices, $asOf);

        $result = $this->build($asOf, $invoices, fn ($inv) => [
            'party' => $inv->customer,
            'due' => $inv->due_date ?: $inv->invoice_date,
            // Net of goods returned by the as-of date, so aging agrees with the Khata.
            'outstanding' => $this->owedAsOf($inv, $paid, $asOf),
            'currency' => $inv->currency,
            'rate' => (float) $inv->fx_rate ?: 1.0,
        ]);

        return $this->withOnAccount($result, 'ar', Customer::class, $asOf);
    }

    public function payables(string $asOf): array
    {
        $bills = $this->openDocuments(PurchaseBill::query(), 'bill_date', $asOf)
            ->with('supplier:id,code,name')
            ->get();
        $paid = $this->paidAsOf($bills, $asOf);

        $result = $this->build($asOf, $bills, fn ($bill) => [
            'party' => $bill->supplier,
            'due' => $bill->due_date ?: $bill->bill_date,
            // Net of goods sent back by the as-of date, so aging agrees with the Khata.
            'outstanding' => $this->owedAsOf($bill, $paid, $asOf),
            'currency' => $bill->currency,
            'rate' => (float) $bill->fx_rate ?: 1.0,
        ]);

        return $this->withOnAccount($result, 'ap', Supplier::class, $asOf);
    }

    private function isPast(string $asOf): bool
    {
        return Carbon::parse($asOf)->startOfDay()->lt(Carbon::today());
    }

    /**
     * Bills that were open on the as-of date. For a past date that includes
     * bills paid or cancelled since — what was owed then is rebuilt from the
     * payments and returns dated on or before it.
     */
    private function openDocuments($query, string $dateColumn, string $asOf)
    {
        $query->whereDate($dateColumn, '<=', $asOf)->withPostedReturns($asOf);

        if (! $this->isPast($asOf)) {
            return $query->where('status', 'posted')->whereColumn('amount_paid', '<', 'total');
        }

        $endOfDay = Carbon::parse($asOf)->endOfDay();

        return $query->where(fn ($q) => $q->where('status', 'posted')
            ->orWhere(fn ($c) => $c->where('status', 'cancelled')->where('cancelled_at', '>', $endOfDay)));
    }

    /**
     * Money tied to each bill by payments that existed on the as-of date (a
     * payment reversed later still counted then).
     *
     * @return array<int, float>
     */
    private function paidAsOf($documents, string $asOf): array
    {
        if (! $this->isPast($asOf) || $documents->isEmpty()) {
            return [];
        }

        $endOfDay = Carbon::parse($asOf)->endOfDay();
        $first = $documents->first();
        $rows = fn () => DB::table('payment_allocations as pa')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('pa.allocatable_type', $first->getMorphClass())
            ->whereIn('pa.allocatable_id', $documents->pluck('id'))
            ->groupBy('pa.allocatable_id')
            ->selectRaw('pa.allocatable_id, SUM(pa.amount) as paid');

        $then = $rows()
            ->whereDate('p.payment_date', '<=', $asOf)
            ->where(fn ($q) => $q->where('p.status', 'posted')
                ->orWhere(fn ($r) => $r->where('p.status', 'reversed')->where('p.reversed_at', '>', $endOfDay)))
            ->pluck('paid', 'allocatable_id');
        $now = $rows()->where('p.status', 'posted')->pluck('paid', 'allocatable_id');

        $paid = [];
        foreach ($documents as $doc) {
            // amount_paid no payment row explains (older data) is taken as paid by then.
            $unexplained = max(0.0, (float) $doc->amount_paid - (float) ($now[$doc->id] ?? 0));
            $paid[$doc->id] = round((float) ($then[$doc->id] ?? 0) + $unexplained, 4);
        }

        return $paid;
    }

    private function owedAsOf(SalesInvoice|PurchaseBill $doc, array $paid, string $asOf): float
    {
        if (! $this->isPast($asOf)) {
            return $doc->balanceDue();
        }

        $returned = (float) ($doc->getAttribute('posted_returns_total') ?? 0);
        if ($doc instanceof PurchaseBill && $doc->currency && $doc->currency !== optional($this->company())->base_currency) {
            $returned = 0.0; // purchase returns are in base; they don't net a foreign bill
        }

        return max(0.0, round((float) $doc->total - ($paid[$doc->id] ?? 0.0) - $returned - $doc->returnCredit(), 4));
    }

    /**
     * Credit or debt on the Khata that no open bill carries — an advance not
     * yet used, an opening balance, a manual voucher — shown per party as
     * "Bina bill" so the report's total always equals the ledger (and Udhaar).
     */
    private function withOnAccount(array $result, string $control, string $partyClass, string $asOf): array
    {
        $sign = $control === 'ar' ? 'l.base_debit - l.base_credit' : 'l.base_credit - l.base_debit';
        $ledger = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $this->tenant->id())
            ->where('j.status', 'posted')
            ->whereDate('j.entry_date', '<=', $asOf)
            ->where('a.control_type', $control)
            ->where('l.party_type', (new $partyClass)->getMorphClass())
            ->whereNotNull('l.party_id')
            ->groupBy('l.party_id')
            ->selectRaw("l.party_id, SUM({$sign}) as balance")
            ->pluck('balance', 'party_id')
            ->map(fn ($v) => round((float) $v, 2));

        $rows = collect($result['rows'])->keyBy('party_id');
        $missing = $ledger->keys()->diff($rows->keys());
        $names = $missing->isEmpty() ? collect() : $partyClass::query()
            ->whereIn('id', $missing)->get(['id', 'code', 'name'])->keyBy('id');

        foreach ($ledger as $partyId => $balance) {
            $row = $rows->get($partyId);
            $onAccount = round($balance - ($row['total'] ?? 0.0), 2);
            if (abs($onAccount) < 0.01) {
                continue;
            }
            if (! $row) {
                $party = $names->get($partyId);
                if (! $party) {
                    continue;
                }
                $row = ['party_id' => $partyId, 'party' => $party->code.' — '.$party->name, 'current' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd90_plus' => 0.0, 'on_account' => 0.0, 'total' => 0.0, 'currencies' => ''];
            }
            $row['on_account'] = $onAccount;
            $row['total'] = round($row['total'] + $onAccount, 2);
            $rows->put($partyId, $row);
        }

        $list = $rows->filter(fn ($r) => abs($r['total']) >= 0.01 || abs($r['on_account']) >= 0.01)
            ->sortByDesc('total')->values()->all();

        $totals = array_fill_keys([...self::BUCKETS, 'on_account', 'total'], 0.0);
        foreach ($list as $r) {
            foreach (array_keys($totals) as $k) {
                $totals[$k] = round($totals[$k] + ($r[$k] ?? 0.0), 2);
            }
        }

        return ['rows' => $list, 'totals' => $totals] + $result;
    }

    /**
     * @param  Collection<int, object>  $documents
     */
    private function build(string $asOf, $documents, callable $extract): array
    {
        $asOfC = Carbon::parse($asOf);
        $base = optional($this->company())->base_currency ?: 'PKR';
        $byParty = [];
        $hasForeign = false;

        foreach ($documents as $doc) {
            $x = $extract($doc);
            $party = $x['party'];
            if (! $party || $x['outstanding'] <= 0.0001) {
                continue;
            }
            // Age and total in the base ledger currency so the report ties to the AR/AP control.
            $currency = $x['currency'] ?: $base;
            $rate = $x['currency'] && $x['currency'] !== $base ? ($x['rate'] ?: 1.0) : 1.0;
            $baseOutstanding = round($x['outstanding'] * $rate, 4);

            $due = Carbon::parse($x['due']);
            $daysPast = $due->lt($asOfC) ? $due->diffInDays($asOfC) : 0;
            $bucket = $this->bucketFor($daysPast);

            $key = $party->id;
            if (! isset($byParty[$key])) {
                $byParty[$key] = ['party_id' => $party->id, 'party' => $party->code.' — '.$party->name, 'current' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd90_plus' => 0.0, 'on_account' => 0.0, 'total' => 0.0, 'foreign' => []];
            }
            $byParty[$key][$bucket] = round($byParty[$key][$bucket] + $baseOutstanding, 2);
            $byParty[$key]['total'] = round($byParty[$key]['total'] + $baseOutstanding, 2);
            if ($currency !== $base) {
                $hasForeign = true;
                $byParty[$key]['foreign'][$currency] = round(($byParty[$key]['foreign'][$currency] ?? 0) + $x['outstanding'], 2);
            }
        }

        // Render the per-currency exposure as a compact label, e.g. "USD 3,000".
        foreach ($byParty as &$row) {
            $row['currencies'] = $row['foreign']
                ? implode(', ', array_map(fn ($cur, $amt) => $cur.' '.number_format($amt, 2), array_keys($row['foreign']), $row['foreign']))
                : '';
            unset($row['foreign']);
        }
        unset($row);

        $rows = array_values($byParty);
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);

        $totals = ['current' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd90_plus' => 0.0, 'total' => 0.0];
        foreach ($rows as $r) {
            foreach (array_merge(self::BUCKETS, ['total']) as $k) {
                $totals[$k] = round($totals[$k] + $r[$k], 2);
            }
        }

        return ['as_of' => $asOf, 'base_currency' => $base, 'has_foreign' => $hasForeign, 'rows' => $rows, 'totals' => $totals];
    }

    private function bucketFor(int $daysPast): string
    {
        return match (true) {
            $daysPast <= 0 => 'current',
            $daysPast <= 30 => 'd1_30',
            $daysPast <= 60 => 'd31_60',
            $daysPast <= 90 => 'd61_90',
            default => 'd90_plus',
        };
    }
}
