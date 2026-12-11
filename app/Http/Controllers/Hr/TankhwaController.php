<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\Employee;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            'month' => now()->format('F Y'),
            'baseCurrency' => $tenant->get()->base_currency,
        ]);
    }

    public function store(Request $request, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $tenant->id())],
            'amount' => ['required', 'numeric', 'gt:0'],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())],
            'pay_date' => ['required', 'date'],
            'month' => ['nullable', 'string', 'max:40'],
        ]);

        $employee = Employee::findOrFail($validated['employee_id']);

        // Salary expense account: the employee's own, else 6100 Salaries & Wages.
        $expenseAccountId = $employee->salary_expense_account_id
            ?: Account::where('code', '6100')->where('is_group', false)->value('id');
        if (! $expenseAccountId) {
            return back()->withErrors(['posting' => 'Tankhwa ka khata (6100) nahi mila. Admin se kahein.'])->withInput();
        }

        $cashBank = Account::whereKey($validated['account_id'])->first();
        $amount = round((float) $validated['amount'], 2);
        $month = $validated['month'] ?? now()->format('F Y');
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
