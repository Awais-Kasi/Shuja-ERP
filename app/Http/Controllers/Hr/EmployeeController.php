<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Employee;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeController extends Controller
{
    public function index(): Response
    {
        $employees = Employee::query()
            ->with(['costCenter:id,code,name'])
            ->orderBy('code')
            ->get()
            ->map(fn (Employee $e) => [
                'id' => $e->id,
                'code' => $e->code,
                'name' => $e->name,
                'designation' => $e->designation,
                'department' => $e->department,
                'employment_type' => $e->employment_type,
                'payment_method' => $e->payment_method,
                'cost_center' => $e->costCenter?->code,
                'gross' => $e->grossEarnings(),
                'is_active' => (bool) $e->is_active,
                // Everything the "Badlein" dialog shows.
                'edit' => [
                    'code' => $e->code,
                    'name' => $e->name,
                    'designation' => $e->designation ?? '',
                    'department' => $e->department ?? '',
                    'employment_type' => $e->employment_type,
                    'payment_method' => $e->payment_method,
                    'cost_center_id' => $e->cost_center_id ? (string) $e->cost_center_id : '',
                    'salary_expense_account_id' => $e->salary_expense_account_id ? (string) $e->salary_expense_account_id : '',
                    'cnic' => $e->cnic ?? '',
                    'eobi_no' => $e->eobi_no ?? '',
                    'bank_name' => $e->bank_name ?? '',
                    'bank_account_no' => $e->bank_account_no ?? '',
                    'phone' => $e->phone ?? '',
                    'basic_salary' => self::plain($e->basic_salary),
                    'house_rent' => self::plain($e->house_rent),
                    'medical' => self::plain($e->medical),
                    'conveyance' => self::plain($e->conveyance),
                    'other_allowance' => self::plain($e->other_allowance),
                    'date_joined' => $e->date_joined?->toDateString() ?? '',
                    'is_active' => (bool) $e->is_active,
                ],
            ]);

        return Inertia::render('hr/employees/index', [
            'employees' => $employees,
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'salaryAccounts' => Account::where('type', 'expense')->where('is_group', false)
                ->orderBy('code')->get(['id', 'code', 'name']),
            'nextCode' => $this->nextCode($employees->pluck('code')),
            'summary' => [
                'total' => $employees->count(),
                'active' => $employees->where('is_active', true)->count(),
                'monthly_gross' => round($employees->where('is_active', true)->sum('gross'), 2),
            ],
        ]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $data = $this->validated($request, $tenant);

        Employee::create($data + ['company_id' => $tenant->id()]);

        return back()->with('success', "Mulazim {$data['name']} shamil ho gaya.");
    }

    public function update(Request $request, Employee $employee, TenantManager $tenant): RedirectResponse
    {
        $data = $this->validated($request, $tenant, $employee->id);

        $employee->update($data);

        return back()->with('success', "Mulazim {$employee->name} ki maloomat save ho gayi.");
    }

    /** A money column for an input box: "25000", not "25000.0000"; empty when zero. */
    private static function plain(mixed $value): string
    {
        $n = round((float) $value, 2);

        return $n == 0.0 ? '' : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /**
     * The next free code in the EMP-001 style the company already uses (so the
     * owner never has to invent one).
     *
     * @param  Collection<int, string>  $codes
     */
    private function nextCode($codes): string
    {
        $max = 0;
        $width = 3;
        foreach ($codes as $code) {
            if (preg_match('/^EMP-(\d+)$/i', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
                $width = max($width, strlen($m[1]));
            }
        }

        do {
            $candidate = 'EMP-'.str_pad((string) ++$max, $width, '0', STR_PAD_LEFT);
        } while ($codes->contains($candidate));

        return $candidate;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, TenantManager $tenant, ?int $ignoreId = null): array
    {
        $scoped = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $tenant->id());

        $data = $request->validate([
            'code' => [
                'required', 'string', 'max:40',
                Rule::unique('employees', 'code')->where('company_id', $tenant->id())->ignore($ignoreId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'employment_type' => ['required', Rule::in(['salaried', 'wage'])],
            'payment_method' => ['required', Rule::in(['bank', 'cash'])],
            'cost_center_id' => ['nullable', 'integer', $scoped('cost_centers')],
            'salary_expense_account_id' => [
                'nullable', 'integer',
                Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                    ->where('type', 'expense')
                    ->where(fn ($q) => $q->where('is_group', false)),
            ],
            'cnic' => ['nullable', 'string', 'max:20'],
            'eobi_no' => ['nullable', 'string', 'max:40'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_no' => ['nullable', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:40'],
            'basic_salary' => ['required', 'numeric', 'gte:0'],
            'house_rent' => ['nullable', 'numeric', 'gte:0'],
            'medical' => ['nullable', 'numeric', 'gte:0'],
            'conveyance' => ['nullable', 'numeric', 'gte:0'],
            'other_allowance' => ['nullable', 'numeric', 'gte:0'],
            'date_joined' => ['nullable', 'date'],
            'is_active' => ['boolean'],
        ]);

        // An empty allowance box arrives as null, but the money columns are
        // NOT NULL (default 0): an empty box simply means "none".
        foreach (['house_rent', 'medical', 'conveyance', 'other_allowance'] as $money) {
            if (array_key_exists($money, $data) && $data[$money] === null) {
                $data[$money] = 0;
            }
        }

        return $data;
    }
}
