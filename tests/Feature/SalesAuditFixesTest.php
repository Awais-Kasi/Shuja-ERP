<?php

namespace Tests\Feature;

use App\Companies\CompanyProvisioner;
use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesReturn;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sales bugs found by the QA audit and fixed: Bikri Order scoping, service
 * maal on bills / returns / cancel, return item + rate + tax limits, order-line
 * checks on a bill from an order, Cash Walk-in for new companies, udhaar days
 * setting the due date, the sales-tax and sales registers keeping a cancelled
 * bill in its own month, and Udhaar hiding supplier payables from sales logins.
 */
class SalesAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    private User $owner;

    private User $otherOwner;

    private Warehouse $warehouse;

    private Item $item;

    private Item $item2;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->seed(PermissionSeeder::class);

        // Two real companies, provisioned exactly like Admin > Naya Kaarobar does.
        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->company = app(CompanyProvisioner::class)->provision(
            ['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7], $this->owner);
        $this->otherOwner = User::factory()->create(['email_verified_at' => now()]);
        $this->other = app(CompanyProvisioner::class)->provision(
            ['name' => 'Other', 'code' => 'OT', 'base_currency' => 'PKR', 'fiscal_start_month' => 7], $this->otherOwner);
        $this->owner->refresh();
        $this->otherOwner->refresh();

        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $this->warehouse = Warehouse::create(['code' => 'MAIN', 'name' => 'Main Godown']);
        $this->item = $this->makeItem('BAG', 'Shopping Bag', 300);
        $this->item2 = $this->makeItem('ROLL', 'Poly Roll', 500);
        $this->customer = Customer::create(['code' => 'C1', 'name' => 'Akram', 'phone' => '0300-1234567']);
        app(InventoryService::class)->receive($this->item, $this->warehouse, 100, 100);
        app(InventoryService::class)->receive($this->item2, $this->warehouse, 100, 200);
        $tenant->forget();
    }

    private function makeItem(string $code, string $name, float $price, string $type = 'finished_good'): Item
    {
        $id = fn (string $c) => Account::where('code', $c)->value('id');

        // Same flags + accounts the Maal screen (ItemController + items.tsx) gives.
        return Item::create([
            'code' => $code, 'name' => $name, 'type' => $type,
            'tracks_inventory' => $type !== 'service', 'is_purchasable' => true, 'is_sellable' => true,
            'inventory_account_id' => $type === 'service' ? null : $id('1123'),
            'income_account_id' => $id('4100'), 'cogs_account_id' => $id('5100'),
            'sale_price' => $price,
        ]);
    }

    private function acc(string $code, ?Company $company = null): int
    {
        return (int) Account::acrossCompanies()->where('company_id', ($company ?? $this->company)->id)->where('code', $code)->value('id');
    }

    /** Net (debit − credit, base) of an account in company A, optionally for one party. */
    private function gl(string $code, ?object $party = null): float
    {
        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')
            ->where('l.account_id', $this->acc($code))
            ->when($party, fn ($q) => $q->where('l.party_type', $party->getMorphClass())->where('l.party_id', $party->id))
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    private function today(): string
    {
        return Carbon::now()->toDateString();
    }

    private function quickSale(array $lines, ?float $received = null, ?Customer $customer = null, ?string $date = null): SalesInvoice
    {
        $this->actingAs($this->owner)->post('/sales/quick', array_filter([
            'customer_id' => ($customer ?? $this->customer)->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $date ?? $this->today(),
            'lines' => $lines,
            'amount_received' => $received,
            'account_id' => $received !== null ? $this->acc('1101') : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();

        return SalesInvoice::acrossCompanies()->orderByDesc('id')->firstOrFail();
    }

    private function props($response): array
    {
        return $response->viewData('page')['props'];
    }

    /** A confirmed Bikri Order for the test gahak: 10 Shopping Bags at 300. */
    private function order(): SalesOrder
    {
        $this->actingAs($this->owner)->post('/sales/orders', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'order_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 10, 'rate' => 300]],
        ])->assertSessionHasNoErrors();

        return SalesOrder::acrossCompanies()->with('lines')->orderByDesc('id')->firstOrFail();
    }

    /** Last month's first day, or null when it falls before the open fiscal year (July start). */
    private function lastMonthInYear(): ?Carbon
    {
        $lastMonth = Carbon::now()->subMonthNoOverflow()->startOfMonth();
        $yearStart = Carbon::create(Carbon::now()->month >= 7 ? Carbon::now()->year : Carbon::now()->year - 1, 7, 1);

        return $lastMonth->lt($yearStart) ? null : $lastMonth;
    }

    // =====================================================================
    // FIXED (was a bug): Bikri Order accepts another company's (or a non-existent) gahak /
    // maal id — no company-scoped exists rule. One such order then crashes
    // (500) the Bikri Orders list, the order page AND "Naya Bikri Bill".
    // =====================================================================
    public function test_sales_order_refuses_another_companys_customer_and_item(): void
    {
        $tenant = app(TenantManager::class);
        $tenant->set($this->other);
        $foreignCustomer = Customer::create(['code' => 'X1', 'name' => 'Rival Gahak']);
        $foreignItem = Item::create(['code' => 'XI', 'name' => 'Rival Maal', 'type' => 'stock', 'tracks_inventory' => true, 'is_sellable' => true]);
        $tenant->forget();

        $res = $this->actingAs($this->owner)->post('/sales/orders', [
            'customer_id' => $foreignCustomer->id,
            'order_date' => $this->today(),
            'lines' => [['item_id' => $foreignItem->id, 'quantity' => 1, 'rate' => 100]],
        ]);
        $res->assertSessionHasErrors(['customer_id', 'lines.0.item_id']);

        $this->assertSame(200, $this->actingAs($this->owner)->get('/sales/invoices/create')->getStatusCode(),
            'Naya Bikri Bill must still open (today: 500 "Attempt to read property name on null").');
        $this->assertSame(200, $this->actingAs($this->owner)->get('/sales/orders')->getStatusCode());
        $this->assertSame(0, SalesOrder::acrossCompanies()->where('company_id', $this->company->id)->count(),
            'An order pointing at another company\'s gahak/maal must not be saved.');
    }

    public function test_sales_order_with_unknown_ids_gets_a_message_not_a_crash(): void
    {
        $res = $this->actingAs($this->owner)->post('/sales/orders', [
            'customer_id' => 999999,
            'order_date' => $this->today(),
            'lines' => [['item_id' => 999999, 'quantity' => 1, 'rate' => 100]],
        ]);

        $this->assertNotSame(500, $res->getStatusCode(), 'A stray id must be a plain validation message, not a crash.');
        $res->assertSessionHasErrors(['customer_id']);
    }

    // =====================================================================
    // FIXED (was a bug): a "service" item (Maal screen type = Service: no stock, no stock
    // khata, is_sellable = true) is listed on Nai Bikri but can never be sold.
    // =====================================================================
    public function test_service_item_can_be_billed(): void
    {
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $service = $this->makeItem('TRN', 'Transport Kiraya', 500, 'service');
        $tenant->forget();

        // It is offered on the Nai Bikri screen...
        $items = collect($this->props($this->actingAs($this->owner)->get('/sales/quick'))['items']);
        $this->assertTrue($items->contains('id', $service->id));

        // ...but selling it fails ("stock khata set nahi — admin se rabta karein").
        $this->actingAs($this->owner)->from('/sales/quick')->post('/sales/quick', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $this->today(),
            'lines' => [['item_id' => $service->id, 'quantity' => 1, 'rate' => 500]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, SalesInvoice::acrossCompanies()->where('status', 'posted')->count(), 'A service line should post revenue only.');
        $this->assertSame(500.0, $this->gl('1110', $this->customer));
    }

    // =====================================================================
    // FIXED (was a bug): Gahak se Wapsi trusts the posted item and rate on a bill line.
    // =====================================================================
    public function test_return_line_must_keep_its_bill_lines_item(): void
    {
        $invoice = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]]);
        $line = $invoice->lines()->first();

        // On the Wapsi screen the owner loads the bill, then (by mistake) changes
        // the Maal drop-down on that line to "Poly Roll".
        $this->actingAs($this->owner)->post('/sales/returns', [
            'customer_id' => $this->customer->id, 'sales_invoice_id' => $invoice->id,
            'warehouse_id' => $this->warehouse->id, 'return_date' => $this->today(),
            'lines' => [['item_id' => $this->item2->id, 'sales_invoice_line_id' => $line->id, 'quantity' => 5, 'rate' => 300]],
        ])->assertSessionHasErrors();

        $this->assertSame(0, SalesReturn::acrossCompanies()->count(),
            'A Poly Roll cannot come back against a Shopping Bag bill line (it is restocked at the bag\'s cost and the bag line is marked returned).');
    }

    public function test_return_cannot_credit_more_than_the_bill_charged(): void
    {
        $invoice = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]], 1500);
        $line = $invoice->lines()->first();

        // Bill: 5 × 300 = 1,500 (paid). Return 1 piece, but the Rate box says 3,000
        // and Tax 500 is typed although the bill had no tax.
        $this->actingAs($this->owner)->post('/sales/returns', [
            'customer_id' => $this->customer->id, 'sales_invoice_id' => $invoice->id,
            'warehouse_id' => $this->warehouse->id, 'return_date' => $this->today(),
            'tax_amount' => 500,
            'lines' => [['item_id' => $this->item->id, 'sales_invoice_line_id' => $line->id, 'quantity' => 1, 'rate' => 3000]],
        ]);

        // One piece sold at 300 can at most give the gahak 300 back.
        $this->assertGreaterThanOrEqual(-300.0, $this->gl('1110', $this->customer),
            'Khata credited '.(-$this->gl('1110', $this->customer)).' for one piece billed at 300.');
    }

    // =====================================================================
    // FIXED (was a bug): new companies have no "Cash Walk-in" gahak — Nai Bikri's promised
    // pre-selected phutkar customer only exists for companies that existed
    // when the 2026_12_04 migration ran.
    // =====================================================================
    public function test_new_company_gets_a_cash_walkin_customer(): void
    {
        $page = $this->props($this->actingAs($this->owner)->get('/sales/quick'));

        $this->assertNotNull($page['defaultCustomerId'],
            'Nai Bikri says "Cash Walk-in pehle se chuna hua hai", but a company made via Naya Kaarobar has none.');
    }

    // =====================================================================
    // FIXED (was a bug): bill from a Bikri Order — changing the Maal on a pre-filled line (or
    // billing more than ordered) still ticks the ORDER line as delivered.
    // =====================================================================
    public function test_invoice_from_order_refuses_a_different_item_on_an_order_line(): void
    {
        $this->actingAs($this->owner)->post('/sales/orders', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'order_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 10, 'rate' => 300]],
        ])->assertSessionHasNoErrors();
        $order = SalesOrder::acrossCompanies()->with('lines')->firstOrFail();
        $orderLine = $order->lines->first();

        // Bill page pre-filled from the order; the owner switches the item to Poly Roll.
        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'sales_order_id' => $order->id, 'invoice_date' => $this->today(),
            'lines' => [['item_id' => $this->item2->id, 'sales_order_line_id' => $orderLine->id, 'quantity' => 10, 'rate' => 500]],
        ]);

        $this->assertSame(0.0, (float) $orderLine->fresh()->delivered_qty, 'No Shopping Bags were delivered, yet the order line says 10 delivered.');
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    // =====================================================================
    // FIXED (was a bug): sales-tax register drops a cancelled bill from its ORIGINAL month,
    // while the ledger keeps it there and books the reversal in the cancel month.
    // =====================================================================
    public function test_sales_tax_register_keeps_a_cancelled_bill_in_its_own_month(): void
    {
        $lastMonth = Carbon::now()->subMonthNoOverflow()->startOfMonth();
        if ($lastMonth->lt(Carbon::create($lastMonth->month >= 7 ? $lastMonth->year : $lastMonth->year - 1, 7, 1))) {
            $this->markTestSkipped('Needs last month inside the open fiscal year.');
        }

        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $lastMonth->toDateString(), 'tax_amount' => 270,
            'lines' => [['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]],
        ])->assertSessionHasNoErrors();
        $invoice = SalesInvoice::acrossCompanies()->firstOrFail();

        $q = '?from='.$lastMonth->toDateString().'&to='.$lastMonth->endOfMonth()->toDateString();
        $before = $this->props($this->actingAs($this->owner)->get('/reports/sales-tax'.$q))['report']['summary'];
        $this->assertSame(270.0, (float) $before['output_tax']);

        $this->actingAs($this->owner)->post("/sales/invoices/{$invoice->id}/cancel");
        $this->assertSame('cancelled', $invoice->fresh()->status);

        $after = $this->props($this->actingAs($this->owner)->get('/reports/sales-tax'.$q))['report']['summary'];
        $this->assertSame((float) $after['ledger_output_tax'], (float) $after['output_tax'],
            'Register and ledger must agree for a closed/filed month after a later cancel.');
    }

    // =====================================================================
    // FIXED (was a bug): "Udhaar ke din" (payment_terms_days) is saved on the gahak but never
    // used — Nai Bikri bills get no due date, so aging calls them overdue at once.
    // =====================================================================
    public function test_customer_credit_days_set_the_due_date(): void
    {
        $this->actingAs($this->owner)->put("/sales/customers/{$this->customer->id}", [
            'name' => 'Akram', 'phone' => '0300-1234567', 'payment_terms_days' => 30, 'is_active' => true,
        ])->assertSessionHasNoErrors();

        $tenDaysAgo = Carbon::now()->subDays(10)->toDateString();
        $invoice = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]], null, null, $tenDaysAgo);

        $this->assertNotNull($invoice->fresh()->due_date, 'A 30-day gahak\'s bill should be due 30 days after the bill date.');
        $aging = $this->props($this->actingAs($this->owner)->get('/reports/aged-receivables'))['report'];
        $this->assertSame(1500.0, (float) $aging['totals']['current'], 'Within the 30 udhaar days the bill is not overdue.');
    }

    // =====================================================================
    // FIXED (was a bug): Udhaar is gated by sales.order.manage but also lists every
    // supplier payable ("Dena hai") — a sales-only login sees purchase data.
    // =====================================================================
    public function test_sales_only_login_does_not_see_supplier_payables(): void
    {
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $supplier = Supplier::create(['code' => 'S1', 'name' => 'Poly Traders']);
        $role = Role::where('slug', 'owner')->firstOrFail()->replicate();
        $role->slug = 'salesman';
        $role->name = 'Salesman';
        $role->save();
        $role->permissions()->sync(Permission::whereIn('name', ['sales.order.manage', 'sales.invoice.post'])->pluck('id'));
        $tenant->forget();
        $salesman = User::factory()->create(['email_verified_at' => now(), 'default_company_id' => $this->company->id]);
        $salesman->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        // The owner books a purchase on credit (Rs 50,000 owed to the supplier).
        $this->actingAs($this->owner)->post('/purchase/quick', [
            'supplier_id' => $supplier->id, 'warehouse_id' => $this->warehouse->id,
            'purchase_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 500, 'rate' => 100]],
        ])->assertSessionHasNoErrors();

        $page = $this->props($this->actingAs($salesman)->get('/udhaar'));
        $this->assertSame([], $page['payables'], 'A salesman (no purchase permission) must not see what the business owes suppliers.');
        $this->assertFalse($page['showPayables']);

        // The owner still sees both sides.
        $ownerPage = $this->props($this->actingAs($this->owner)->get('/udhaar'));
        $this->assertNotEmpty($ownerPage['payables']);
        $this->assertTrue($ownerPage['showPayables']);
    }

    // =====================================================================
    // FIXED (was a bug): a "Bina bill ke" return of an item that is sold out comes back into
    // stock at the SALE rate, not at cost — stock value and profit inflated.
    // =====================================================================
    public function test_return_without_bill_of_sold_out_item_restocks_at_last_cost(): void
    {
        // Poly Roll: 100 in stock at cost 200. All 100 sold at 500.
        $this->quickSale([['item_id' => $this->item2->id, 'quantity' => 100, 'rate' => 500]], 50000);

        // A walk-in brings back 10 rolls without the bill.
        $this->actingAs($this->owner)->post('/sales/returns', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'return_date' => $this->today(),
            'lines' => [['item_id' => $this->item2->id, 'quantity' => 10, 'rate' => 500]],
        ])->assertSessionHasNoErrors();

        $value = round((float) StockBalance::acrossCompanies()->where('item_id', $this->item2->id)->value('value'), 2);
        $this->assertSame(2000.0, $value, '10 rolls cost 200 each; they are booked into stock at Rs '.$value.'.');
    }

    // =====================================================================
    // Extra checks around the fixes.
    // =====================================================================

    public function test_sales_order_due_date_cannot_be_before_the_order_date(): void
    {
        $this->actingAs($this->owner)->post('/sales/orders', [
            'customer_id' => $this->customer->id, 'order_date' => $this->today(),
            'expected_date' => Carbon::now()->subDay()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 300]],
        ])->assertSessionHasErrors('expected_date');

        $this->assertSame(0, SalesOrder::acrossCompanies()->count());
    }

    public function test_bill_due_date_cannot_be_before_the_bill_date(): void
    {
        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $this->today(), 'due_date' => Carbon::now()->subDays(3)->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 300]],
        ])->assertSessionHasErrors('due_date');

        $this->assertSame(0, SalesInvoice::acrossCompanies()->count());
    }

    public function test_a_typed_due_date_wins_over_the_customers_credit_days(): void
    {
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $this->customer->update(['payment_terms_days' => 30]);
        $tenant->forget();
        $due = Carbon::now()->addDays(5)->toDateString();

        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $this->today(), 'due_date' => $due,
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 300]],
        ])->assertSessionHasNoErrors();

        $this->assertSame($due, SalesInvoice::acrossCompanies()->firstOrFail()->due_date->toDateString());
    }

    public function test_invoice_from_order_cannot_bill_more_than_the_order_has_left(): void
    {
        $order = $this->order();
        $orderLine = $order->lines->first();

        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'sales_order_id' => $order->id, 'invoice_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'sales_order_line_id' => $orderLine->id, 'quantity' => 12, 'rate' => 300]],
        ])->assertSessionHasErrors('posting');
        $this->assertSame(0.0, (float) $orderLine->fresh()->delivered_qty);
        $this->assertSame(0, SalesInvoice::acrossCompanies()->where('status', 'posted')->count());

        // The full 10 bills fine and closes the order.
        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'sales_order_id' => $order->id, 'invoice_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'sales_order_line_id' => $orderLine->id, 'quantity' => 10, 'rate' => 300]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(10.0, (float) $orderLine->fresh()->delivered_qty);
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_one_gahaks_order_cannot_be_billed_to_another_gahak(): void
    {
        $order = $this->order();
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $other = Customer::create(['code' => 'C2', 'name' => 'Bashir']);
        $tenant->forget();

        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $other->id, 'warehouse_id' => $this->warehouse->id,
            'sales_order_id' => $order->id, 'invoice_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'sales_order_line_id' => $order->lines->first()->id, 'quantity' => 2, 'rate' => 300]],
        ])->assertSessionHasErrors('posting');

        $this->assertSame(0.0, (float) $order->lines->first()->fresh()->delivered_qty);
    }

    public function test_service_item_return_reverse_and_cancel_touch_no_stock(): void
    {
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $service = $this->makeItem('TRN', 'Transport Kiraya', 500, 'service');
        $tenant->forget();

        $invoice = $this->quickSale([['item_id' => $service->id, 'quantity' => 2, 'rate' => 500]]);
        $line = $invoice->lines()->first();
        $this->assertSame(1000.0, $this->gl('1110', $this->customer));

        // The Wapsi screen offers the service for this bill (it is not a stock item).
        $items = collect($this->props($this->actingAs($this->owner)->get('/sales/returns/create'))['items']);
        $this->assertTrue($items->contains('id', $service->id));

        $this->actingAs($this->owner)->post('/sales/returns', [
            'customer_id' => $this->customer->id, 'sales_invoice_id' => $invoice->id,
            'warehouse_id' => $this->warehouse->id, 'return_date' => $this->today(),
            'lines' => [['item_id' => $service->id, 'sales_invoice_line_id' => $line->id, 'quantity' => 1, 'rate' => 500]],
        ])->assertSessionHasNoErrors();
        $return = SalesReturn::acrossCompanies()->firstOrFail();
        $this->assertSame('posted', $return->status);
        $this->assertSame(500.0, $this->gl('1110', $this->customer));

        $this->actingAs($this->owner)->post("/sales/returns/{$return->id}/reverse")->assertSessionHasNoErrors();
        $this->assertSame(1000.0, $this->gl('1110', $this->customer));

        $this->actingAs($this->owner)->post("/sales/invoices/{$invoice->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame(0.0, $this->gl('1110', $this->customer));
        $this->assertSame(0.0, $this->gl('4100'));
        $this->assertSame(0, StockBalance::acrossCompanies()->where('item_id', $service->id)->count(), 'A service never enters a godown.');
    }

    public function test_return_tax_cannot_be_more_than_the_bill_tax(): void
    {
        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $this->today(), 'tax_amount' => 100,
            'lines' => [['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]],
        ])->assertSessionHasNoErrors();
        $invoice = SalesInvoice::acrossCompanies()->firstOrFail();
        $line = $invoice->lines()->first();
        $payload = fn (float $tax) => [
            'customer_id' => $this->customer->id, 'sales_invoice_id' => $invoice->id,
            'warehouse_id' => $this->warehouse->id, 'return_date' => $this->today(), 'tax_amount' => $tax,
            'lines' => [['item_id' => $this->item->id, 'sales_invoice_line_id' => $line->id, 'quantity' => 1, 'rate' => 300]],
        ];

        $this->actingAs($this->owner)->post('/sales/returns', $payload(150))->assertSessionHasErrors('posting');
        $this->assertSame(0, SalesReturn::acrossCompanies()->where('status', 'posted')->count());

        $this->actingAs($this->owner)->post('/sales/returns', $payload(20))->assertSessionHasNoErrors();
        $this->assertSame(1, SalesReturn::acrossCompanies()->where('status', 'posted')->count());
    }

    public function test_sales_register_keeps_a_cancelled_bill_in_its_own_month(): void
    {
        $lastMonth = $this->lastMonthInYear();
        if (! $lastMonth) {
            $this->markTestSkipped('Needs last month inside the open fiscal year.');
        }

        $invoice = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]], null, null, $lastMonth->toDateString());
        $this->actingAs($this->owner)->post("/sales/invoices/{$invoice->id}/cancel")->assertSessionHasNoErrors();

        $then = $this->props($this->actingAs($this->owner)->get('/sales/sales-register?from='.$lastMonth->toDateString().'&to='.$lastMonth->copy()->endOfMonth()->toDateString()));
        $this->assertSame(1500.0, (float) $then['total'], 'The bill stays in the month it was made.');

        $now = $this->props($this->actingAs($this->owner)->get('/sales/sales-register?from='.Carbon::now()->startOfMonth()->toDateString().'&to='.$this->today()));
        $this->assertSame(-1500.0, (float) $now['total'], 'The cancel is a minus row on the day it happened.');
        $this->assertTrue((bool) $now['rows'][0]['cancel']);
    }
}
