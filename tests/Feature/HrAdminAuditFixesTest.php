<?php

namespace Tests\Feature;

use App\Console\Commands\BackupDatabaseCommand;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WageWorker;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Fixes for the HR / administration / security audit: every test here once
 * failed against the defect it names and now guards the fix.
 */
class HrAdminAuditFixesTest extends TestCase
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

    private function employee(array $attrs = []): Employee
    {
        app(TenantManager::class)->set($this->a);
        $e = Employee::create($attrs + ['company_id' => $this->a->id, 'code' => 'EMP-001', 'name' => 'Ali', 'employment_type' => 'salaried', 'payment_method' => 'cash', 'basic_salary' => 30000]);
        app(TenantManager::class)->forget();

        return $e;
    }

    private function thisMonthsPayroll(User $owner): PayrollRun
    {
        $this->actingAs($owner)->post('/hr/payroll', [
            'period_year' => (int) Carbon::now()->year, 'period_month' => (int) Carbon::now()->month, 'accrual_date' => Carbon::now()->toDateString(),
        ])->assertSessionHasNoErrors();

        return PayrollRun::withoutGlobalScopes()->latest('id')->firstOrFail();
    }

    // ================================================================ ADMIN / SECURITY

    public function test_user_manager_cannot_reset_a_super_admins_password(): void
    {
        $super = $this->member($this->a, $this->ownerA, ['is_super_admin' => true]);
        $manager = $this->member($this->a, $this->role($this->a, 'Manager', ['user.manage']));

        $this->actingAs($manager)->post("/admin/users/{$super->id}/reset-password", ['password' => 'Hijacked!234'])
            ->assertSessionHasErrors('user');

        $this->assertFalse(Hash::check('Hijacked!234', $super->fresh()->password));
    }

    public function test_user_manager_of_one_company_cannot_take_over_the_owner_of_another(): void
    {
        $ownerOfB = $this->member($this->b, $this->ownerB);
        $viewerA = $this->role($this->a, 'Viewer', ['dashboard.view']);
        $ownerOfB->companies()->attach($this->a->id, ['role_id' => $viewerA->id, 'is_default' => false]);
        $managerA = $this->member($this->a, $this->role($this->a, 'Manager', ['user.manage']));

        $this->actingAs($managerA)->post("/admin/users/{$ownerOfB->id}/reset-password", ['password' => 'Hijacked!234'])
            ->assertSessionHasErrors('user');
        $this->actingAs($managerA)->put("/admin/users/{$ownerOfB->id}", ['name' => $ownerOfB->name, 'email' => 'taken@audit.test', 'role_id' => $viewerA->id])
            ->assertSessionHasErrors('user');

        $this->assertFalse(Hash::check('Hijacked!234', $ownerOfB->fresh()->password));
        $this->assertNotSame('taken@audit.test', $ownerOfB->fresh()->email);
    }

    public function test_user_manager_cannot_promote_themselves_to_owner(): void
    {
        $manager = $this->member($this->a, $this->role($this->a, 'Manager', ['user.manage']));

        $this->actingAs($manager)->put("/admin/users/{$manager->id}", [
            'name' => $manager->name, 'email' => $manager->email, 'role_id' => $this->ownerA->id,
        ])->assertSessionHasErrors('role_id');

        $roleId = $manager->companies()->where('companies.id', $this->a->id)->first()->pivot->role_id;
        $this->assertNotSame($this->ownerA->id, (int) $roleId);
    }

    public function test_user_manager_cannot_create_a_login_with_more_rights_than_their_own(): void
    {
        $manager = $this->member($this->a, $this->role($this->a, 'Manager', ['user.manage']));

        $this->actingAs($manager)->post('/admin/users', [
            'name' => 'Staff', 'email' => 'staff@audit.test', 'password' => 'Password!234', 'role_id' => $this->ownerA->id,
        ])->assertSessionHasErrors('role_id');

        $this->assertNull(User::where('email', 'staff@audit.test')->first());
    }

    public function test_role_manager_cannot_grant_rights_they_do_not_hold(): void
    {
        $manager = $this->member($this->a, $this->role($this->a, 'Role Manager', ['role.manage']));

        $this->actingAs($manager)->post('/admin/roles', ['name' => 'Sab kuch', 'permissions' => ['role.manage', 'company.manage']])
            ->assertSessionHasErrors('role');

        $this->assertSame(0, Role::withoutGlobalScopes()->where('name', 'Sab kuch')->count());
    }

    public function test_only_owner_cannot_demote_themselves_and_lock_the_company_out(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        $viewer = $this->role($this->a, 'Viewer', ['dashboard.view']);

        $this->actingAs($owner)->put("/admin/users/{$owner->id}", [
            'name' => $owner->name, 'email' => $owner->email, 'role_id' => $viewer->id,
        ])->assertSessionHasErrors('role_id');

        app(TenantManager::class)->set($this->a);
        $this->assertTrue($owner->fresh()->hasPermission('user.manage'));
    }

    public function test_manager_cannot_remove_the_only_owner_from_the_company(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        $manager = $this->member($this->a, $this->role($this->a, 'Manager', ['user.manage']));

        $this->actingAs($manager)->delete("/admin/users/{$owner->id}")->assertSessionHasErrors('user');

        $this->assertTrue($owner->fresh()->belongsToCompany($this->a->id));
    }

    public function test_system_owner_role_cannot_be_stripped_of_its_permissions(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        $before = $this->ownerA->permissions()->count();

        $this->actingAs($owner)->put("/admin/roles/{$this->ownerA->id}", ['name' => 'Owner', 'permissions' => []])
            ->assertSessionHasErrors('role');

        $this->assertSame($before, $this->ownerA->permissions()->count());
    }

    public function test_company_manager_in_a_cannot_edit_company_b_where_they_are_only_a_viewer(): void
    {
        $user = $this->member($this->a, $this->ownerA);
        $user->companies()->attach($this->b->id, ['role_id' => $this->role($this->b, 'Viewer', ['dashboard.view'])->id, 'is_default' => false]);

        $this->actingAs($user)->put("/admin/companies/{$this->b->id}", ['name' => 'Renamed by a viewer', 'is_active' => false])
            ->assertForbidden();

        $this->assertSame('BBB', $this->b->fresh()->name);
        $this->assertTrue((bool) $this->b->fresh()->is_active);
    }

    public function test_you_cannot_switch_off_your_only_active_company(): void
    {
        $owner = $this->member($this->a, $this->ownerA);

        $this->actingAs($owner)->put("/admin/companies/{$this->a->id}", ['name' => 'AAA', 'is_active' => false])
            ->assertSessionHasErrors('is_active');

        $this->assertTrue((bool) $this->a->fresh()->is_active);
    }

    public function test_switched_off_company_is_not_usable(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        $this->a->update(['is_active' => false]);

        $this->actingAs($owner)->post('/expense', [
            'category' => 'deegar', 'amount' => 100, 'account_id' => $this->acc['1101'], 'expense_date' => Carbon::now()->toDateString(),
        ]);

        $this->assertSame(0, Journal::withoutGlobalScopes()->where('company_id', $this->a->id)->count());
    }

    public function test_admin_created_login_is_marked_verified_and_audited(): void
    {
        $owner = $this->member($this->a, $this->ownerA);

        $this->actingAs($owner)->post('/admin/users', [
            'name' => 'Staff', 'email' => 'staff@audit.test', 'password' => 'Password!234', 'role_id' => $this->ownerA->id,
        ])->assertSessionHasNoErrors();

        $staff = User::where('email', 'staff@audit.test')->firstOrFail();
        $this->assertNotNull($staff->email_verified_at);
        $this->assertTrue(AuditLog::where('auditable_type', $staff->getMorphClass())->where('auditable_id', $staff->id)->where('event', 'created')->exists());
    }

    public function test_is_super_admin_cannot_be_mass_assigned(): void
    {
        $user = new User(['name' => 'X', 'email' => 'x@audit.test', 'password' => 'secret', 'is_super_admin' => true]);

        $this->assertFalse((bool) $user->is_super_admin);
    }

    public function test_only_owner_cannot_delete_their_own_account(): void
    {
        $owner = $this->member($this->a, $this->ownerA);

        $this->actingAs($owner)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('password');

        $this->assertNotNull(User::find($owner->id));
    }

    public function test_login_password_and_role_changes_are_audited(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        $staff = $this->member($this->a, $this->role($this->a, 'Viewer', ['dashboard.view']));
        $before = AuditLog::count();

        $this->actingAs($owner)->post("/admin/users/{$staff->id}/reset-password", ['password' => 'Another!234'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->put("/admin/users/{$staff->id}", ['name' => $staff->name, 'email' => 'moved@audit.test', 'role_id' => $this->ownerA->id])->assertSessionHasNoErrors();

        $this->assertGreaterThanOrEqual($before + 2, AuditLog::count());
    }

    public function test_a_password_change_signs_out_the_other_sessions(): void
    {
        $owner = $this->member($this->a, $this->ownerA);

        // A session that was opened with the OLD password still carries its hash.
        $this->actingAs($owner)->withSession(['password_hash_web' => 'hash-of-the-old-password'])
            ->get('/hr/attendance')->assertRedirect();

        $this->assertGuest();
    }

    public function test_audit_log_pages_keep_their_filter(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        foreach (range(1, 31) as $i) {
            AuditLog::create(['company_id' => $this->a->id, 'event' => 'updated', 'auditable_type' => 'App\\Models\\Account', 'auditable_id' => $i]);
        }

        $this->actingAs($owner)->get('/admin/audit?event=updated')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('logs.next_page_url', fn ($url) => str_contains((string) $url, 'event=updated')));
    }

    public function test_flash_messages_carry_a_fresh_id_so_the_same_text_shows_again(): void
    {
        $owner = $this->member($this->a, $this->ownerA);

        $this->actingAs($owner)->withSession(['success' => 'Hazri save ho gayi.'])->get('/hr/attendance')
            ->assertInertia(fn (Assert $page) => $page->where('flash.success', 'Hazri save ho gayi.')->whereType('flash.id', 'string'));
    }

    public function test_backup_prune_removes_only_old_dumps_beyond_the_minimum(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'erp-backup-'.uniqid();
        mkdir($dir);
        $now = time();
        foreach (range(0, 9) as $age) { // one dump a day, 0..9 days old
            $file = $dir.DIRECTORY_SEPARATOR."erp_{$age}.sql";
            file_put_contents($file, 'x');
            touch($file, $now - $age * 86400 - 60);
        }
        file_put_contents($dir.DIRECTORY_SEPARATOR.'other_db_1.sql', 'x');
        touch($dir.DIRECTORY_SEPARATOR.'other_db_1.sql', $now - 99 * 86400);

        // Keep 5 days, but never fewer than 7 files: only the 3 oldest go.
        $removed = BackupDatabaseCommand::prune($dir, 'erp', 5, 7, $now);

        $this->assertSame(3, $removed);
        $this->assertCount(7, glob($dir.DIRECTORY_SEPARATOR.'erp_*.sql'));
        $this->assertFileExists($dir.DIRECTORY_SEPARATOR.'other_db_1.sql', 'Dumps of another database are left alone.');

        array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*'));
        rmdir($dir);
    }

    // ================================================================ HR / PAYROLL

    public function test_reversed_payroll_month_can_be_run_again(): void
    {
        $this->employee();
        $owner = $this->member($this->a, $this->ownerA);

        $run = $this->thisMonthsPayroll($owner);
        $this->actingAs($owner)->post("/hr/payroll/{$run->id}/post")->assertSessionHasNoErrors();
        $this->actingAs($owner)->post("/hr/payroll/{$run->id}/reverse")->assertSessionHasNoErrors();
        $this->assertSame('reversed', $run->fresh()->status);

        $again = $this->thisMonthsPayroll($owner);
        $this->assertNotSame($run->id, $again->id);

        // But a live (draft / posted) run still blocks a second one.
        $this->actingAs($owner)->post('/hr/payroll', [
            'period_year' => (int) Carbon::now()->year, 'period_month' => (int) Carbon::now()->month, 'accrual_date' => Carbon::now()->toDateString(),
        ])->assertSessionHasErrors();
    }

    public function test_a_draft_payroll_run_can_be_deleted_and_built_again(): void
    {
        $this->employee();
        $owner = $this->member($this->a, $this->ownerA);
        $run = $this->thisMonthsPayroll($owner);

        $this->actingAs($owner)->delete("/hr/payroll/{$run->id}")->assertRedirect('/hr/payroll');

        $this->assertNull(PayrollRun::withoutGlobalScopes()->find($run->id));
        $this->thisMonthsPayroll($owner);
    }

    public function test_a_posted_payroll_run_cannot_be_deleted(): void
    {
        $this->employee();
        $owner = $this->member($this->a, $this->ownerA);
        $run = $this->thisMonthsPayroll($owner);
        $this->actingAs($owner)->post("/hr/payroll/{$run->id}/post")->assertSessionHasNoErrors();

        $this->actingAs($owner)->delete("/hr/payroll/{$run->id}")->assertSessionHasErrors('posting');

        $this->assertNotNull(PayrollRun::withoutGlobalScopes()->find($run->id));
    }

    public function test_draft_payslips_show_as_draft(): void
    {
        $this->employee();
        $owner = $this->member($this->a, $this->ownerA);
        $run = $this->thisMonthsPayroll($owner);

        $this->actingAs($owner)->get("/hr/payroll/{$run->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('run.payslips.0.status', 'draft'));
    }

    public function test_payroll_skips_someone_who_joined_after_that_month(): void
    {
        $this->employee(['code' => 'EMP-001', 'name' => 'Old Hand']);
        $newcomer = $this->employee(['code' => 'EMP-002', 'name' => 'New Joiner', 'date_joined' => Carbon::now()->startOfMonth()->toDateString()]);
        $owner = $this->member($this->a, $this->ownerA);
        $last = Carbon::now()->startOfMonth()->subMonth();
        if ($last->year !== Carbon::now()->year) {
            $this->markTestSkipped('Needs the previous month inside the test fiscal year.');
        }

        $this->actingAs($owner)->post('/hr/payroll', [
            'period_year' => $last->year, 'period_month' => $last->month, 'accrual_date' => $last->copy()->endOfMonth()->toDateString(),
        ])->assertSessionHasNoErrors();

        $run = PayrollRun::withoutGlobalScopes()->with('payslips')->firstOrFail();
        $this->assertFalse($run->payslips->contains('employee_id', $newcomer->id));
        $this->assertCount(1, $run->payslips);
    }

    public function test_mid_month_joiner_is_not_paid_for_the_days_before_joining(): void
    {
        $joined = Carbon::now()->startOfMonth()->addDays(10); // the 11th
        $this->employee(['date_joined' => $joined->toDateString()]);
        $owner = $this->member($this->a, $this->ownerA);

        $run = $this->thisMonthsPayroll($owner);
        $slip = $run->payslips()->firstOrFail();

        $this->assertEqualsWithDelta(10, (float) $slip->lop_days, 0.001);
        $this->assertEqualsWithDelta(30000 * 10 / $joined->daysInMonth, (float) $slip->loss_of_pay, 0.01);
    }

    public function test_payroll_accrual_date_outside_its_month_is_refused(): void
    {
        $this->employee();
        $owner = $this->member($this->a, $this->ownerA);
        $now = Carbon::now();
        $last = $now->copy()->startOfMonth()->subMonth();
        if ($last->year !== $now->year) {
            $this->markTestSkipped('Needs the previous month inside the test fiscal year.');
        }

        $this->actingAs($owner)->post('/hr/payroll', [
            'period_year' => $last->year, 'period_month' => $last->month,
            'accrual_date' => $now->copy()->endOfMonth()->toDateString(),
        ])->assertSessionHasErrors('accrual_date');
    }

    public function test_tankhwa_warns_when_the_month_was_paid_through_payroll(): void
    {
        $ali = $this->employee();
        $owner = $this->member($this->a, $this->ownerA);
        $run = $this->thisMonthsPayroll($owner);
        $this->actingAs($owner)->post("/hr/payroll/{$run->id}/post")->assertSessionHasNoErrors();

        $payload = ['employee_id' => $ali->id, 'amount' => 30000, 'account_id' => $this->acc['1101'], 'pay_date' => Carbon::now()->toDateString(), 'month' => Carbon::now()->format('Y-m')];

        $this->actingAs($owner)->post('/hr/tankhwa', $payload)->assertSessionHasErrors('duplicate');
        $this->assertStringContainsString($run->fresh()->number, session('errors')->first('duplicate'));

        // "Haan, phir bhi dein" still pays.
        $this->actingAs($owner)->post('/hr/tankhwa', $payload + ['confirm_duplicate' => true])->assertSessionHasNoErrors();
    }

    public function test_tankhwa_warns_when_a_kharcha_paid_that_salary(): void
    {
        $ali = $this->employee();
        $owner = $this->member($this->a, $this->ownerA);

        $this->actingAs($owner)->post('/expense', [
            'category' => 'tankhwa', 'amount' => 30000, 'account_id' => $this->acc['1101'],
            'expense_date' => Carbon::now()->toDateString(), 'paid_to' => 'Ali',
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post('/hr/tankhwa', [
            'employee_id' => $ali->id, 'amount' => 30000, 'account_id' => $this->acc['1101'], 'pay_date' => Carbon::now()->toDateString(), 'month' => Carbon::now()->format('Y-m'),
        ])->assertSessionHasErrors('duplicate');
    }

    public function test_hazri_page_says_whether_the_day_is_saved(): void
    {
        $ali = $this->employee();
        $owner = $this->member($this->a, $this->ownerA);
        $today = Carbon::now()->toDateString();

        $this->actingAs($owner)->get("/hr/attendance?date={$today}")
            ->assertInertia(fn (Assert $page) => $page->where('savedCount', 0));

        $this->actingAs($owner)->post('/hr/attendance', ['date' => $today, 'rows' => [['employee_id' => $ali->id, 'status' => 'present']]])
            ->assertSessionHasNoErrors();

        $this->actingAs($owner)->get("/hr/attendance?date={$today}")
            ->assertInertia(fn (Assert $page) => $page->where('savedCount', 1));
    }

    public function test_paying_a_dihari_worker_more_than_owed_is_called_peshgi(): void
    {
        $owner = $this->member($this->a, $this->ownerA);
        app(TenantManager::class)->set($this->a);
        $worker = WageWorker::create(['company_id' => $this->a->id, 'code' => 'W-01', 'name' => 'Karim', 'rate_per_kg' => 5]);
        app(TenantManager::class)->forget();

        $this->actingAs($owner)->post("/hr/wages/{$worker->id}/pay", [
            'payment_date' => Carbon::now()->toDateString(), 'amount' => 500, 'account_id' => $this->acc['1101'],
        ])->assertSessionHasNoErrors();

        $this->assertStringContainsString('peshgi', (string) session('success'));
    }
}
