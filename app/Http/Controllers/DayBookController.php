<?php

namespace App\Http\Controllers;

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
 * "Aaj ka Hisaab" — a one-glance day book (roznamcha): the day's sales, expenses,
 * cash in / cash out and the list of every entry posted that day. Printable.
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

        // Income (credit-positive) and expense (debit-positive) totals for the day.
        $byType = $companyId
            ? DB::table('journal_lines as l')
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $companyId)->where('j.status', 'posted')
                ->whereDate('j.entry_date', $date)
                ->whereIn('a.type', ['income', 'expense'])
                ->groupBy('a.type')
                ->select('a.type', DB::raw('SUM(l.base_credit - l.base_debit) as net'))
                ->pluck('net', 'a.type')
            : collect();

        $sales = round((float) ($byType['income'] ?? 0), 2);         // credit positive
        $expenses = round(-(float) ($byType['expense'] ?? 0), 2);    // expense is debit positive

        // Cash & bank movement for the day.
        $cash = $companyId
            ? DB::table('journal_lines as l')
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $companyId)->where('j.status', 'posted')
                ->whereDate('j.entry_date', $date)
                ->whereIn('a.control_type', ['cash', 'bank'])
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
                'expenses' => $expenses,
                'cash_in' => $cashIn,
                'cash_out' => $cashOut,
                'net' => round($sales - $expenses, 2),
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
