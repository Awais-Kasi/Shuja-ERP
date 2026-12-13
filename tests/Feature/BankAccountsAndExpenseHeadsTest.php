<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Nai Kharcha heads (Factory / Machinery / Kitchen + the owner's own "Nayi
 * Qism") and "Bank aur Cash": several bank accounts, each one choosable
 * wherever money comes in or goes out.
 */
class BankAccountsAndExpenseHeadsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    /** @var array<string, int> */
    private array $acc = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'BK', 'code' => 'BK', 'base_currency' => 'PKR']);
        app(TenantManager::class)->set($this->company);

        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);

        $current = Account::create(['company_id' => $this->company->id, 'code' => '1100', 'name' => 'Current Assets', 'type' => 'asset', 'is_group' => true]);
        $opex = Account::create(['company_id' => $this->company->id, 'code' => '6000', 'name' => 'Operating Expenses', 'type' => 'expense', 'is_group' => true]);
        $this->acc['1100'] = $current->id;
        $this->acc['6000'] = $opex->id;

        foreach ([
            ['1101', 'Cash in Hand', 'asset', 'cash', $current->id],
            ['1102', 'Bank Accounts', 'asset', 'bank', $current->id],
            ['4100', 'Sales', 'income', null, null],
            ['6200', 'Rent', 'expense', null, $opex->id],
            ['6800', 'Factory Expenses', 'expense', null, $opex->id],
            ['6810', 'Machinery Repair & Maintenance', 'expense', null, $opex->id],
            ['6820', 'Kitchen & Staff Food', 'expense', null, $opex->id],
        ] as [$code, $name, $type, $control, $parent]) {
            $this->acc[$code] = Account::create([
                'company_id' => $this->company->id, 'code' => $code, 'name' => $name, 'type' => $type,
                'control_type' => $control, 'parent_id' => $parent,
            ])->id;
        }

        app(TenantManager::class)->forget();
    }

    /** @param array<int, string> $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'T'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    private function balance(int $accountId): float
    {
        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')
            ->where('l.account_id', $accountId)
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    private function expense(User $user, string $category, int $accountId, float $amount = 1500): TestResponse
    {
        return $this->actingAs($user)->post('/expense', [
            'category' => $category, 'amount' => $amount, 'account_id' => $accountId,
            'expense_date' => Carbon::now()->toDateString(),
        ]);
    }

    // ------------------------------------------------------------ heads

    public function test_factory_machinery_and_kitchen_are_kharcha_heads_posting_to_their_own_accounts(): void
    {
        $user = $this->userWith(['purchase.payment.manage']);

        $this->actingAs($user)->get('/expense')->assertInertia(fn ($page) => $page
            ->component('expense/create')
            ->where('categories', fn ($cats) => collect($cats)->pluck('label')->intersect(['Factory', 'Machinery', 'Kitchen'])->count() === 3));

        $this->expense($user, 'factory', $this->acc['1101'], 1000)->assertSessionHasNoErrors();
        $this->expense($user, 'machinery', $this->acc['1101'], 2000)->assertSessionHasNoErrors();
        $this->expense($user, 'kitchen', $this->acc['1101'], 300)->assertSessionHasNoErrors();

        $this->assertSame(1000.0, $this->balance($this->acc['6800']));
        $this->assertSame(2000.0, $this->balance($this->acc['6810']));
        $this->assertSame(300.0, $this->balance($this->acc['6820']));
        $this->assertSame(-3300.0, $this->balance($this->acc['1101']));
    }

    public function test_the_owner_can_add_a_new_kharcha_head_and_use_it(): void
    {
        $user = $this->userWith(['purchase.payment.manage']);

        $head = $this->actingAs($user)->postJson('/expense/heads', ['name' => 'Generator ka diesel'])
            ->assertOk()->json();
        $this->assertStringStartsWith('head-', $head['key']);

        $account = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '6901')->firstOrFail();
        $this->assertSame('Generator ka diesel', $account->name);
        $this->assertSame('expense', $account->type->value);
        $this->assertSame($this->acc['6000'], $account->parent_id);

        // Same name again is refused; the next one takes the next code.
        $this->actingAs($user)->postJson('/expense/heads', ['name' => 'generator ka DIESEL'])->assertStatus(422);
        $this->actingAs($user)->postJson('/expense/heads', ['name' => 'Safai'])->assertOk();
        $this->assertTrue(Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '6902')->exists());

        $this->actingAs($user)->get('/expense')->assertInertia(fn ($page) => $page
            ->where('categories', fn ($cats) => collect($cats)->contains('key', $head['key'])));

        $this->expense($user, $head['key'], $this->acc['1101'], 750)->assertSessionHasNoErrors();
        $this->assertSame(750.0, $this->balance($account->id));

        // A made-up head key is refused.
        $this->expense($user, 'head-'.$this->acc['4100'], $this->acc['1101'])->assertSessionHasErrors('category');
    }

    public function test_adding_a_kharcha_head_needs_the_expense_permission(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))
            ->postJson('/expense/heads', ['name' => 'Kuch bhi'])->assertForbidden();
    }

    public function test_the_migration_adds_the_three_heads_to_existing_companies_once(): void
    {
        Account::withoutGlobalScopes()->whereIn('code', ['6800', '6810', '6820'])->delete();
        $migration = require base_path('database/migrations/2026_12_14_100033_add_factory_machinery_kitchen_expense_accounts.php');

        $migration->up();
        $migration->up(); // idempotent

        $rows = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->whereIn('code', ['6800', '6810', '6820'])->get();
        $this->assertCount(3, $rows);
        $this->assertTrue($rows->every(fn ($a) => $a->parent_id === $this->acc['6000'] && $a->type->value === 'expense' && ! $a->is_group));
    }

    // ------------------------------------------------------------ banks

    public function test_a_second_bank_account_can_be_added_and_used_for_a_kharcha(): void
    {
        $user = $this->userWith(['accounting.account.view', 'accounting.account.manage', 'purchase.payment.manage']);

        $this->actingAs($user)->post('/bank-accounts', ['kind' => 'bank', 'name' => 'HBL', 'account_no' => '1234'])
            ->assertSessionHasNoErrors();
        $hbl = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'HBL')->firstOrFail();
        $this->assertSame('110201', $hbl->code);
        $this->assertSame('bank', $hbl->control_type);
        $this->assertSame($this->acc['1100'], $hbl->parent_id);
        $this->assertSame('1234', $hbl->description);

        $meezan = $this->actingAs($user)->postJson('/bank-accounts/quick', ['name' => 'Meezan Bank'])->assertOk()->json();
        $this->assertSame('110202', $meezan['code']);
        $this->assertSame('bank', $meezan['control_type']);

        // A cash box sits next to Cash in Hand.
        $this->actingAs($user)->post('/bank-accounts', ['kind' => 'cash', 'name' => 'Factory ka cash'])->assertSessionHasNoErrors();
        $this->assertTrue(Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '110101')->where('control_type', 'cash')->exists());

        // The new bank shows up on Nai Kharcha and the money leaves THAT account.
        $this->actingAs($user)->get('/expense')->assertInertia(fn ($page) => $page
            ->where('accounts', fn ($a) => collect($a)->pluck('name')->contains('Meezan Bank')));
        $this->expense($user, 'kiraya', $meezan['id'], 5000)->assertSessionHasNoErrors();
        $this->assertSame(-5000.0, $this->balance($meezan['id']));
        $this->assertSame(0.0, $this->balance($this->acc['1102']));

        $this->actingAs($user)->get('/bank-accounts')->assertInertia(fn ($page) => $page
            ->component('bank-accounts/index')
            ->where('totals.bank', -5000)
            ->where('accounts', fn ($rows) => collect($rows)->firstWhere('name', 'Meezan Bank')['balance'] == -5000));
    }

    public function test_bank_account_names_must_be_unique_and_need_the_manage_permission(): void
    {
        $viewer = $this->userWith(['accounting.account.view']);
        $this->actingAs($viewer)->post('/bank-accounts', ['name' => 'HBL'])->assertForbidden();
        $this->actingAs($viewer)->postJson('/bank-accounts/quick', ['name' => 'HBL'])->assertForbidden();

        $owner = $this->userWith(['accounting.account.view', 'accounting.account.manage']);
        $this->actingAs($owner)->post('/bank-accounts', ['name' => 'bank accounts'])->assertSessionHasErrors('name');
    }

    public function test_a_bank_account_with_money_cannot_be_switched_off_but_can_be_renamed(): void
    {
        $user = $this->userWith(['accounting.account.view', 'accounting.account.manage', 'purchase.payment.manage']);
        $this->expense($user, 'kiraya', $this->acc['1102'], 100)->assertSessionHasNoErrors();

        $this->actingAs($user)->put("/bank-accounts/{$this->acc['1102']}", ['name' => 'HBL', 'account_no' => '', 'is_active' => false])
            ->assertSessionHasErrors('is_active');
        $this->assertTrue((bool) Account::withoutGlobalScopes()->find($this->acc['1102'])->is_active);

        $this->actingAs($user)->put("/bank-accounts/{$this->acc['1102']}", ['name' => 'HBL Main', 'account_no' => '9988', 'is_active' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame('HBL Main', Account::withoutGlobalScopes()->find($this->acc['1102'])->name);

        // An empty extra bank can be switched off — and then it can't be chosen.
        $extra = $this->actingAs($user)->postJson('/bank-accounts/quick', ['name' => 'Old Bank'])->json();
        $this->actingAs($user)->put("/bank-accounts/{$extra['id']}", ['name' => 'Old Bank', 'is_active' => false])->assertSessionHasNoErrors();
        $this->expense($user, 'kiraya', $extra['id'])->assertSessionHasErrors('account_id');

        // Not a cash/bank account → not editable here.
        $this->actingAs($user)->put("/bank-accounts/{$this->acc['4100']}", ['name' => 'X'])->assertNotFound();
    }

    public function test_kharcha_cannot_be_paid_from_an_account_that_is_not_cash_or_bank(): void
    {
        $user = $this->userWith(['purchase.payment.manage']);

        $this->expense($user, 'kiraya', $this->acc['4100'])->assertSessionHasErrors('account_id');
        $this->assertSame(0, Journal::withoutGlobalScopes()->count());
    }
}
