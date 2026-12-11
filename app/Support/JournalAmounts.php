<?php

namespace App\Support;

use App\Models\Journal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one amount a person expects to see next to a voucher in Aaj ka Hisaab or
 * "Haal hi ke Kaam": the money that changed hands, not the voucher's debit total.
 *
 * A sale's voucher also carries the cost-of-goods pair (Dr COGS / Cr Stock), so
 * its debit total is bill + cost (a 1,000 sale shows 1,200). Instead:
 *  1. the cash / bank side, when the voucher moved cash (a payment, an expense,
 *     Tankhwa — for a foreign payment this is the cash actually paid, not the
 *     Khata relief at the bill's old rate);
 *  2. else the Khata (ar / ap) side — the bill total for a credit sale/purchase;
 *  3. else the debit total (depreciation, payroll accrual, a GRN).
 * Hand-made vouchers (manual, opening, recurring) always show their full debit
 * total: an opening voucher of cash 50,000 + stock 500,000 is 550,000, not 50,000.
 */
final class JournalAmounts
{
    private const FULL_TOTAL_TYPES = ['manual', 'opening', 'recurring'];

    /**
     * @param  Collection<int, Journal>  $journals
     * @return array<int, float> journal id => amount
     */
    public static function forJournals(Collection $journals): array
    {
        $ids = $journals->pluck('id')->filter()->all();
        if ($ids === []) {
            return [];
        }
        $types = $journals->pluck('type', 'id');

        return DB::table('journal_lines as l')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.journal_id', $ids)
            ->groupBy('l.journal_id')
            ->selectRaw("l.journal_id,
                SUM(CASE WHEN a.control_type IN ('cash', 'bank') THEN l.base_debit ELSE 0 END) as cash_dr,
                SUM(CASE WHEN a.control_type IN ('cash', 'bank') THEN l.base_credit ELSE 0 END) as cash_cr,
                SUM(CASE WHEN a.control_type IN ('ar', 'ap') THEN l.base_debit ELSE 0 END) as party_dr,
                SUM(CASE WHEN a.control_type IN ('ar', 'ap') THEN l.base_credit ELSE 0 END) as party_cr,
                SUM(l.base_debit) as total_dr")
            ->get()
            ->mapWithKeys(function ($row) use ($types) {
                $id = (int) $row->journal_id;
                $total = (float) $row->total_dr;
                $cash = max((float) $row->cash_dr, (float) $row->cash_cr);
                $party = max((float) $row->party_dr, (float) $row->party_cr);

                $amount = match (true) {
                    in_array($types[$id] ?? null, self::FULL_TOTAL_TYPES, true) => $total,
                    $cash > 0.004 => $cash,
                    $party > 0.004 => $party,
                    default => $total,
                };

                return [$id => round($amount, 2)];
            })
            ->all();
    }
}
