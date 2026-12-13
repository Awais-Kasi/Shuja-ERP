<?php

namespace Tests\Feature;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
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

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_sends_raw_journal_types_and_this_months_tankhwa()
    {
        $company = Company::create(['name' => 'SH', 'code' => 'SH', 'base_currency' => 'PKR']);
        $fy = FiscalYear::create(['company_id' => $company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);
        $cash = Account::create(['company_id' => $company->id, 'code' => '1101', 'name' => 'Cash', 'type' => 'asset', 'control_type' => 'cash']);
        $salaries = Account::create(['company_id' => $company->id, 'code' => '6100', 'name' => 'Salaries', 'type' => 'expense']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Owner', 'slug' => 'owner']);
        // Money figures (tankhwa, recent entries) go only to whoever may open the reports.
        $this->seed(PermissionSeeder::class);
        $role->permissions()->attach(Permission::where('name', 'accounting.report.view')->pluck('id'));
        $user = User::factory()->create(['default_company_id' => $company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => true]);

        app(TenantManager::class)->set($company);
        $engine = app(PostingEngine::class);
        $month = Carbon::now()->format('F Y');
        $pay = fn (string $type, string $memo, float $amount) => $engine->post(new LedgerEntry(
            entryDate: Carbon::now()->toDateString(),
            lines: [LedgerLine::debit($salaries->id, $amount), LedgerLine::credit($cash->id, $amount)],
            type: $type,
            memo: $memo,
        ));
        $pay('payment', "Tankhwa — Ali — {$month}", 30000);              // older Tankhwa Dein entry
        $pay('tankhwa', "Tankhwa — Bilal — {$month}", 20000);            // Tankhwa Dein's own type
        $engine->reverse($pay('payment', "Tankhwa — Zaid — {$month}", 5000)); // undone: not counted
        $pay('expense', 'Tankhwa (cash) — chai', 700);                    // a Nai Kharcha, not Tankhwa Dein
        $pay('payroll_payment', 'Payroll payment PP-00001', 40000);      // salary paid from a payroll run
        app(TenantManager::class)->forget();

        $response = $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard')
                ->where('tankhwa.count', 3)
                ->has('recent', 6));

        $this->assertEqualsWithDelta(90000, $response->inertiaProps('tankhwa.total'), 0.01);

        $types = collect($response->inertiaProps('recent'))->pluck('type');
        // Ali (old 'payment' form), Bilal and the later-reversed Zaid all read as Tankhwa.
        $this->assertSame(3, $types->filter(fn ($t) => $t === 'tankhwa')->count(), 'Old and new Tankhwa entries both read as tankhwa.');
        $this->assertContains('reversal', $types);
        $this->assertContains('expense', $types);
        $types->each(fn ($t) => $this->assertMatchesRegularExpression('/^[a-z_]+$/', $t, 'Types are raw codes, not prettified words.'));
    }

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $company = Company::create(['name' => 'SH', 'code' => 'SH', 'base_currency' => 'PKR']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Owner', 'slug' => 'owner']);
        $user = User::factory()->create(['default_company_id' => $company->id]);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => true]);
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_a_login_without_a_company_cannot_open_the_dashboard()
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
