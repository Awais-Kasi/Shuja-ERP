<?php

namespace App\Support;

use App\Models\Journal;
use App\Models\JournalLine;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

/**
 * The lists behind "Saare Kharchay" and "Di gayi Tankhwa": one-screen money
 * entries are plain two-line vouchers (expense / salary account on one side,
 * Cash or Bank on the other), so both lists read them the same way.
 */
class MoneyEntries
{
    /**
     * A Y-m-d range from ?from=&to= (default: this month so far).
     *
     * @return array{0: string, 1: string}
     */
    public static function range(Request $request): array
    {
        $valid = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;
        $from = $valid($request->query('from')) ? $request->query('from') : now()->startOfMonth()->toDateString();
        $to = $valid($request->query('to')) ? $request->query('to') : now()->toDateString();
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to];
    }

    /**
     * Posted entries of one voucher type in the range, newest first. Each row:
     * number, date, amount, the debit (what) and credit (from) accounts, the
     * reference / memo, and the ulta voucher's number when it was undone.
     */
    public static function page(string $type, string $from, string $to, int $perPage = 30): LengthAwarePaginator
    {
        return Journal::query()
            ->where('type', $type)
            ->where('status', 'posted')
            ->whereNull('reverses_id')
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->with(['lines.account:id,code,name,control_type', 'reversedBy:id,reverses_id,number'])
            ->orderByDesc('entry_date')->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(function (Journal $j) {
                /** @var JournalLine|null $what */
                $what = $j->lines->first(fn (JournalLine $l) => (float) $l->base_debit > 0);
                /** @var JournalLine|null $from */
                $from = $j->lines->first(fn (JournalLine $l) => (float) $l->base_credit > 0);

                return [
                    'id' => $j->id,
                    'number' => $j->number,
                    'date' => $j->entry_date->toDateString(),
                    'amount' => round((float) $j->lines->sum('base_debit'), 2),
                    'account_code' => $what?->account?->code,
                    'account_name' => $what?->account?->name,
                    'paid_from' => $from?->account?->control_type === 'cash' ? 'Cash (Naqdi)' : $from?->account?->name,
                    'from_account' => $from?->account?->name,
                    'from_kind' => $from?->account?->control_type,
                    'to_kind' => $what?->account?->control_type,
                    'reference' => $j->reference,
                    'memo' => $j->memo,
                    'source_id' => $j->source_id,
                    'reversed_by' => $j->reversedBy?->number,
                ];
            });
    }

    /** Total of the entries in the range that still stand (not undone). */
    public static function total(string $type, string $from, string $to): float
    {
        return round((float) JournalLine::query()
            ->join('journals as j', 'j.id', '=', 'journal_lines.journal_id')
            ->where('j.type', $type)
            ->where('j.status', 'posted')
            ->whereNull('j.reverses_id')
            ->whereNotExists(fn ($q) => $q->from('journals as r')->whereColumn('r.reverses_id', 'j.id'))
            ->whereDate('j.entry_date', '>=', $from)
            ->whereDate('j.entry_date', '<=', $to)
            ->sum('journal_lines.base_debit'), 2);
    }
}
