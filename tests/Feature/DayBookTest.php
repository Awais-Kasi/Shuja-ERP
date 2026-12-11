<?php

namespace Tests\Feature;

use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** "Aaj ka Hisaab" (day book): raw journal types + each row opening its bill / raseed. */
class DayBookTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Item $item;

    private Warehouse $warehouse;

    private Customer $customer;

    private Account $cash;

    private Account $salaries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'SH', 'code' => 'SH', 'base_currency' => 'PKR']);
        app(TenantManager::class)->set($this->company);

        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);

        $inv = Account::create(['company_id' => $this->company->id, 'code' => '1123', 'name' => 'Inv', 'type' => 'asset']);
        Account::create(['company_id' => $this->company->id, 'code' => '1110', 'name' => 'AR', 'type' => 'asset', 'control_type' => 'ar']);
        $rev = Account::create(['company_id' => $this->company->id, 'code' => '4100', 'name' => 'Sales', 'type' => 'income']);
        $cogs = Account::create(['company_id' => $this->company->id, 'code' => '5100', 'name' => 'COGS', 'type' => 'expense']);
        $this->salaries = Account::create(['company_id' => $this->company->id, 'code' => '6100', 'name' => 'Salaries', 'type' => 'expense']);
        $this->cash = Account::create(['company_id' => $this->company->id, 'code' => '1101', 'name' => 'Cash in Hand', 'type' => 'asset', 'control_type' => 'cash']);
        $uom = Uom::create(['company_id' => $this->company->id, 'code' => 'PCS', 'name' => 'Pcs']);
        $this->warehouse = Warehouse::create(['company_id' => $this->company->id, 'code' => 'FG', 'name' => 'FG']);
        $this->item = Item::create(['company_id' => $this->company->id, 'code' => 'BAG', 'name' => 'Shopper Bag', 'uom_id' => $uom->id, 'inventory_account_id' => $inv->id, 'income_account_id' => $rev->id, 'cogs_account_id' => $cogs->id]);
        $this->customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C', 'name' => 'Customer']);

        app(InventoryService::class)->receive($this->item, $this->warehouse, 50, 100);
        app(TenantManager::class)->forget();
    }

    /** @param array<int, string> $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'Test'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    /** Cash-memo sale through the real Nai Bikri screen; optionally paid in cash. */
    private function quickSale(User $user, ?float $received = null): SalesInvoice
    {
        $this->actingAs($user)->post('/sales/quick', array_filter([
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 2, 'rate' => 500]],
            'amount_received' => $received,
            'account_id' => $received ? $this->cash->id : null,
        ], fn ($v) => $v !== null))->assertRedirect()->assertSessionHasNoErrors();

        return SalesInvoice::latest('id')->firstOrFail();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function dayBookVouchers(User $user): Collection
    {
        $response = $this->actingAs($user)->get('/day-book')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('day-book/index')
                ->where('isToday', true)
                ->has('vouchers'));

        return collect($response->inertiaProps('vouchers'));
    }

    public function test_day_book_lists_a_posted_sale_with_its_raw_type_and_bill_link(): void
    {
        $user = $this->userWith(['sales.invoice.post', 'accounting.report.view']);
        $invoice = $this->quickSale($user);

        $sale = $this->dayBookVouchers($user)->firstWhere('type', 'sales_invoice');

        $this->assertNotNull($sale, 'The posted sale is listed with its raw type.');
        $this->assertSame("/sales/invoices/{$invoice->id}", $sale['url']);
        $this->assertEqualsWithDelta(1000, $sale['amount'], 0.01); // the bill total — the COGS pair is not counted
    }

    public function test_a_cash_receipt_opens_its_raseed(): void
    {
        $user = $this->userWith(['sales.invoice.post', 'sales.receipt.manage', 'accounting.report.view']);
        $this->quickSale($user, 1000);
        $payment = Payment::where('direction', 'receive')->firstOrFail();

        $receipt = $this->dayBookVouchers($user)->firstWhere('type', 'receipt');

        $this->assertNotNull($receipt);
        $this->assertSame("/sales/receipts/{$payment->id}", $receipt['url']);
    }

    public function test_no_link_to_a_document_the_user_may_not_open(): void
    {
        $this->quickSale($this->userWith(['sales.invoice.post']));
        $viewer = $this->userWith(['accounting.report.view']); // day book only

        $sale = $this->dayBookVouchers($viewer)->firstWhere('type', 'sales_invoice');

        $this->assertNotNull($sale);
        $this->assertNull($sale['url']);
    }

    public function test_tankhwa_entries_show_as_tankhwa_without_a_document_link(): void
    {
        // Older Tankhwa Dein entries were posted as a source-less 'payment'.
        app(TenantManager::class)->set($this->company);
        app(PostingEngine::class)->post(new LedgerEntry(
            entryDate: Carbon::now()->toDateString(),
            lines: [
                LedgerLine::debit($this->salaries->id, 25000, 'Tankhwa'),
                LedgerLine::credit($this->cash->id, 25000, 'Paid from Cash'),
            ],
            type: 'payment',
            memo: 'Tankhwa — Ali — '.Carbon::now()->format('F Y'),
        ));
        app(TenantManager::class)->forget();

        $row = $this->dayBookVouchers($this->userWith(['accounting.report.view']))->firstWhere('type', 'tankhwa');

        $this->assertNotNull($row, 'A legacy Tankhwa payment is reported as type tankhwa.');
        $this->assertNull($row['url']);
        $this->assertEqualsWithDelta(25000, $row['amount'], 0.01);
    }

    public function test_an_opening_voucher_shows_its_full_total_not_only_the_cash_part(): void
    {
        app(TenantManager::class)->set($this->company);
        $capital = Account::create(['company_id' => $this->company->id, 'code' => '3100', 'name' => 'Capital', 'type' => 'equity']);
        $stock = Account::where('code', '1123')->firstOrFail();
        app(PostingEngine::class)->post(new LedgerEntry(
            entryDate: Carbon::now()->toDateString(),
            lines: [
                LedgerLine::debit($this->cash->id, 50000),
                LedgerLine::debit($stock->id, 500000),
                LedgerLine::credit($capital->id, 550000),
            ],
            type: 'opening',
        ));
        app(TenantManager::class)->forget();

        $row = $this->dayBookVouchers($this->userWith(['accounting.report.view']))->firstWhere('type', 'opening');
        $this->assertEqualsWithDelta(550000, $row['amount'], 0.01);
    }

    public function test_day_book_requires_report_permission(): void
    {
        $this->actingAs($this->userWith(['sales.invoice.post']))->get('/day-book')->assertForbidden();
    }

    public function test_another_day_lists_only_that_days_entries_and_a_bad_date_shows_today(): void
    {
        $user = $this->userWith(['sales.invoice.post', 'accounting.report.view']);
        $this->quickSale($user);
        $yesterday = Carbon::yesterday()->toDateString();

        $this->actingAs($user)->get("/day-book?date={$yesterday}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('date', $yesterday)
                ->where('isToday', false)
                ->where('nextDate', Carbon::today()->toDateString())
                ->has('vouchers', 0));

        $this->actingAs($user)->get('/day-book?date=not-a-date')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('date', Carbon::today()->toDateString())
                ->where('isToday', true)
                ->has('vouchers', 1));
    }
}
