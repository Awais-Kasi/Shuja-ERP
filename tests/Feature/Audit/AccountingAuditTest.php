<?php

namespace Tests\Feature\Audit;

use App\Companies\CompanyProvisioner;
use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * QA audit (2026-12-13) — accounting, reports and the dashboard.
 *
 * STATUS (v1.11.0): every bug in this file is FIXED — the tests now guard against
 * regressions and must stay green. Each asserts the correct behaviour; its
 * docblock still describes what used to go wrong.
 * The "BUG #n" tags match the numbered audit report.
 * The fixed items (year-end close, Khata party rule, dashboard permissions,
 * recurring, time zone, report dates, cash flow, cost centres, early close,
 * cancelled payments, future dates) moved to tests/Feature/AccountingAuditFixesTest.php;
 * what is left belongs to the aging and sales-tax reports.
 *
 * Fixture: a company provisioned exactly like production (CompanyProvisioner,
 * fiscal year Jul–Jun, standard chart of accounts), "today" frozen at
 * 2026-12-13, and activity entered through the app's own HTTP routes.
 */
class AccountingAuditTest extends TestCase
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

    // ---------------------------------------------------------------- BUG #2

    /** BUG #2 — aging "as of" a past date uses TODAY's amount_paid, so later receipts erase old debts. */
    public function test_bug2_aged_receivables_as_of_past_date_ignores_later_receipts(): void
    {
        $this->quickPurchase('2026-11-01', 100, 50);
        $this->quickSale('2026-11-02', 10, 100);            // 1,000 on credit
        $this->as()->post('/sales/receipts', [
            'party_id' => $this->customer->id, 'account_id' => $this->acctId('1101'), 'payment_date' => '2026-12-10',
            'amount' => 1000, 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();

        // On 30 Nov the customer still owed 1,000.
        $this->as()->get('/reports/aged-receivables?as_of=2026-11-30')
            ->assertInertia(fn (Assert $p) => $p->where('report.totals.total', 1000));   // actual: 0
    }

    // ---------------------------------------------------------------- BUG #3

    /** BUG #3 — aged payables ignore credits not tied to a bill (here a return without a bill). */
    public function test_bug3_aged_payables_total_matches_udhaar_and_ledger(): void
    {
        $this->quickPurchase('2026-10-01', 100, 50, 1000);  // bill 5,000, paid 1,000
        $this->as()->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->wh->id,
            'return_date' => '2026-12-03', 'lines' => [['item_id' => $this->item->id, 'quantity' => 3]],
        ])->assertSessionHasNoErrors();                      // 150 back to the supplier, no bill picked

        $udhaar = array_sum(array_column($this->props('/udhaar')['payables'], 'balance'));
        $aging = $this->props('/reports/aged-payables')['report']['totals']['total'];

        $this->assertEqualsWithDelta(3850, $udhaar, 0.01);
        $this->assertEqualsWithDelta($udhaar, $aging, 0.01, 'Aged payables vs Udhaar (Dena)');  // actual: 4,000 vs 3,850
    }

    // ---------------------------------------------------------------- BUG #11

    /** BUG #11 — sales-tax register lists a USD invoice's tax in USD, the ledger in PKR. */
    public function test_bug11_sales_tax_register_is_in_base_currency(): void
    {
        $this->quickPurchase('2026-12-01', 100, 50);
        $this->as()->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->wh->id, 'invoice_date' => '2026-12-05',
            'currency' => 'USD', 'fx_rate' => 280, 'tax_amount' => 10,
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 100]],
        ])->assertSessionHasNoErrors();

        $s = $this->props('/reports/sales-tax?from=2026-12-01&to=2026-12-31')['report']['summary'];
        $this->assertEqualsWithDelta(2800, $s['ledger_output_tax'], 0.01);
        $this->assertEqualsWithDelta($s['ledger_output_tax'], $s['output_tax'], 0.01);   // actual: 10 vs 2,800
    }

    // ---------------------------------------------------------------- BUG #12

    /** BUG #12 — an invoice cancelled next month vanishes from its own month's tax register. */
    public function test_bug12_sales_tax_register_keeps_an_invoice_cancelled_next_month(): void
    {
        $this->quickPurchase('2026-11-01', 100, 50);
        $this->as()->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->wh->id, 'invoice_date' => '2026-11-20',
            'tax_amount' => 180, 'lines' => [['item_id' => $this->item->id, 'quantity' => 10, 'rate' => 100]],
        ])->assertSessionHasNoErrors();
        $inv = $this->tenant(fn () => SalesInvoice::latest('id')->first());
        $this->as()->post("/sales/invoices/{$inv->id}/cancel")->assertSessionHasNoErrors();   // cancelled 13 Dec

        foreach (['2026-11-01&to=2026-11-30', '2026-12-01&to=2026-12-31'] as $range) {
            $s = $this->props("/reports/sales-tax?from={$range}")['report']['summary'];
            // Nov: register 0 vs ledger 180 · Dec: register 0 vs ledger -180 → "farq hai" both months
            $this->assertEqualsWithDelta($s['ledger_output_tax'], $s['output_tax'], 0.01, $range);
        }
    }

    // ---------------------------------------------------------------- BUG #17

    /** BUG #17 (aged-receivables part) — an unreadable date in the link is a 500 page. */
    public function test_bug17_aged_receivables_with_unreadable_date_is_not_a_500(): void
    {
        $this->as()->get('/reports/aged-receivables?as_of=kal')->assertOk();    // actual: 500
    }
}
