<?php

namespace App\Ledger;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Shared WHERE clauses for raw journal queries (journals aliased, e.g. "j").
 */
final class JournalFilters
{
    /**
     * Leave out the year-end close: the "closing" voucher that sweeps income and
     * expense into Retained Earnings, and the ulta voucher that undoes it when a
     * year is reopened (posted as a plain 'reversal'). They are bookkeeping, not
     * the year's business — counted as activity they wipe out the year's profit
     * in every P&L-style figure (Nafa-Nuksan, day book, trend, budget, cash flow).
     * Balance views (trial balance, balance sheet, ledger) keep them.
     */
    public static function withoutYearEndClose(Builder $query, string $alias = 'j'): Builder
    {
        return $query
            ->where("{$alias}.type", '!=', 'closing')
            ->where(function (Builder $w) use ($alias) {
                $w->whereNull("{$alias}.reverses_id")
                    ->orWhereNotIn("{$alias}.reverses_id", fn (Builder $s) => $s->select('c.id')->from('journals as c')->where('c.type', 'closing'));
            });
    }

    /**
     * Leave out vouchers that only move money between the business's own cash
     * and bank khate (Paisa ek khate se doosre mein, its ulta, a hand-made
     * Dr Bank / Cr Cash): the money never came in or went out, so counting it
     * would show the same 10,000 as "aaya" and "gaya". Use for cash in / out.
     */
    public static function withoutInternalMoves(Builder $query, string $alias = 'j'): Builder
    {
        return $query->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
            ->from('journal_lines as im')
            ->join('accounts as ima', 'ima.id', '=', 'im.account_id')
            ->whereColumn('im.journal_id', "{$alias}.id")
            ->where(fn (Builder $w) => $w->whereNull('ima.control_type')
                ->orWhereNotIn('ima.control_type', ['cash', 'bank'])));
    }

    /**
     * Leave out a voucher and its ulta (reversal) when BOTH fall on $date: a
     * mistake undone the same day moved no money, so it must not show as
     * "paisa aaya / gaya". A reversal on a later day still counts on that day.
     */
    public static function withoutSameDayReversals(Builder $query, string $date, string $alias = 'j'): Builder
    {
        return $query
            // not an original whose ulta is dated the same day
            ->whereNotExists(fn (Builder $q) => $q->select(DB::raw(1))->from('journals as rv')
                ->whereColumn('rv.reverses_id', "{$alias}.id")
                ->where('rv.status', 'posted')
                ->whereDate('rv.entry_date', $date))
            // not an ulta whose original is dated the same day
            ->where(fn (Builder $w) => $w->whereNull("{$alias}.reverses_id")
                ->orWhereNotExists(fn (Builder $q) => $q->select(DB::raw(1))->from('journals as og')
                    ->whereColumn('og.id', "{$alias}.reverses_id")
                    ->whereDate('og.entry_date', $date)));
    }
}
