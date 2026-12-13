<?php

namespace Tests\Feature;

use App\Companies\CompanyProvisioner;
use App\Ledger\FiscalCalendar;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The books must never stop on a new fiscal year: posting past the last
 * year-end opens the next year (12 open months) by itself — but only forward
 * and only about a year ahead, so typos can't invent years.
 */
class FiscalYearRolloverTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Account $cash;

    private Account $capital;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7]);
        app(TenantManager::class)->set($this->company);
        $this->cash = Account::create(['company_id' => $this->company->id, 'code' => '1101', 'name' => 'Cash', 'type' => 'asset']);
        $this->capital = Account::create(['company_id' => $this->company->id, 'code' => '3100', 'name' => 'Capital', 'type' => 'equity']);

        // The live shape: one year, July 2026 – June 2027.
        app(FiscalCalendar::class)->createYear($this->company, CarbonImmutable::create(2026, 7, 1));
    }

    protected function tearDown(): void
    {
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    private function postOn(string $date): void
    {
        app(PostingEngine::class)->post(new LedgerEntry(
            entryDate: $date,
            lines: [LedgerLine::debit($this->cash->id, 100), LedgerLine::credit($this->capital->id, 100)],
        ));
    }

    public function test_posting_after_the_year_end_opens_the_next_year(): void
    {
        $this->travelTo(CarbonImmutable::create(2027, 7, 5));

        $this->postOn('2027-07-05');

        $next = FiscalYear::whereDate('starts_on', '2027-07-01')->firstOrFail();
        $this->assertSame('FY 2027-2028', $next->name);
        $this->assertSame('2028-06-30', $next->ends_on->toDateString());
        $this->assertSame(12, $next->periods()->count());
        $this->assertSame(0, $next->periods()->where('status', '!=', 'open')->count());
        $this->assertSame('2028-02-29', AccountingPeriod::where('name', 'Feb 2028')->firstOrFail()->ends_on->toDateString());
    }

    public function test_a_long_gap_opens_every_missing_year_in_order(): void
    {
        $this->travelTo(CarbonImmutable::create(2028, 8, 1));

        $this->postOn('2028-08-01');

        $this->assertSame(
            ['FY 2026-2027', 'FY 2027-2028', 'FY 2028-2029'],
            FiscalYear::orderBy('starts_on')->pluck('name')->all(),
        );
    }

    public function test_a_far_future_date_is_refused_in_urdu_and_opens_nothing(): void
    {
        $this->travelTo(CarbonImmutable::create(2027, 7, 5));

        try {
            $this->postOn('2072-07-05');
            $this->fail('A typo far in the future must not open years.');
        } catch (PostingException $e) {
            // The engine's "too far ahead" guard answers first (any date more than
            // PostingEngine::MAX_DAYS_AHEAD days after today), still in Urdu.
            $this->assertStringContainsString('Tareekh aage ki hai — 05-07-2072', $e->getMessage());
        }

        $this->assertSame(1, FiscalYear::count());
    }

    public function test_dates_before_the_first_year_are_never_invented(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 12, 9));

        $this->expectException(PostingException::class);

        $this->postOn('2026-03-01');
    }

    public function test_the_daily_command_opens_the_next_year_a_month_early(): void
    {
        $this->travelTo(CarbonImmutable::create(2027, 6, 10));
        app(TenantManager::class)->forget();

        $this->artisan('fiscal:open-next-year')->assertSuccessful();

        app(TenantManager::class)->set($this->company);
        $this->assertTrue(FiscalYear::where('name', 'FY 2027-2028')->exists());
        $this->assertSame(2, FiscalYear::count());
    }

    public function test_a_new_company_gets_the_year_that_contains_today(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 12, 9));
        app(TenantManager::class)->forget();

        $creator = User::factory()->create();
        $company = app(CompanyProvisioner::class)->provision(
            ['name' => 'Naya Kaarobar', 'code' => 'NK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7],
            $creator,
        );

        app(TenantManager::class)->set($company);
        $year = FiscalYear::sole();
        $this->assertSame('2026-07-01', $year->starts_on->toDateString());
        $this->assertSame('2027-06-30', $year->ends_on->toDateString());
        $this->assertNotNull(AccountingPeriod::whereDate('starts_on', '<=', '2026-12-09')->whereDate('ends_on', '>=', '2026-12-09')->first());
    }
}
