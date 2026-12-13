<?php

namespace Tests\Feature\Audit;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * QA audit — HR, expenses, administration and platform security.
 *
 * STATUS (v1.11.0): every bug in this file is FIXED — the tests now guard against
 * regressions and must stay green. Each asserts the correct behaviour; its
 * docblock still describes what used to go wrong. More HR/admin fixes are
 * covered in Tests\Feature\HrAdminAuditFixesTest.
 */
class HrAdminAuditTest extends TestCase
{
    use RefreshDatabase;

    private Company $a;

    private Company $b;

    /** @var array<string, int> code => id (company A) */
    private array $acc = [];

    private Role $ownerA;

    private Role $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        (new PermissionSeeder)->run();

        $this->a = $this->makeCompany('AAA');
        $this->b = $this->makeCompany('BBB');

        app(TenantManager::class)->set($this->a);
        foreach ([
            ['1101', 'Cash', 'asset', 'cash'], ['1110', 'AR', 'asset', 'ar'],
            ['6100', 'Salaries', 'expense', null], ['6900', 'Misc', 'expense', null], ['6110', 'Emp EOBI', 'expense', null], ['6120', 'Emp PF', 'expense', null],
            ['2130', 'Accrued', 'liability', null], ['2140', 'Wages Payable', 'liability', 'wages_payable'],
            ['2141', 'Tax Payable', 'liability', null], ['2142', 'EOBI Payable', 'liability', null], ['2143', 'PF Payable', 'liability', null],
        ] as [$code, $name, $type, $control]) {
            $this->acc[$code] = Account::create(['company_id' => $this->a->id, 'code' => $code, 'name' => $name, 'type' => $type, 'control_type' => $control])->id;
        }
        app(TenantManager::class)->forget();

        $this->ownerA = $this->role($this->a, 'Owner', array_keys(array_merge(...array_values(PermissionSeeder::CATALOGUE))), true);
        $this->ownerB = $this->role($this->b, 'Owner', array_keys(array_merge(...array_values(PermissionSeeder::CATALOGUE))), true);
    }

    private function makeCompany(string $code): Company
    {
        $company = Company::create(['name' => $code, 'code' => $code, 'base_currency' => 'PKR', 'is_active' => true]);
        $fy = FiscalYear::create(['company_id' => $company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        foreach (range(1, 12) as $m) {
            $start = Carbon::now()->startOfYear()->addMonths($m - 1);
            AccountingPeriod::create(['company_id' => $company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P'.$m, 'starts_on' => $start->toDateString(), 'ends_on' => $start->copy()->endOfMonth()->toDateString(), 'status' => 'open']);
        }

        return $company;
    }

    /** @param array<int, string> $abilities */
    private function role(Company $company, string $name, array $abilities, bool $system = false): Role
    {
        app(TenantManager::class)->set($company);
        $role = Role::create(['company_id' => $company->id, 'name' => $name, 'slug' => str($name)->slug().'-'.uniqid(), 'is_system' => $system]);
        $role->permissions()->sync(Permission::whereIn('name', $abilities)->pluck('id')->all());
        app(TenantManager::class)->forget();

        return $role;
    }

    private function member(Company $company, Role $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['default_company_id' => $company->id]);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    /**
     * BUG (high): /dashboard has no permission check, so ANY login of the company
     * (e.g. a Hazri clerk with only hr.attendance.manage) sees cash, bank,
     * receivables, payables, stock value and the latest vouchers.
     */
    public function test_bug_dashboard_shows_money_figures_to_a_login_without_finance_rights(): void
    {
        $clerk = $this->member($this->a, $this->role($this->a, 'Hazri Clerk', ['hr.attendance.manage']));

        $this->actingAs($clerk)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('kpis', null) // expected: no cash / bank / khata figures for this role
        );
    }

    /**
     * BUG (medium): the server's "today" is UTC (config/app.php 'timezone' =>
     * 'UTC'), but the business is in Pakistan (UTC+5; the company row even says
     * Asia/Karachi). Between 00:00 and 05:00 PKT the Hazri screen opens on
     * YESTERDAY, so attendance is saved against the wrong date (same for the
     * default dates of Tankhwa, Kharcha, Dihari and the payroll month).
     */
    public function test_bug_hazri_opens_on_yesterday_after_midnight_in_pakistan(): void
    {
        // 01:30 on 14 Dec in Karachi == 20:30 on 13 Dec UTC.
        $this->travelTo(Carbon::parse('2026-12-14 01:30:00', 'Asia/Karachi'));
        $clerk = $this->member($this->a, $this->role($this->a, 'Clerk', ['hr.attendance.manage']));

        $this->actingAs($clerk)->get('/hr/attendance')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('date', '2026-12-14'));
    }
}
