<?php

namespace Tests\Feature;

use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Permission;
use App\Models\PurchaseBill;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Sales\SalesInvoiceService;
use App\Sales\SalesReturnService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReturnHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'RHT', 'code' => 'RHT', 'base_currency' => 'PKR']);
    }

    /** @param array<int, string> $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'X'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    public function test_sales_returns_require_permission(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))->get('/sales/returns')->assertForbidden();
        $this->actingAs($this->userWith(['sales.return.create']))->get('/sales/returns')->assertOk();
    }

    public function test_purchase_returns_require_permission(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))->get('/purchase/returns')->assertForbidden();
        $this->actingAs($this->userWith(['purchase.return.create']))->get('/purchase/returns')->assertOk();
    }

    public function test_purchase_return_without_enough_stock_shows_urdu_error_and_leaves_no_draft(): void
    {
        $f = $this->stockFixture(10);

        $this->actingAs($this->userWith(['purchase.return.create']))
            ->from('/purchase/returns/create')
            ->post('/purchase/returns', [
                'supplier_id' => $f['supplier']->id,
                'warehouse_id' => $f['warehouse']->id,
                'return_date' => Carbon::now()->toDateString(),
                'lines' => [['item_id' => $f['item']->id, 'quantity' => 15]],
            ])
            ->assertRedirect('/purchase/returns/create')
            ->assertSessionHasErrors(['posting' => 'Widget ka stock kam hai: Main Godown mein sirf 10 hai, aap 15 nikal rahe hain.']);

        // No numberless "Adhoora" draft is left behind, and stock is untouched.
        $this->assertSame(0, PurchaseReturn::count());
        $this->assertSame(0, PurchaseReturnLine::count());
        $this->assertEqualsWithDelta(10, (float) StockBalance::where('item_id', $f['item']->id)->value('quantity'), 0.001);
    }

    public function test_reversing_a_sales_return_after_the_goods_were_sold_again_shows_urdu_error(): void
    {
        $f = $this->stockFixture(10);

        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $invoice = $this->postInvoice($f, 10);                                  // stock 10 → 0
        $return = SalesReturn::create(['company_id' => $this->company->id, 'customer_id' => $f['customer']->id, 'sales_invoice_id' => $invoice->id, 'warehouse_id' => $f['warehouse']->id, 'return_date' => Carbon::now()->toDateString(), 'tax_amount' => 0, 'status' => 'draft']);
        $return->lines()->create(['company_id' => $this->company->id, 'sales_invoice_line_id' => $invoice->lines->first()->id, 'item_id' => $f['item']->id, 'quantity' => 4, 'rate' => 150, 'amount' => 600]);
        app(SalesReturnService::class)->post($return);                          // 4 back → stock 4
        $this->postInvoice($f, 3);                                              // sold again → stock 1
        $tenant->forget();

        $this->actingAs($this->userWith(['sales.return.create']))
            ->from("/sales/returns/{$return->id}")
            ->post("/sales/returns/{$return->id}/reverse")
            ->assertRedirect("/sales/returns/{$return->id}")
            ->assertSessionHasErrors(['reversal' => 'Wapsi cancel nahi ho sakti — Widget ka stock kam hai: Main Godown mein sirf 1 hai, aap 4 nikal rahe hain.']);

        $this->assertSame('posted', $return->refresh()->status);
        $this->assertEqualsWithDelta(1, (float) StockBalance::where('item_id', $f['item']->id)->value('quantity'), 0.001);
    }

    /** Post a return of $qty Widgets against the invoice (priced at the bill rate, 150). */
    private function postReturn(array $f, SalesInvoice $invoice, float $qty): SalesReturn
    {
        $return = SalesReturn::create(['company_id' => $this->company->id, 'customer_id' => $f['customer']->id, 'sales_invoice_id' => $invoice->id, 'warehouse_id' => $f['warehouse']->id, 'return_date' => Carbon::now()->toDateString(), 'tax_amount' => 0, 'status' => 'draft']);
        $return->lines()->create(['company_id' => $this->company->id, 'sales_invoice_line_id' => $invoice->lines->first()->id, 'item_id' => $f['item']->id, 'quantity' => $qty, 'rate' => 150, 'amount' => round($qty * 150, 4)]);

        return app(SalesReturnService::class)->post($return);
    }

    public function test_a_bill_with_goods_returned_shows_and_collects_only_what_is_still_owed(): void
    {
        $f = $this->stockFixture(10);
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $invoice = $this->postInvoice($f, 10);            // 1,500
        $this->postReturn($f, $invoice, 4);               // 600 back → 900 owed
        $cash = Account::create(['company_id' => $this->company->id, 'code' => '1101', 'name' => 'Cash', 'type' => 'asset', 'control_type' => 'cash'])->id;
        $tenant->forget();

        $user = $this->userWith(['sales.invoice.post', 'sales.receipt.manage']);

        $this->actingAs($user)->get("/sales/invoices/{$invoice->id}")->assertInertia(fn ($page) => $page
            ->where('invoice.returned', fn ($v) => abs((float) $v - 600) < 0.01)
            ->where('invoice.balance', fn ($v) => abs((float) $v - 900) < 0.01));
        $this->actingAs($user)->get('/sales/invoices')->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.balance', fn ($v) => abs((float) $v - 900) < 0.01));
        $this->actingAs($user)->get('/sales/receipts/create')->assertInertia(fn ($page) => $page
            ->where('openDocuments.0.outstanding', fn ($v) => abs((float) $v - 900) < 0.01)
            ->where("partyBalances.{$f['customer']->id}", fn ($v) => abs((float) $v - 900) < 0.01));

        // Paying 1,500 with "settle oldest bills": only 900 goes to the bill, the
        // rest stays as advance — the returned 600 is not collected twice.
        $this->actingAs($user)->post('/sales/receipts', [
            'party_id' => $f['customer']->id, 'account_id' => $cash, 'payment_date' => Carbon::now()->toDateString(),
            'amount' => 1500, 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(900, (float) $invoice->refresh()->amount_paid, 0.01);
    }

    public function test_returns_only_count_while_posted_and_in_the_bills_own_currency(): void
    {
        $f = $this->stockFixture(10);
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $invoice = $this->postInvoice($f, 10);                       // 1,500
        $return = $this->postReturn($f, $invoice, 4);                // 600 back
        $this->assertEqualsWithDelta(900, $invoice->fresh()->balanceDue(), 0.01);

        app(SalesReturnService::class)->reverse($return->fresh());   // return cancelled
        $this->assertEqualsWithDelta(1500, $invoice->fresh()->balanceDue(), 0.01);

        // A return against a dollar bill is booked in dollars at the bill's rate,
        // so it nets against that bill and lowers the customer's dollar balance.
        $invoice->forceFill(['currency' => 'USD', 'fx_rate' => 280])->save();
        $dollarReturn = $this->postReturn($f, $invoice->fresh()->load('lines'), 2);   // $300 back
        $this->assertEqualsWithDelta(300, $invoice->fresh()->returnedTotal(), 0.01);
        $this->assertEqualsWithDelta(1200, $invoice->fresh()->balanceDue(), 0.01);
        $ar = $dollarReturn->fresh()->journal->lines()->whereNotNull('party_id')->first();
        $this->assertSame('USD', $ar->currency);
        $this->assertEqualsWithDelta(300, (float) $ar->credit, 0.01);
        $this->assertEqualsWithDelta(84000, (float) $ar->base_credit, 0.01);
        $tenant->forget();
    }

    public function test_a_return_cannot_be_put_on_another_customers_bill(): void
    {
        $f = $this->stockFixture(10);
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $invoice = $this->postInvoice($f, 10);
        $other = Customer::create(['company_id' => $this->company->id, 'code' => 'C2', 'name' => 'Doosra']);
        $tenant->forget();

        $this->actingAs($this->userWith(['sales.return.create']))
            ->from('/sales/returns/create')
            ->post('/sales/returns', [
                'customer_id' => $other->id, 'sales_invoice_id' => $invoice->id, 'warehouse_id' => $f['warehouse']->id,
                'return_date' => Carbon::now()->toDateString(),
                'lines' => [['item_id' => $f['item']->id, 'sales_invoice_line_id' => $invoice->lines->first()->id, 'quantity' => 4, 'rate' => 150]],
            ])
            ->assertSessionHasErrors('sales_invoice_id');

        $this->assertSame(0, SalesReturn::count());
        $this->assertEqualsWithDelta(1500, $invoice->fresh()->balanceDue(), 0.01);
    }

    public function test_money_typed_against_a_returned_bill_is_capped_at_what_is_still_owed(): void
    {
        $f = $this->stockFixture(10);
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $invoice = $this->postInvoice($f, 10);                       // 1,500
        $this->postReturn($f, $invoice, 4);                          // 900 owed
        $cash = Account::create(['company_id' => $this->company->id, 'code' => '1101', 'name' => 'Cash', 'type' => 'asset', 'control_type' => 'cash'])->id;
        $tenant->forget();

        $this->actingAs($this->userWith(['sales.receipt.manage']))
            ->from('/sales/receipts/create')
            ->post('/sales/receipts', [
                'party_id' => $f['customer']->id, 'account_id' => $cash, 'payment_date' => Carbon::now()->toDateString(),
                'amount' => 1500, 'allocations' => [['id' => $invoice->id, 'amount' => 1500]],
            ])
            ->assertSessionHasErrors();

        $this->assertEqualsWithDelta(0, (float) $invoice->fresh()->amount_paid, 0.01);
    }

    public function test_the_supplier_bill_list_counts_goods_sent_back(): void
    {
        $f = $this->stockFixture(10);
        $bill = PurchaseBill::create(['company_id' => $this->company->id, 'supplier_id' => $f['supplier']->id, 'number' => 'BILL-1', 'bill_date' => Carbon::now()->toDateString(),
            'status' => 'posted', 'subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000, 'amount_paid' => 200]);
        PurchaseReturn::create(['company_id' => $this->company->id, 'supplier_id' => $f['supplier']->id, 'purchase_bill_id' => $bill->id, 'warehouse_id' => $f['warehouse']->id,
            'number' => 'PRT-1', 'return_date' => Carbon::now()->toDateString(), 'status' => 'posted', 'subtotal' => 300, 'tax_amount' => 0, 'total' => 300]);
        PurchaseReturn::create(['company_id' => $this->company->id, 'supplier_id' => $f['supplier']->id, 'purchase_bill_id' => $bill->id, 'warehouse_id' => $f['warehouse']->id,
            'number' => 'PRT-2', 'return_date' => Carbon::now()->toDateString(), 'status' => 'reversed', 'subtotal' => 100, 'tax_amount' => 0, 'total' => 100]);

        $this->actingAs($this->userWith(['purchase.bill.post']))->get('/purchase/bills')->assertInertia(fn ($page) => $page
            ->where('bills.data.0.balance', fn ($v) => abs((float) $v - 500) < 0.01));
    }

    public function test_switched_off_customer_and_item_still_show_for_returns_and_stock_fixes(): void
    {
        $f = $this->stockFixture(10);
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $invoice = $this->postInvoice($f, 6);             // 6 sold, 4 left in the godown
        $tenant->forget();
        $f['customer']->update(['is_active' => false]);
        $f['item']->update(['is_active' => false]);

        $user = $this->userWith(['sales.return.create', 'sales.receipt.manage', 'inventory.adjustment.create']);

        $this->actingAs($user)->get('/sales/returns/create')->assertInertia(fn ($page) => $page
            ->where('customers', fn ($c) => collect($c)->contains('id', $f['customer']->id))
            ->where('items', fn ($i) => collect($i)->contains('id', $f['item']->id)));

        // The Udhaar "Paisa Aaya" deep link still picks the switched-off gahak.
        $this->actingAs($user)->get("/sales/receipts/create?party={$f['customer']->id}")->assertInertia(fn ($page) => $page
            ->where('preselectParty', $f['customer']->id)
            ->where('parties', fn ($p) => collect($p)->contains(fn ($x) => $x['id'] === $f['customer']->id && $x['is_active'] === false)));

        // The 4 bags left can still be corrected in Stock Durusti.
        $this->actingAs($user)->get('/inventory/adjustments/create')->assertInertia(fn ($page) => $page
            ->where('items', fn ($i) => collect($i)->contains(fn ($x) => $x['id'] === $f['item']->id && $x['name'] === 'Widget (band)')));
        $this->assertNotNull($invoice);
    }

    /**
     * An open period, the usual accounts, one item ("Widget") with $qty in stock
     * in "Main Godown", plus a customer and a supplier.
     *
     * @return array{warehouse: Warehouse, item: Item, customer: Customer, supplier: Supplier}
     */
    private function stockFixture(float $qty): array
    {
        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $cid = $this->company->id;

        $fy = FiscalYear::create(['company_id' => $cid, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $cid, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        $acct = [];
        foreach ([['1123', 'asset', 'inventory'], ['1110', 'asset', 'ar'], ['2110', 'liability', 'ap'], ['4100', 'income', null], ['5100', 'expense', null]] as [$code, $type, $control]) {
            $acct[$code] = Account::create(['company_id' => $cid, 'code' => $code, 'name' => 'A'.$code, 'type' => $type, 'control_type' => $control])->id;
        }

        $uom = Uom::create(['company_id' => $cid, 'code' => 'PCS', 'name' => 'Pcs']);
        $warehouse = Warehouse::create(['company_id' => $cid, 'code' => 'WH1', 'name' => 'Main Godown']);
        $item = Item::create(['company_id' => $cid, 'code' => 'W', 'name' => 'Widget', 'uom_id' => $uom->id, 'inventory_account_id' => $acct['1123'], 'income_account_id' => $acct['4100'], 'cogs_account_id' => $acct['5100'], 'valuation_method' => 'weighted_average']);
        $customer = Customer::create(['company_id' => $cid, 'code' => 'C', 'name' => 'Cust', 'receivable_account_id' => $acct['1110']]);
        $supplier = Supplier::create(['company_id' => $cid, 'code' => 'S', 'name' => 'Supp', 'payable_account_id' => $acct['2110']]);

        app(InventoryService::class)->receive($item, $warehouse, $qty, 100);
        $tenant->forget();

        return ['warehouse' => $warehouse, 'item' => $item, 'customer' => $customer, 'supplier' => $supplier];
    }

    /** @param array{warehouse: Warehouse, item: Item, customer: Customer, supplier: Supplier} $f */
    private function postInvoice(array $f, float $qty): SalesInvoice
    {
        $inv = SalesInvoice::create(['company_id' => $this->company->id, 'customer_id' => $f['customer']->id, 'warehouse_id' => $f['warehouse']->id, 'invoice_date' => Carbon::now()->toDateString(), 'status' => 'draft', 'subtotal' => 0, 'tax_amount' => 0, 'total' => 0, 'cogs_total' => 0]);
        $inv->lines()->create(['company_id' => $this->company->id, 'item_id' => $f['item']->id, 'quantity' => $qty, 'rate' => 150, 'amount' => round($qty * 150, 4)]);

        return app(SalesInvoiceService::class)->post($inv)->load('lines');
    }
}
