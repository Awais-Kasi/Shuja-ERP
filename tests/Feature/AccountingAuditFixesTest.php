<?php

namespace Tests\Feature;

use App\Companies\CompanyProvisioner;
use App\Ledger\LedgerReports;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\RecurringJournal;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Fixes for the accounting / reports / dashboard audit (2026-12-13). Each test
 * started life as a failing "BUG #n" demonstration in
 * tests/Feature/Audit/AccountingAuditTest.php; the tag names the audit item.
 *
 * Fixture: a company provisioned exactly like production (CompanyProvisioner,
 * fiscal year Jul–Jun, standard chart of accounts), "today" frozen at
 * 2026-12-13, and activity entered through the app's own HTTP routes.
 */
class AccountingAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Warehouse $wh;

    private Item $item;

    private Customer $customer;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 13, 11, 0, 0));

        $this->seed(CurrencySeeder::class);
        $this->seed(PermissionSeeder::class);

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->company = app(CompanyProvisioner::class)->provision(
            ['name' => 'Audit Co', 'code' => 'AUD', 'base_currency' => 'PKR', 'fiscal_start_month' => 7, 'timezone' => 'Asia/Karachi'],
            $this->owner,
        );
        $this->owner->refresh();

        $this->tenant(function () {
            $this->wh = Warehouse::create(['code' => 'MAIN', 'name' => 'Main Godown', 'type' => 'warehouse']);
            $this->item = Item::create([
                'code' => 'BAG', 'name' => 'Shopper Bag', 'type' => 'finished_good',
                'inventory_account_id' => $this->acct('1123'), 'income_account_id' => $this->acct('4100'),
                'cogs_account_id' => $this->acct('5100'), 'tracks_inventory' => true,
                'is_purchasable' => true, 'is_sellable' => true, 'is_active' => true,
            ]);
            $this->customer = Customer::create(['code' => 'C-1', 'name' => 'Akram Traders']);
            $this->supplier = Supplier::create(['code' => 'S-1', 'name' => 'Dana Wala']);
        });
    }

    // ------------------------------------------------------------------ helpers

    private function tenant(callable $fn): mixed
    {
        $t = app(TenantManager::class);
        $t->set($this->company);
        try {
            return $fn();
        } finally {
            $t->forget();
        }
    }

    private function acct(string $code): int
    {
        return (int) Account::where('code', $code)->value('id');
    }

    private function acctId(string $code): int
    {
        return $this->tenant(fn () => $this->acct($code));
    }

    private function as(): static
    {
        return $this->actingAs($this->owner);
    }

    /** @return array<string, mixed> */
    private function props(string $url, ?User $user = null): array
    {
        $props = [];
        $this->actingAs($user ?? $this->owner)->get($url)->assertOk()
            ->assertInertia(function (Assert $p) use (&$props) {
                $props = $p->toArray()['props'];
            });

        return $props;
    }

    private function quickPurchase(string $date, float $qty, float $rate, float $paid = 0): void
    {
        $this->as()->post('/purchase/quick', array_filter([
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->wh->id, 'purchase_date' => $date,
            'lines' => [['item_id' => $this->item->id, 'quantity' => $qty, 'rate' => $rate]],
            'amount_paid' => $paid ?: null, 'account_id' => $paid ? $this->acctId('1101') : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();
    }

    private function quickSale(string $date, float $qty, float $rate, float $received = 0): SalesInvoice
    {
        $this->as()->post('/sales/quick', array_filter([
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->wh->id, 'invoice_date' => $date,
            'lines' => [['item_id' => $this->item->id, 'quantity' => $qty, 'rate' => $rate]],
            'amount_received' => $received ?: null, 'account_id' => $received ? $this->acctId('1101') : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();

        return $this->tenant(fn () => SalesInvoice::latest('id')->first());
    }

    private function expense(string $date, string $category, float $amount): void
    {
        $this->as()->post('/expense', [
            'category' => $category, 'amount' => $amount, 'account_id' => $this->acctId('1101'), 'expense_date' => $date,
        ])->assertSessionHasNoErrors();
    }

    private function capital(string $date, float $amount): void
    {
        $this->as()->post('/accounting/journals', [
            'entry_date' => $date, 'memo' => 'Capital',
            'lines' => [
                ['account_id' => $this->acctId('1101'), 'debit' => $amount],
                ['account_id' => $this->acctId('3100'), 'credit' => $amount],
            ],
        ])->assertSessionHasNoErrors();
    }

    /** Close FY 2026-2027 — only possible once it has ended, so step past 30 June 2027 first. */
    private function closeFirstYear(): FiscalYear
    {
        $this->travelTo(Carbon::create(2027, 7, 5, 10));
        $fy = $this->tenant(fn () => FiscalYear::orderBy('starts_on')->first());
        $this->as()->post("/accounting/fiscal-years/{$fy->id}/close")->assertSessionHasNoErrors();

        return $fy;
    }

    private function ledger(callable $fn): mixed
    {
        return $this->tenant(fn () => $fn(app(LedgerReports::class)));
    }

    // ------------------------------------------------- R1 — year-end close

    public function test_closed_year_profit_and_loss_still_shows_the_years_profit(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->quickSale('2026-12-05', 10, 100, 400);      // revenue 1,000, cost 500
        $this->expense('2026-12-05', 'kiraya', 300);       // rent 300 → profit 200

        $this->closeFirstYear();

        $this->as()->get('/accounting/income-statement?from=2026-07-01&to=2027-06-30')
            ->assertInertia(fn (Assert $p) => $p
                ->where('report.revenue.total', 1000)
                ->where('report.net_profit', 200));

        // The balance sheet still shows the profit — now inside retained earnings.
        $bs = $this->ledger(fn (LedgerReports $r) => $r->balanceSheet('2027-07-05'));
        $this->assertTrue($bs['balanced']);
    }

    public function test_closed_year_periods_page_still_shows_profit(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->quickSale('2026-12-05', 10, 100, 400);      // profit 500
        $this->closeFirstYear();

        $year = collect($this->props('/accounting/periods')['years'])->firstWhere('name', 'FY 2026-2027');
        $this->assertSame('closed', $year['status']);
        $this->assertEqualsWithDelta(500, $year['net_profit'], 0.01);
    }

    public function test_closing_entry_does_not_wipe_day_book_and_dashboard_trend(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->travelTo(Carbon::create(2027, 6, 30, 10));
        $this->quickSale('2027-06-30', 10, 100, 1000);
        $this->expense('2027-06-30', 'kiraya', 300);

        $this->closeFirstYear();                             // closing journal dated 2027-06-30

        $day = $this->props('/day-book?date=2027-06-30')['summary'];
        $this->assertEqualsWithDelta(1000, $day['sales'], 0.01, 'Day book sales on 30 Jun');
        $this->assertEqualsWithDelta(500, $day['cogs'], 0.01, 'Day book cost of goods on 30 Jun');
        $this->assertEqualsWithDelta(300, $day['expenses'], 0.01, 'Day book kharcha on 30 Jun');

        $june = collect($this->props('/dashboard')['trend'])->firstWhere('month', 'Jun');
        $this->assertEqualsWithDelta(1000, $june['revenue'], 0.01, 'Dashboard trend, June');
    }

    public function test_closing_entry_does_not_wipe_budget_actuals(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->travelTo(Carbon::create(2027, 6, 30, 10));
        $this->quickSale('2027-06-30', 10, 100, 1000);
        $fy = $this->tenant(fn () => FiscalYear::orderBy('starts_on')->first());
        $this->as()->post('/budgeting/budgets', ['fiscal_year_id' => $fy->id, 'name' => 'Saal 26-27'])->assertSessionHasNoErrors();
        $budget = $this->tenant(fn () => Budget::first());
        $this->as()->post("/budgeting/budgets/{$budget->id}/lines", ['account_id' => $this->acctId('4100'), 'annual_amount' => 12000])
            ->assertSessionHasNoErrors();

        $this->closeFirstYear();

        $row = $this->props("/budgeting/budgets/{$budget->id}?month=12")['variance']['rows'][0];
        $this->assertEqualsWithDelta(1000, $row['actual_ytd'], 0.01);
    }

    public function test_cash_flow_after_year_close_keeps_profit_in_operating(): void
    {
        $this->capital('2026-12-01', 10000);
        $this->quickPurchase('2026-12-01', 100, 50, 5000);
        $this->quickSale('2026-12-05', 10, 100, 1000);      // profit 500, stock left 4,500
        $this->closeFirstYear();

        $cf = $this->ledger(fn (LedgerReports $r) => $r->cashFlow('2026-07-01', '2027-06-30'));
        $this->assertEqualsWithDelta(10000, $cf['financing']['total'], 0.01);
        $this->assertEqualsWithDelta(-4000, $cf['operating']['total'], 0.01);
    }

    // --------------------------------------- R14 — closing a year too early

    public function test_cannot_close_a_year_that_has_not_ended(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->quickSale('2026-12-05', 10, 100, 400);
        $fy = $this->tenant(fn () => FiscalYear::first());   // FY 2026-07-01 → 2027-06-30

        $this->as()->post("/accounting/fiscal-years/{$fy->id}/close")->assertSessionHasErrors('close');
        $this->assertStringContainsString('abhi khatam nahi hua', session('errors')->first('close'));
        $this->assertSame('open', $fy->fresh()->status);
    }

    // ----------------------- R2 — Khata control lines must name their party

    public function test_manual_voucher_to_receivable_control_needs_a_customer(): void
    {
        $this->as()->post('/accounting/journals', [
            'entry_date' => '2026-12-10', 'memo' => 'Akram ka purana baqaya',
            'lines' => [
                ['account_id' => $this->acctId('1110'), 'debit' => 5000],   // Accounts Receivable, no party
                ['account_id' => $this->acctId('3100'), 'credit' => 5000],
            ],
        ])->assertSessionHasErrors('lines.0.party_id');

        $this->assertSame(0, $this->tenant(fn () => Journal::where('type', 'manual')->count()));
    }

    public function test_manual_voucher_with_a_customer_keeps_dashboard_and_udhaar_in_step(): void
    {
        $this->as()->post('/accounting/journals', [
            'entry_date' => '2026-12-10', 'memo' => 'Akram ka purana baqaya',
            'lines' => [
                ['account_id' => $this->acctId('1110'), 'debit' => 5000, 'party_id' => $this->customer->id],
                ['account_id' => $this->acctId('3100'), 'credit' => 5000],
            ],
        ])->assertSessionHasNoErrors();

        $lena = $this->props('/dashboard')['kpis']['receivables'];
        $udhaar = array_sum(array_column($this->props('/udhaar')['receivables'], 'balance'));
        $this->assertEqualsWithDelta(5000, $lena, 0.01);
        $this->assertEqualsWithDelta($lena, $udhaar, 0.01, 'Dashboard Lena vs Udhaar total');
    }

    public function test_manual_voucher_refuses_a_supplier_from_another_company(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $company2 = app(CompanyProvisioner::class)->provision(['name' => 'Other', 'code' => 'OTH', 'base_currency' => 'PKR'], $other);
        $foreign = app(TenantManager::class)->withCompany($company2, fn () => Supplier::create(['code' => 'X', 'name' => 'Not ours']));

        $this->as()->post('/accounting/journals', [
            'entry_date' => '2026-12-10',
            'lines' => [
                ['account_id' => $this->acctId('6200'), 'debit' => 100],
                ['account_id' => $this->acctId('2110'), 'credit' => 100, 'party_id' => $foreign->id],
            ],
        ])->assertSessionHasErrors('lines.1.party_id');
    }

    public function test_voucher_screen_offers_parties_for_khata_lines(): void
    {
        $props = $this->props('/accounting/journals/create');

        $this->assertSame('ar', collect($props['accounts'])->firstWhere('code', '1110')['control_type']);
        $this->assertContains('Akram Traders', array_column($props['customers'], 'name'));
        $this->assertContains('Dana Wala', array_column($props['suppliers'], 'name'));
    }

    public function test_recurring_template_cannot_use_a_khata_control_account(): void
    {
        $this->as()->post('/accounting/recurring', [
            'name' => 'Ghalat', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => '2026-12-01',
            'lines' => [
                ['account_id' => $this->acctId('1110'), 'debit' => 1000],
                ['account_id' => $this->acctId('4100'), 'credit' => 1000],
            ],
        ])->assertSessionHasErrors('posting');

        $this->assertSame(0, $this->tenant(fn () => RecurringJournal::count()));
    }

    // ------------------------------- R3 — dashboard money behind permission

    public function test_dashboard_hides_money_figures_from_users_without_report_permission(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->quickSale('2026-12-13', 10, 100);

        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Store', 'slug' => 'store']);
        $role->permissions()->attach(Permission::where('name', 'inventory.item.view')->pluck('id'));
        $storeKeeper = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $storeKeeper->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        $props = $this->props('/dashboard', $storeKeeper);
        $this->assertNull($props['kpis']);
        $this->assertNull($props['today']);
        $this->assertSame([], $props['trend']);
        $this->assertSame([], $props['recent']);
        $this->assertStringNotContainsString('Akram Traders', json_encode($props), 'top debtors list leaked');

        // The owner still sees them.
        $this->assertEqualsWithDelta(1000, $this->props('/dashboard')['kpis']['receivables'], 0.01);
    }

    // --------------------------------- R6 — recurring journals run by themselves

    public function test_recurring_journals_are_scheduled_to_run_by_themselves(): void
    {
        Artisan::call('schedule:list');
        $this->assertStringContainsString('recurring:run', Artisan::output());
    }

    public function test_recurring_run_command_posts_due_templates_for_every_company(): void
    {
        $this->as()->post('/accounting/recurring', [
            'name' => 'Kiraya', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => '2026-11-01',
            'lines' => [
                ['account_id' => $this->acctId('6200'), 'debit' => 1000],
                ['account_id' => $this->acctId('1101'), 'credit' => 1000],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, Artisan::call('recurring:run'));

        $dates = $this->tenant(fn () => Journal::where('type', 'recurring')->orderBy('entry_date')->get()
            ->map(fn (Journal $j) => $j->entry_date->toDateString())->all());
        $this->assertSame(['2026-11-01', '2026-12-01'], $dates);

        Artisan::call('recurring:run');                      // nothing new is due: no double posting
        $this->assertSame(2, $this->tenant(fn () => Journal::where('type', 'recurring')->count()));
    }

    // ------------------------------------ R10 — month-end recurring dates

    public function test_monthly_recurring_keeps_its_day_of_month(): void
    {
        $this->as()->post('/accounting/recurring', [
            'name' => 'Kiraya', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => '2026-08-31',
            'lines' => [
                ['account_id' => $this->acctId('6200'), 'debit' => 1000],
                ['account_id' => $this->acctId('1101'), 'credit' => 1000],
            ],
        ])->assertSessionHasNoErrors();
        $this->as()->post('/accounting/recurring/run')->assertSessionHasNoErrors();

        $dates = $this->tenant(fn () => Journal::where('type', 'recurring')->orderBy('entry_date')->get()
            ->map(fn (Journal $j) => $j->entry_date->toDateString())->all());
        $this->assertSame(['2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30'], $dates);
        $this->assertSame('2026-12-31', $this->tenant(fn () => RecurringJournal::first()->next_run_date->toDateString()));
    }

    // ------------------------------------------ R7 — "today" in Karachi

    public function test_day_book_today_follows_company_timezone(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 13, 21, 30, 0, 'UTC'));   // 14 Dec 02:30 Asia/Karachi
        $this->as()->get('/day-book')->assertInertia(fn (Assert $p) => $p->where('date', '2026-12-14'));
    }

    // ----------------------------------- R8 — reports start at the fiscal year

    public function test_profit_and_loss_defaults_to_the_fiscal_year(): void
    {
        $this->as()->get('/accounting/income-statement')
            ->assertInertia(fn (Assert $p) => $p->where('filters.from', '2026-07-01'));
        $this->as()->get('/accounting/cash-flow')
            ->assertInertia(fn (Assert $p) => $p->where('filters.from', '2026-07-01'));
    }

    // ------------------------------ R9 — depreciation is not an investment

    public function test_cash_flow_keeps_depreciation_out_of_investing(): void
    {
        $this->as()->post('/assets', [
            'code' => 'M-1', 'name' => 'Extruder', 'asset_account_id' => $this->acctId('1510'),
            'accum_account_id' => $this->acctId('1520'), 'depreciation_account_id' => $this->acctId('6600'),
            'funding_account_id' => $this->acctId('1102'), 'cost' => 120000, 'salvage_value' => 0,
            'useful_life_months' => 12, 'acquisition_date' => '2026-10-01',
        ])->assertSessionHasNoErrors();
        $this->as()->post('/assets/depreciation', ['period_year' => 2026, 'period_month' => 10])->assertSessionHasNoErrors();
        $this->as()->post('/assets/depreciation', ['period_year' => 2026, 'period_month' => 11])->assertSessionHasNoErrors();

        $cf = $this->ledger(fn (LedgerReports $r) => $r->cashFlow('2026-07-01', '2026-12-13'));
        $this->assertEqualsWithDelta(-120000, $cf['investing']['total'], 0.01);
        $this->assertEqualsWithDelta(0, $cf['operating']['total'], 0.01);
    }

    // ---------------------------------------------- R13 — cost centres

    public function test_manual_voucher_rejects_another_companys_cost_center(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $company2 = app(CompanyProvisioner::class)->provision(['name' => 'Other', 'code' => 'OTH', 'base_currency' => 'PKR'], $other);
        $foreignCc = CostCenter::acrossCompanies()->where('company_id', $company2->id)->value('id');

        $this->as()->post('/accounting/journals', [
            'entry_date' => '2026-12-10',
            'lines' => [
                ['account_id' => $this->acctId('6200'), 'debit' => 100, 'cost_center_id' => $foreignCc],
                ['account_id' => $this->acctId('1101'), 'credit' => 100],
            ],
        ])->assertSessionHasErrors('lines.0.cost_center_id');

        $this->assertSame(0, $this->tenant(fn () => Journal::where('type', 'manual')->count()));
    }

    public function test_manual_voucher_with_unknown_cost_center_or_account_is_not_a_500(): void
    {
        $this->as()->post('/accounting/journals', [
            'entry_date' => '2026-12-10',
            'lines' => [
                ['account_id' => $this->acctId('6200'), 'debit' => 100, 'cost_center_id' => 999999],
                ['account_id' => 999999, 'credit' => 100],
            ],
        ])->assertSessionHasErrors(['lines.0.cost_center_id', 'lines.1.account_id']);
    }

    // -------------------------------- R15 — undone payment is not money in

    public function test_cancelled_payment_is_not_money_received_today(): void
    {
        $this->quickPurchase('2026-12-13', 100, 50);
        $this->as()->post('/purchase/payments', [
            'party_id' => $this->supplier->id, 'account_id' => $this->acctId('1101'), 'payment_date' => '2026-12-13',
            'amount' => 5000, 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();
        $pay = $this->tenant(fn () => Payment::latest('id')->first());
        $this->as()->post("/purchase/payments/{$pay->id}/reverse")->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0, $this->props('/dashboard')['today']['cash_in'], 0.01);
        $day = $this->props('/day-book')['summary'];
        $this->assertEqualsWithDelta(0, $day['cash_in'], 0.01);
        $this->assertEqualsWithDelta(0, $day['cash_out'], 0.01);
    }

    // ---------------------- R16 — dashboard uses today; dates far ahead refused

    public function test_dashboard_leaves_out_future_dated_entries_and_shows_the_current_year(): void
    {
        $this->capital('2026-12-01', 10000);
        $this->expense('2027-01-05', 'kiraya', 3000);        // next month, within the allowed window

        $dash = $this->props('/dashboard');
        $tbCash = collect($this->ledger(fn (LedgerReports $r) => $r->trialBalance())['rows'])->firstWhere('code', '1101')['debit'];
        $this->assertEqualsWithDelta(10000, $tbCash, 0.01);
        $this->assertEqualsWithDelta($tbCash, $dash['kpis']['cash'], 0.01, 'Dashboard cash vs trial balance today');

        // A month before year-end the next year is opened early; the dashboard stays on this one.
        $this->travelTo(Carbon::create(2027, 6, 10, 10));
        Artisan::call('fiscal:open-next-year');
        $this->assertSame(2, $this->tenant(fn () => FiscalYear::count()));
        $this->assertSame('FY 2026-2027', $this->props('/dashboard')['fiscalYear']['name']);
    }

    public function test_a_date_more_than_a_month_ahead_is_refused_in_urdu(): void
    {
        $voucher = fn (string $date) => $this->as()->post('/accounting/journals', [
            'entry_date' => $date,
            'lines' => [
                ['account_id' => $this->acctId('6200'), 'debit' => 100],
                ['account_id' => $this->acctId('1101'), 'credit' => 100],
            ],
        ]);

        $voucher('2027-12-01')->assertSessionHasErrors('posting');   // owner typed 2027 for 2026
        $this->assertStringContainsString('Tareekh aage ki hai — 01-12-2027', session('errors')->first('posting'));

        $voucher('2027-01-14')->assertSessionHasErrors('posting');   // 32 days ahead
        $voucher('2027-01-13')->assertSessionHasNoErrors();          // 31 days ahead: month-end runs fit
        $this->assertSame(1, $this->tenant(fn () => Journal::where('type', 'manual')->count()));
    }

    // ---------------------------------- R17 — unreadable dates in links

    public function test_report_with_unreadable_date_is_not_a_500(): void
    {
        $this->as()->get('/accounting/trial-balance?as_of=abc')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('report.as_of', '2026-12-13'));
        $this->as()->get('/accounting/income-statement?from=abc')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('filters.from', '2026-07-01'));
        $this->as()->get('/accounting/balance-sheet?as_of=kal')->assertOk();
        $this->as()->get('/accounting/cash-flow?from=abc&to=xyz')->assertOk();
        $this->as()->get('/accounting/general-ledger?from=abc')->assertOk();
        $this->as()->get('/accounting/fx-revaluation?date=abc')->assertOk();
    }

    // ----------------------- UX — Bikri, Maal ki laagat and Kharcha apart

    public function test_day_book_and_dashboard_show_cost_of_goods_apart_from_kharcha(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->quickSale('2026-12-13', 10, 100, 1000);        // sale 1,000, cost 500
        $this->expense('2026-12-13', 'kiraya', 300);
        // Other income (not a sale): 200 interest received.
        $this->as()->post('/accounting/journals', [
            'entry_date' => '2026-12-13',
            'lines' => [
                ['account_id' => $this->acctId('1101'), 'debit' => 200],
                ['account_id' => $this->acctId('4300'), 'credit' => 200],
            ],
        ])->assertSessionHasNoErrors();

        $day = $this->props('/day-book')['summary'];
        $this->assertEqualsWithDelta(1000, $day['sales'], 0.01);
        $this->assertEqualsWithDelta(500, $day['cogs'], 0.01);
        $this->assertEqualsWithDelta(300, $day['expenses'], 0.01);
        $this->assertEqualsWithDelta(200, $day['other_income'], 0.01);
        $this->assertEqualsWithDelta(400, $day['net'], 0.01);   // 1,000 + 200 − 500 − 300

        $today = $this->props('/dashboard')['today'];
        $this->assertEqualsWithDelta(1000, $today['sales'], 0.01);
        $this->assertEqualsWithDelta(500, $today['cogs'], 0.01);
        $this->assertEqualsWithDelta(300, $today['expenses'], 0.01);
        $this->assertEqualsWithDelta(1200, $today['cash_in'], 0.01);
    }
}
