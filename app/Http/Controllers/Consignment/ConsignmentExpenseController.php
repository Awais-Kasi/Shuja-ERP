<?php

namespace App\Http\Controllers\Consignment;

use App\Consignment\ConsignmentException;
use App\Consignment\ConsignmentExpenseService;
use App\Http\Controllers\Controller;
use App\Inventory\InventoryException;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\ConsignmentDispatch;
use App\Models\ConsignmentExpense;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ConsignmentExpenseController extends Controller
{
    public function create(Request $request): Response
    {
        $dispatch = ConsignmentDispatch::with('toWarehouse:id,code,name', 'lines.item:id,code,name')
            ->findOrFail($request->integer('dispatch_id'));

        return Inertia::render('consignment/expenses/create', [
            'dispatch' => [
                'id' => $dispatch->id,
                'number' => $dispatch->number,
                'warehouse' => $dispatch->toWarehouse->code.' — '.$dispatch->toWarehouse->name,
                'warehouse_id' => $dispatch->to_warehouse_id,
                'items' => $dispatch->lines->map(fn ($l) => $l->item->code.' — '.$l->item->name),
            ],
            // Paid in cash / from a bank, or owed to the carrier (Supplier ka udhaar).
            'accounts' => Account::whereIn('control_type', ['cash', 'bank', 'ap'])
                ->where('is_group', false)->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'control_type'])
                ->map(fn ($a) => ['id' => $a->id, 'label' => $a->code.' — '.$a->name, 'control_type' => $a->control_type]),
            'suppliers' => Supplier::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request, ConsignmentExpenseService $service, TenantManager $tenant): RedirectResponse
    {
        $scoped = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $tenant->id());
        $validated = $request->validate([
            'consignment_dispatch_id' => ['required', 'integer', $scoped('consignment_dispatches')],
            'warehouse_id' => ['required', 'integer', $scoped('warehouses')],
            'credit_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank', 'ap'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
            // Owed (Supplier ka udhaar): whose khata it lands in.
            'supplier_id' => [
                Rule::requiredIf(fn () => Account::whereKey((int) $request->input('credit_account_id'))->value('control_type') === 'ap'),
                'nullable', 'integer', $scoped('suppliers'),
            ],
            'expense_date' => ['required', 'date'],
            'allocation_basis' => ['required', 'in:value,quantity'],
            'memo' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.expense_type' => ['required', 'in:freight,transport,loading,labour,other'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0'],
            'lines.*.capitalise' => ['boolean'],
        ], [
            'supplier_id.required' => 'Supplier chunein — kharcha udhaar par hai to udhaar kis ka hai?',
        ], [
            'consignment_dispatch_id' => 'Dispatch',
            'warehouse_id' => 'Godown',
            'credit_account_id' => 'Kis khate se diya',
            'supplier_id' => 'Supplier',
            'expense_date' => 'Tareekh',
            'allocation_basis' => 'Kharcha baantne ka tareeqa',
            'lines' => 'Kharche',
            'lines.*.expense_type' => 'Kharche ki qisam',
            'lines.*.amount' => 'Raqam',
        ]);

        // Draft + posting in one transaction: a failure leaves nothing half-saved.
        try {
            $expense = DB::transaction(function () use ($validated, $tenant, $service) {
                $expense = ConsignmentExpense::create([
                    'company_id' => $tenant->id(),
                    'consignment_dispatch_id' => $validated['consignment_dispatch_id'],
                    'warehouse_id' => $validated['warehouse_id'],
                    'credit_account_id' => $validated['credit_account_id'],
                    'party_type' => ! empty($validated['supplier_id']) ? (new Supplier)->getMorphClass() : null,
                    'party_id' => $validated['supplier_id'] ?? null,
                    'expense_date' => $validated['expense_date'],
                    'allocation_basis' => $validated['allocation_basis'],
                    'memo' => $validated['memo'] ?? null,
                    'status' => 'draft',
                ]);
                foreach ($validated['lines'] as $line) {
                    $expense->lines()->create([
                        'company_id' => $tenant->id(),
                        'expense_type' => $line['expense_type'],
                        'amount' => $line['amount'],
                        'capitalise' => $line['capitalise'] ?? true,
                    ]);
                }
                $service->post($expense);

                return $expense;
            });
        } catch (ConsignmentException|InventoryException|PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        // Land on a page the consignment.expense.manage role can access (dispatches.show is manage-gated).
        return redirect()->route('consignment.expenses.create', ['dispatch_id' => $validated['consignment_dispatch_id']])
            ->with('success', "Kharcha {$expense->number} darj ho gaya.");
    }

    public function reverse(ConsignmentExpense $expense, ConsignmentExpenseService $service): RedirectResponse
    {
        $dispatchId = $expense->consignment_dispatch_id;
        try {
            $service->reverse($expense);
        } catch (ConsignmentException|InventoryException|PostingException $e) {
            return back()->withErrors(['reversal' => $e->getMessage()]);
        }

        return redirect()->route('consignment.dispatches.show', $dispatchId)->with('success', "Kharcha {$expense->number} wapas ho gaya.");
    }
}
