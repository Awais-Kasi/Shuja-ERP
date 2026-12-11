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
