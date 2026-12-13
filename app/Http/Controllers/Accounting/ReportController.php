<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Ledger\FiscalCalendar;
use App\Ledger\LedgerReports;
use App\Models\Account;
use App\Models\FiscalYear;
use App\Support\Tenancy\TenantManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function trialBalance(Request $request, LedgerReports $reports): Response
    {
        $asOf = $this->dateParam($request, 'as_of') ?? now()->toDateString();

        return Inertia::render('accounting/reports/trial-balance', [
            'report' => $reports->trialBalance($asOf),
        ]);
    }

    public function generalLedger(Request $request, LedgerReports $reports): Response
    {
        $accounts = Account::query()
            ->where('is_group', false)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (Account $a) => ['id' => $a->id, 'label' => $a->code.' — '.$a->name]);

        $accountId = $request->integer('account_id') ?: null;
        $from = $this->dateParam($request, 'from') ?? $this->fiscalYearStart();
        $to = $this->dateParam($request, 'to') ?? now()->toDateString();

        $statement = null;
        if ($accountId) {
            $account = Account::findOrFail($accountId);
            $statement = $reports->generalLedger($account, $from, $to);
        }

        return Inertia::render('accounting/reports/general-ledger', [
            'accounts' => $accounts,
            'filters' => ['account_id' => $accountId, 'from' => $from, 'to' => $to],
            'statement' => $statement,
        ]);
    }

    public function incomeStatement(Request $request, LedgerReports $reports): Response
    {
        $from = $this->dateParam($request, 'from') ?? $this->fiscalYearStart();
        $to = $this->dateParam($request, 'to') ?? now()->toDateString();

        return Inertia::render('accounting/reports/income-statement', [
            'report' => $reports->incomeStatement($from, $to),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function balanceSheet(Request $request, LedgerReports $reports): Response
    {
        $asOf = $this->dateParam($request, 'as_of') ?? now()->toDateString();

        return Inertia::render('accounting/reports/balance-sheet', [
            'report' => $reports->balanceSheet($asOf),
        ]);
    }

    public function cashFlow(Request $request, LedgerReports $reports): Response
    {
        $from = $this->dateParam($request, 'from') ?? $this->fiscalYearStart();
        $to = $this->dateParam($request, 'to') ?? now()->toDateString();

        return Inertia::render('accounting/reports/cash-flow', [
            'report' => $reports->cashFlow($from, $to),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /**
     * A date from the query string, or null when it is missing or unreadable
     * (e.g. ?as_of=abc) — the report then falls back to its default instead of
     * failing with a server error.
     */
    private function dateParam(Request $request, string $key): ?string
    {
        return rescue(fn () => $request->date($key)?->toDateString(), null, false);
    }

    /**
     * First day of the accounting year holding today (e.g. 1 July for a July
     * company), so "this year's" profit and cash flow match the business's year,
     * not the calendar year.
     */
    private function fiscalYearStart(): string
    {
        $today = now()->toDateString();
        $year = FiscalYear::query()
            ->whereDate('starts_on', '<=', $today)
            ->whereDate('ends_on', '>=', $today)
            ->first();
        if ($year) {
            return $year->starts_on->toDateString();
        }

        $company = app(TenantManager::class)->get();

        return $company
            ? app(FiscalCalendar::class)->yearStartFor($company, CarbonImmutable::parse($today))->toDateString()
            : now()->startOfYear()->toDateString();
    }
}
