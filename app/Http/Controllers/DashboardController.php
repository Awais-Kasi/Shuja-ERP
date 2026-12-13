<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Journal;
use App\Models\PayrollRun;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use App\Support\DocumentLinks;
use App\Support\JournalAmounts;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, TenantManager $tenant): Response
    {
        $company = $tenant->get();
        $companyId = $company?->id;

        $fiscalYear = $company
            ? FiscalYear::query()->orderByDesc('starts_on')->first()
            : null;

        // Net movement per control account across posted journals (debit positive).
        $byControl = $companyId
            ? DB::table('journal_lines as l')
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $companyId)
                ->where('j.status', 'posted')
                ->whereNotNull('a.control_type')
                ->groupBy('a.control_type')
                ->select('a.control_type', DB::raw('SUM(l.base_debit - l.base_credit) as net'))
                ->pluck('net', 'a.control_type')
            : collect();

        $net = fn (string $key) => round((float) ($byControl[$key] ?? 0), 2);

        $inventoryValue = $companyId ? round((float) StockBalance::sum('value'), 2) : 0.0;

        return Inertia::render('dashboard', [
            'kpis' => [
                'cash' => $net('cash'),
                'bank' => $net('bank'),
                'receivables' => $net('ar'),
                'payables' => -$net('ap'),           // payables carry a credit balance
                'inventory' => $inventoryValue,
                'input_tax' => $net('tax'),
            ],
            'stats' => [
                'members' => $company ? $company->users()->count() : 0,
                'currencies' => Currency::where('is_active', true)->count(),
                'periods' => $fiscalYear ? $fiscalYear->periods()->count() : 0,
                'openPeriods' => $fiscalYear ? $fiscalYear->periods()->where('status', 'open')->count() : 0,
            ],
            'counts' => [
                'customers' => $companyId ? Customer::count() : 0,
                'suppliers' => $companyId ? Supplier::count() : 0,
                'items' => $companyId ? Item::count() : 0,
                'employees' => $companyId ? Employee::where('is_active', true)->count() : 0,
            ],
            'today' => $this->todaySummary($companyId),
            'trend' => $this->revenueExpenseTrend($companyId),
            'recent' => $this->recentJournals($companyId, $request->user()),
            'topItems' => $this->topItems($companyId),
            'lowStock' => $this->lowStockItems($companyId),
            'receivables' => $this->partyBalances($companyId, 'ar', Customer::class, 'customers', false),
            'payables' => $this->partyBalances($companyId, 'ap', Supplier::class, 'suppliers', true),
            'payroll' => $this->payrollSummary($companyId),
            'tankhwa' => $this->tankhwaThisMonth($companyId),
            // "Record mehfooz hai?" — only for whoever manages the logins.
            'backup' => $request->user()->can('user.manage') ? $this->backupStatus() : null,
            'fiscalYear' => $fiscalYear ? [
                'name' => $fiscalYear->name,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
                'status' => $fiscalYear->status,
            ] : null,
            'role' => $request->user()->currentRole()?->name,
        ]);
    }

    /**
     * When the nightly database backup (backup:database, 02:00) last wrote a
     * file. Honest either way: an old or missing backup is shown as a warning,
     * because it usually means the server's scheduler cron is not running.
     *
     * @return array{last_at: ?string, days: ?int, count: int}
     */
    private function backupStatus(): array
    {
        $files = glob(storage_path('app/backups').DIRECTORY_SEPARATOR.'*.sql') ?: [];
        $latest = 0;
        foreach ($files as $file) {
            $latest = max($latest, (int) @filemtime($file));
        }

        if ($latest === 0) {
            return ['last_at' => null, 'days' => null, 'count' => 0];
        }

        $at = Carbon::createFromTimestamp($latest, config('app.timezone'));

        return [
            'last_at' => $at->format('d-m-Y h:i A'),
            'days' => (int) $at->copy()->startOfDay()->diffInDays(Carbon::today(), true),
            'count' => count($files),
        ];
    }

    /**
     * Today's headline figures for the dashboard "Aaj" strip — the owner's main
     * daily question answered on the home screen: sales, money in, and expenses.
     *
     * @return array{sales:float,cash_in:float,expenses:float}
     */
    private function todaySummary(?int $companyId): array
    {
        if (! $companyId) {
            return ['sales' => 0.0, 'cash_in' => 0.0, 'expenses' => 0.0];
        }

        $date = Carbon::today()->toDateString();

        $byType = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')
            ->whereDate('j.entry_date', $date)
            ->whereIn('a.type', ['income', 'expense'])
            ->groupBy('a.type')
            ->select('a.type', DB::raw('SUM(l.base_credit - l.base_debit) as net'))
            ->pluck('net', 'a.type');

        $cashIn = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')
            ->whereDate('j.entry_date', $date)
            ->whereIn('a.control_type', ['cash', 'bank'])
            ->sum('l.base_debit');

        return [
            'sales' => round((float) ($byType['income'] ?? 0), 2),
            'cash_in' => round((float) $cashIn, 2),
            'expenses' => round(-(float) ($byType['expense'] ?? 0), 2),
        ];
    }

    /**
     * Revenue vs expense for the last six months, from posted journals.
     *
     * @return array<int, array{month:string,revenue:float,expense:float}>
     */
    private function revenueExpenseTrend(?int $companyId): array
    {
        $start = Carbon::now()->startOfMonth()->subMonths(5);

        // Year-month bucket: PostgreSQL in production; SQLite runs the test suite.
        $ym = match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', j.entry_date)",
            'mysql', 'mariadb' => "DATE_FORMAT(j.entry_date, '%Y-%m')",
            default => "to_char(j.entry_date, 'YYYY-MM')",
        };

        $rows = $companyId
            ? DB::table('journal_lines as l')
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $companyId)
                ->where('j.status', 'posted')
                ->whereIn('a.type', ['income', 'expense'])
                ->whereDate('j.entry_date', '>=', $start->toDateString())
                ->groupBy(DB::raw($ym), 'a.type')
                ->select(DB::raw("{$ym} as ym"), 'a.type', DB::raw('SUM(l.base_credit - l.base_debit) as amt'))
                ->get()
            : collect();

        $lookup = [];
        foreach ($rows as $r) {
            $lookup[$r->ym][$r->type] = (float) $r->amt;
        }

        $trend = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $start->copy()->addMonths($i);
            $ym = $m->format('Y-m');
            $trend[] = [
                'month' => $m->format('M'),
                'revenue' => round((float) ($lookup[$ym]['income'] ?? 0), 2),      // income credit-positive
                'expense' => round(-(float) ($lookup[$ym]['expense'] ?? 0), 2),     // expense debit-positive → flip sign
            ];
        }

        return $trend;
    }

    /**
     * "Haal hi ke Kaam" — the latest entries. The type is the raw code (e.g.
     * 'sales_invoice'); the client turns it into a plain word. Each row carries
     * the bill / raseed it opens (see App\Support\DocumentLinks).
     *
     * @return array<int, array{id:int,number:?string,date:string,type:string,memo:?string,amount:float,url:?string}>
     */
    private function recentJournals(?int $companyId, ?User $user): array
    {
        if (! $companyId) {
            return [];
        }

        $journals = Journal::where('status', 'posted')
            ->orderByDesc('entry_date')->orderByDesc('id')
            ->limit(6)
            ->get();

        $urls = DocumentLinks::forJournals($journals, $user);
        $amounts = JournalAmounts::forJournals($journals);

        return $journals->map(fn (Journal $j) => [
            'id' => $j->id,
            'number' => $j->number,
            'date' => $j->entry_date->toDateString(),
            'type' => DayBookController::displayType($j),
            'memo' => $j->memo,
            'amount' => $amounts[$j->id] ?? 0.0,
            'url' => $urls[$j->id] ?? null,
        ])->all();
    }

    /**
     * "Is Mahine ki Tankhwa" for the Simple-mode card: the total and number of
     * this month's "Tankhwa Dein" salary payments. Tankhwa Dein posts its own
     * 'tankhwa' journal type; older entries were a source-less 'payment' with a
     * "Tankhwa — …" memo, so both are counted. An entry later undone by a
     * reversal voucher is left out.
     *
     * @return array{total:float,count:int}
     */
    private function tankhwaThisMonth(?int $companyId): array
    {
        if (! $companyId) {
            return ['total' => 0.0, 'count' => 0];
        }

        $row = DB::table('journals as j')
            ->join('journal_lines as l', 'l.journal_id', '=', 'j.id')
            ->where('j.company_id', $companyId)
            ->where('j.status', 'posted')
            ->whereDate('j.entry_date', '>=', Carbon::now()->startOfMonth()->toDateString())
            ->whereDate('j.entry_date', '<=', Carbon::now()->endOfMonth()->toDateString())
            ->where(function ($q) {
                // Tankhwa Dein, plus salary paid out of a Mahana Tankhwa (payroll) run.
                $q->whereIn('j.type', ['tankhwa', 'payroll_payment'])
                    ->orWhere(function ($q) {
                        $q->where('j.type', 'payment')
                            ->whereNull('j.source_type')
                            ->where('j.memo', 'like', 'Tankhwa — %');
                    });
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('journals as r')
                    ->whereColumn('r.reverses_id', 'j.id')
                    ->where('r.status', 'posted');
            })
            ->selectRaw('COUNT(DISTINCT j.id) as cnt, COALESCE(SUM(l.base_debit), 0) as total')
            ->first();

        return [
            'total' => round((float) ($row->total ?? 0), 2),
            'count' => (int) ($row->cnt ?? 0),
        ];
    }

    /**
     * Outstanding balance per party (customer receivables / supplier payables).
     *
     * @return array<int, array{name:string,balance:float}>
     */
    private function partyBalances(?int $companyId, string $control, string $partyClass, string $table, bool $creditPositive): array
    {
        if (! $companyId) {
            return [];
        }

        $morph = (new $partyClass)->getMorphClass();
        $sign = $creditPositive ? 'l.base_credit - l.base_debit' : 'l.base_debit - l.base_credit';

        return DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join("{$table} as t", 't.id', '=', 'l.party_id')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')
            ->where('a.control_type', $control)
            ->where('l.party_type', $morph)
            ->groupBy('t.id', 't.name')
            ->havingRaw("SUM({$sign}) > 0.005")
            ->select('t.name', DB::raw("SUM({$sign}) as bal"))
            ->orderByDesc('bal')
            ->limit(5)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'balance' => round((float) $r->bal, 2)])
            ->all();
    }

    /**
     * @return array{number:?string,period:?string,status:?string,employees:int,gross:float,net:float}|null
     */
    private function payrollSummary(?int $companyId): ?array
    {
        if (! $companyId) {
            return null;
        }

        $run = PayrollRun::whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->withCount('payslips')
            ->orderByDesc('period_year')->orderByDesc('period_month')
            ->first();

        if (! $run) {
            return null;
        }

        $months = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];

        return [
            'number' => $run->number,
            'period' => $months[$run->period_month].' '.$run->period_year,
            'status' => $run->status,
            'employees' => $run->payslips_count,
            'gross' => round((float) $run->gross_total, 2),
            'net' => round((float) $run->net_total, 2),
        ];
    }

    /**
     * Items at or below their reorder level — "ye maal khatam ho raha hai".
     *
     * @return array<int, array{code:string,name:string,on_hand:float,reorder:float}>
     */
    private function lowStockItems(?int $companyId): array
    {
        if (! $companyId) {
            return [];
        }

        return DB::table('items as i')
            ->leftJoin('stock_balances as s', 's.item_id', '=', 'i.id')
            ->where('i.company_id', $companyId)
            ->where('i.is_active', true)
            ->where('i.tracks_inventory', true)
            ->where('i.reorder_level', '>', 0)
            ->groupBy('i.id', 'i.code', 'i.name', 'i.reorder_level')
            ->havingRaw('COALESCE(SUM(s.quantity), 0) <= i.reorder_level')
            ->select('i.code', 'i.name', 'i.reorder_level', DB::raw('COALESCE(SUM(s.quantity), 0) as on_hand'))
            ->orderByRaw('COALESCE(SUM(s.quantity), 0) asc')
            ->limit(12)
            ->get()
            ->map(fn ($r) => [
                'code' => $r->code,
                'name' => $r->name,
                'on_hand' => round((float) $r->on_hand, 2),
                'reorder' => round((float) $r->reorder_level, 2),
            ])
            ->all();
    }

    /**
     * @return array<int, array{code:string,name:string,value:float}>
     */
    private function topItems(?int $companyId): array
    {
        if (! $companyId) {
            return [];
        }

        return DB::table('stock_balances as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->where('s.company_id', $companyId)
            ->groupBy('i.id', 'i.code', 'i.name')
            ->havingRaw('SUM(s.value) > 0')
            ->select('i.code', 'i.name', DB::raw('SUM(s.value) as val'))
            ->orderByDesc('val')
            ->limit(5)
            ->get()
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'value' => round((float) $r->val, 2)])
            ->all();
    }
}
