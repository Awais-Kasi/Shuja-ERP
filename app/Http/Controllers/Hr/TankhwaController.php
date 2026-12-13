<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\Employee;
use App\Models\Journal;
use App\Models\Payslip;
use App\Support\MoneyEntries;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One-screen "Tankhwa Dein": pick a mulazim, the amount is pre-filled from their
 * saved monthly salary, choose Cash/Bank, and it posts a simple balanced journal
 * (Dr salary expense / Cr cash|bank) behind the scenes. This is the shopkeeper's
 * "I paid Falan his salary" — the full payroll run (EOBI/PF/tax) stays for Full mode.
 */
class TankhwaController extends Controller
{
    public function create(TenantManager $tenant): Response
    {
        return Inertia::render('tankhwa/create', [
            'employees' => Employee::where('is_active', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'basic_salary', 'house_rent', 'medical', 'conveyance', 'other_allowance', 'salary_expense_account_id', 'cost_center_id'])
                ->map(fn (Employee $e) => [
                    'id' => $e->id,
                    'name' => $e->name,
                    'code' => $e->code,
                    'salary' => $e->grossEarnings(),
                ]),
            'accounts' => Account::whereIn('control_type', ['cash', 'bank'])->where('is_group', false)
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'control_type']),
            'today' => now()->toDateString(),
            'month' => now()->format('Y-m'),
            'months' => self::monthOptions(),
            'baseCurrency' => $tenant->get()->base_currency,
        ]);
    }

    /**
     * "Di gayi Tankhwa" — every Tankhwa Dein payment in a date range (this month
     * by default), with a "Galti? Wapas karein" on each row.
     */
    public function index(Request $request): Response
    {
        [$from, $to] = MoneyEntries::range($request);

        $rows = MoneyEntries::page('tankhwa', $from, $to)->through(function (array $r) {
            // The memo is "Tankhwa — name — Month Year".
            $parts = explode(' — ', (string) $r['memo']);

            return $r + [
                'employee' => $parts[1] ?? $r['reference'],
                'month' => count($parts) >= 3 ? end($parts) : null,
            ];
        });

        return Inertia::render('tankhwa/index', [
            'rows' => $rows,
            'total' => MoneyEntries::total('tankhwa', $from, $to),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** Undo one Tankhwa Dein: the opposite (ulta) voucher puts the money back. */
    public function reverse(Journal $journal, PostingEngine $engine): RedirectResponse
    {
        if ($journal->type !== 'tankhwa' || $journal->reverses_id !== null) {
            return back()->with('error', 'Yeh tankhwa yahan se wapas nahi ho sakti.');
        }

        try {
            $reversal = $engine->reverse($journal);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Tankhwa {$journal->number} wapas ho gayi — paisa wapas khate mein aa gaya (ulta voucher {$reversal->number}).");
    }

    /**
     * The months offered on the form: next month, this month and the eleven
     * before it (value Y-m, label "December 2026").
     *
     * @return array<int, array{value: string, label: string}>
     */
    private static function monthOptions(): array
    {
        $months = [];
        $m = now()->startOfMonth()->addMonth();
        for ($i = 0; $i < 13; $i++) {
            $months[] = ['value' => $m->format('Y-m'), 'label' => $m->format('F Y')];
            $m = $m->subMonth();
        }

        return $months;
    }

    /**
     * Tankhwa payments to this mulazim for this month that still stand (not
     * undone). Newer entries point at the employee; older ones only carry the
     * name as their reference.
     *
     * @return Collection<int, Journal>
     */
    private function alreadyPaid(Employee $employee, string $month): Collection
    {
        return Journal::query()
            ->where('type', 'tankhwa')
            ->where('status', 'posted')
            ->whereNull('reverses_id')
            ->whereDoesntHave('reversedBy')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('source_type', $employee->getMorphClass())->where('source_id', $employee->id))
                ->orWhere(fn ($w) => $w->whereNull('source_type')->where('reference', $employee->name)))
            ->where('memo', 'like', '% — '.$month)
            ->withSum('lines as amount', 'base_debit')
            ->orderBy('entry_date')
            ->get(['id', 'number', 'entry_date']);
    }

    /**
     * The same month's salary paid some OTHER way: a pakki payroll run for that
     * month with a payslip for this mulazim, or a Nai Kharcha "Tankhwa (cash)"
     * (salary account 6100) in that month naming them. Read-only checks.
     *
     * @return Collection<int, string>
     */
    private function paidElsewhere(Employee $employee, string $month): Collection
    {
        try {
            $start = Carbon::createFromFormat('!F Y', $month);
        } catch (\Throwable) {
            return collect(); // a free-text month we cannot place in the calendar
        }
        if (! $start) {
            return collect();
        }
        $end = $start->copy()->endOfMonth();

        $found = collect();

        $slips = Payslip::query()
            ->where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q->where('period_year', $start->year)->where('period_month', $start->month)
                ->whereIn('status', ['posted', 'partially_paid', 'paid']))
            ->with('payrollRun:id,number')
            ->get();
        foreach ($slips as $slip) {
            $found->push('payroll '.$slip->payrollRun->number.' (Rs '.number_format((float) $slip->net_pay, 0).')');
        }

        $salaryAccountIds = Account::where('code', '6100')->pluck('id')
            ->push($employee->salary_expense_account_id)->filter()->unique()->all();
        $name = mb_strtolower($employee->name);
        $kharchay = Journal::query()
            ->where('type', 'expense')
            ->where('status', 'posted')
            ->whereNull('reverses_id')
            ->whereDoesntHave('reversedBy')
            ->whereDate('entry_date', '>=', $start->toDateString())
            ->whereDate('entry_date', '<=', $end->toDateString())
            ->whereHas('lines', fn ($q) => $q->whereIn('account_id', $salaryAccountIds)->where('base_debit', '>', 0))
            ->where(fn ($q) => $q->whereRaw('LOWER(reference) = ?', [$name])
                ->orWhereRaw('LOWER(memo) LIKE ?', ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $name).'%']))
            ->withSum('lines as amount', 'base_debit')
            ->get(['id', 'number', 'entry_date']);
        foreach ($kharchay as $j) {
            $found->push('Kharcha '.$j->number.' (Rs '.number_format((float) $j->amount, 0).', '.$j->entry_date->format('d-m-Y').')');
        }

        return $found;
    }

    public function store(Request $request, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $tenant->id())],
            'amount' => ['required', 'numeric', 'gt:0'],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
            'pay_date' => ['required', 'date'],
            'month' => ['nullable', 'string', 'max:40'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ]);

        $employee = Employee::findOrFail($validated['employee_id']);

        // The form sends Y-m; older clients sent the label itself.
        $monthInput = trim((string) ($validated['month'] ?? ''));
        $month = match (true) {
            $monthInput === '' => now()->format('F Y'),
            (bool) preg_match('/^\d{4}-\d{2}$/', $monthInput) => Carbon::createFromFormat('!Y-m', $monthInput)->format('F Y'),
            default => $monthInput,
        };

        // Paying the same month twice is usually a mistake (a double tap, or two
        // people paying) — warn first; an advance / part payment can still go
        // ahead with "Haan, phir bhi dein".
        $paid = $this->alreadyPaid($employee, $month)->toBase()
            ->map(fn (Journal $j) => $j->number.' (Rs '.number_format((float) $j->amount, 0).', '.$j->entry_date->format('d-m-Y').')')
            ->merge($this->paidElsewhere($employee, $month));
        if ($paid->isNotEmpty() && ! $request->boolean('confirm_duplicate')) {
            $list = $paid->implode(', ');

            return back()->withErrors([
                'duplicate' => "{$employee->name} ko {$month} ki tankhwa pehle hi di ja chuki hai: {$list}. Dobara dena ho to \"Haan, phir bhi dein\" dabayein.",
            ])->withInput();
        }

        // Salary expense account: the employee's own, else 6100 Salaries & Wages.
        $expenseAccountId = $employee->salary_expense_account_id
            ?: Account::where('code', '6100')->where('is_group', false)->value('id');
        if (! $expenseAccountId) {
            return back()->withErrors(['posting' => 'Tankhwa ka khata (6100) nahi mila. Admin se kahein.'])->withInput();
        }

        $cashBank = Account::whereKey($validated['account_id'])->first();
        $amount = round((float) $validated['amount'], 2);
        $memo = "Tankhwa — {$employee->name} — {$month}";

        try {
            $engine->post(new LedgerEntry(
                entryDate: $validated['pay_date'],
                type: 'tankhwa',
                memo: $memo,
                reference: $employee->name,
                lines: [
                    LedgerLine::debit($expenseAccountId, $amount, $memo, $employee->cost_center_id),
                    LedgerLine::credit($cashBank->id, $amount, 'Paid from '.$cashBank->name),
                ],
                source: $employee,
            ));
        } catch (PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        // Show it in Aaj ka Hisaab when the user may open that; an HR-only login
        // stays here (a 403 page would eat the toast and invite a double payment).
        return redirect()->route($request->user()?->can('accounting.report.view') ? 'day-book' : 'hr.tankhwa.create')
            ->with('success', "Tankhwa de di — {$employee->name}, Rs ".number_format($amount, 0).'.');
    }
}
