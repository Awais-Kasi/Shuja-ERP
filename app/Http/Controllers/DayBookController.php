<?php

namespace App\Http\Controllers;

use App\Ledger\JournalFilters;
use App\Models\Journal;
use App\Support\DocumentLinks;
use App\Support\JournalAmounts;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Aaj ka Hisaab" — a one-glance day book (roznamcha): the day's sales, the cost
 * of the goods sold (Maal ki laagat), other expenses, cash in / cash out and the
 * list of every entry posted that day. Printable.
 * Each entry opens the bill / raseed it came from, so the owner never has to
 * read an accountant's voucher.
 */
class DayBookController extends Controller
{
    public function index(Request $request, TenantManager $tenant): Response
    {
        $companyId = $tenant->id();
        // A date that can't be read (e.g. a hand-edited link) just shows today.
        $date = (rescue(fn () => $request->date('date'), null, false) ?: Carbon::today())->toDateString();

        // The day's lines, without the year-end close (bookkeeping, not business)
        // and without a mistake entered and undone the same day.
        $day = fn () => JournalFilters::withoutSameDayReversals(JournalFilters::withoutYearEndClose(
            DB::table('journal_lines as l')
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $companyId)->where('j.status', 'posted')
                ->whereDate('j.entry_date', $date)
        ), $date);

        // Income credit-positive, expense debit-positive. Sales = sales revenue
        // (41xx); other income (a sold machine, interest, FX) is kept apart, and
        // the cost of the goods sold (5xxx) is not "Kharcha".
        $income = $companyId
            ? $day()->where('a.type', 'income')
                ->selectRaw("COALESCE(SUM(CASE WHEN a.code LIKE '41%' THEN l.base_credit - l.base_debit ELSE 0 END), 0) as sales")
                ->selectRaw("COALESCE(SUM(CASE WHEN a.code LIKE '41%' THEN 0 ELSE l.base_credit - l.base_debit END), 0) as other")
                ->first()
            : null;
        $expense = $companyId
            ? $day()->where('a.type', 'expense')
                ->selectRaw("COALESCE(SUM(CASE WHEN a.code LIKE '5%' THEN l.base_debit - l.base_credit ELSE 0 END), 0) as cogs")
                ->selectRaw("COALESCE(SUM(CASE WHEN a.code LIKE '5%' THEN 0 ELSE l.base_debit - l.base_credit END), 0) as other")
                ->first()
            : null;

        $sales = round((float) ($income->sales ?? 0), 2);
        $otherIncome = round((float) ($income->other ?? 0), 2);
        $cogs = round((float) ($expense->cogs ?? 0), 2);
        $expenses = round((float) ($expense->other ?? 0), 2);

        // Cash & bank movement for the day.
        // Money moved between our own cash / bank khate is neither in nor out.
        $cash = $companyId
            ? JournalFilters::withoutInternalMoves($day())->whereIn('a.control_type', ['cash', 'bank'])
                ->selectRaw('SUM(l.base_debit) as inflow, SUM(l.base_credit) as outflow')
                ->first()
            : null;

        $cashIn = round((float) ($cash->inflow ?? 0), 2);
        $cashOut = round((float) ($cash->outflow ?? 0), 2);

        // Roznamcha — every entry posted on the day, each with the screen it opens.
        $vouchers = [];
        if ($companyId) {
            $journals = Journal::where('status', 'posted')
                ->whereDate('entry_date', $date)
                ->orderByDesc('id')
                ->get();

            $urls = DocumentLinks::forJournals($journals, $request->user());
            $amounts = JournalAmounts::forJournals($journals);

            $vouchers = $journals->map(fn (Journal $j) => [
                'id' => $j->id,
                'number' => $j->number,
                'type' => self::displayType($j),
                'memo' => $j->memo,
                'amount' => $amounts[$j->id] ?? 0.0,
                'url' => $urls[$j->id] ?? null,
            ])->all();
        }

        return Inertia::render('day-book/index', [
            'date' => $date,
            'prevDate' => Carbon::parse($date)->subDay()->toDateString(),
            'nextDate' => Carbon::parse($date)->addDay()->toDateString(),
            'isToday' => $date === Carbon::today()->toDateString(),
            'summary' => [
                'sales' => $sales,
                'cogs' => $cogs,
                'expenses' => $expenses,
                'other_income' => $otherIncome,
                'cash_in' => $cashIn,
                'cash_out' => $cashOut,
                // The day's profit: all income less the cost of goods sold and all expenses.
                'net' => round($sales + $otherIncome - $cogs - $expenses, 2),
            ],
            'vouchers' => $vouchers,
        ]);
    }

    /**
     * The raw journal type code the client maps to a plain word (journalTypeLabel).
     * Older "Tankhwa Dein" entries were posted as a source-less 'payment' with a
     * "Tankhwa — …" memo; report those as 'tankhwa' so the owner reads "Tankhwa",
     * not "Paisa diya".
     */
    public static function displayType(Journal $journal): string
    {
        $type = (string) $journal->type;

        if ($type === 'payment' && $journal->source_type === null
            && str_starts_with((string) $journal->memo, 'Tankhwa — ')) {
            return 'tankhwa';
        }

        return $type;
    }
}
