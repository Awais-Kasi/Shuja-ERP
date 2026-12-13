<?php

namespace Tests\Feature;

use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\Item;
use App\Models\Permission;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for the purchasing / money-out audit bugs that are now fixed:
 * maal-aamad ↔ bill guards and exact GRNI clearing, returns at the bill's price,
 * company-scoped ids, bad report dates, free goods and the bill-cancel flow.
 */
class PurchasingAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    private Item $item;

    private Item $item2;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private Supplier $supplier2;

    /** @var array<string, int> code => id */
    private array $acc = [];

    // Company B records (another tenant)
    private Supplier $otherSupplier;

    private Item $otherItem;

    private Warehouse $otherWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR']);
        app(TenantManager::class)->set($this->company);

        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'Year', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);

        foreach ([
            ['1101', 'Cash', 'asset', 'cash'], ['1102', 'Bank', 'asset', 'bank'], ['1110', 'AR', 'asset', 'ar'],
            ['1123', 'Inventory', 'asset', null], ['1130', 'Input Tax', 'asset', 'tax'],
            ['2110', 'AP', 'liability', 'ap'], ['2115', 'GRNI', 'liability', 'grni'],
            ['4100', 'Sales', 'income', null], ['4400', 'FX', 'income', null],
            ['5100', 'COGS', 'expense', null], ['5500', 'Inventory Variance', 'expense', null], ['6200', 'Freight', 'expense', null],
        ] as [$code, $name, $type, $control]) {
            $this->acc[$code] = Account::create(['company_id' => $this->company->id, 'code' => $code, 'name' => $name, 'type' => $type, 'control_type' => $control])->id;
        }

        $uom = Uom::create(['company_id' => $this->company->id, 'code' => 'KG', 'name' => 'Kg']);
        $this->warehouse = Warehouse::create(['company_id' => $this->company->id, 'code' => 'MAIN', 'name' => 'Main Godown']);
        $this->item = Item::create([
            'company_id' => $this->company->id, 'code' => 'BAG', 'name' => 'Shopping Bag', 'uom_id' => $uom->id, 'tracks_inventory' => true,
            'is_purchasable' => true, 'inventory_account_id' => $this->acc['1123'], 'income_account_id' => $this->acc['4100'], 'cogs_account_id' => $this->acc['5100'],
        ]);
        $this->item2 = Item::create([
            'company_id' => $this->company->id, 'code' => 'ROLL', 'name' => 'Poly Roll', 'uom_id' => $uom->id, 'tracks_inventory' => true,
            'is_purchasable' => true, 'inventory_account_id' => $this->acc['1123'], 'income_account_id' => $this->acc['4100'], 'cogs_account_id' => $this->acc['5100'],
        ]);
        $this->supplier = Supplier::create(['company_id' => $this->company->id, 'code' => 'S1', 'name' => 'Poly Traders']);
        $this->supplier2 = Supplier::create(['company_id' => $this->company->id, 'code' => 'S2', 'name' => 'Karachi Granules']);

        // Opening stock: 50 bags @ 100 and 50 rolls @ 40 (no voucher — tests compare movements from here).
        app(InventoryService::class)->receive($this->item, $this->warehouse, 50, 100);
        app(InventoryService::class)->receive($this->item2, $this->warehouse, 50, 40);

        // ---- Company B (another tenant on the same server)
        $this->other = Company::create(['name' => 'Other', 'code' => 'OT', 'base_currency' => 'PKR']);
        app(TenantManager::class)->set($this->other);
        $uomB = Uom::create(['company_id' => $this->other->id, 'code' => 'PC', 'name' => 'Pc']);
        $invB = Account::create(['company_id' => $this->other->id, 'code' => '1123', 'name' => 'Inv B', 'type' => 'asset']);
        $this->otherWarehouse = Warehouse::create(['company_id' => $this->other->id, 'code' => 'BW', 'name' => 'B Godown']);
        $this->otherItem = Item::create(['company_id' => $this->other->id, 'code' => 'BX', 'name' => 'B Item', 'uom_id' => $uomB->id, 'tracks_inventory' => true, 'inventory_account_id' => $invB->id]);
        $this->otherSupplier = Supplier::create(['company_id' => $this->other->id, 'code' => 'BS', 'name' => 'Secret Supplier of B']);

        app(TenantManager::class)->forget();
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<int, string>|null $abilities */
    private function owner(?array $abilities = null): User
    {
        $abilities ??= [
            'purchase.supplier.manage', 'purchase.order.manage', 'purchase.grn.create', 'purchase.bill.post',
            'purchase.payment.manage', 'purchase.return.create', 'accounting.report.view', 'inventory.valuation.view',
        ];
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'T'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    /** Net ledger balance (debit − credit, base) of an account, optionally for one party. */
    private function gl(string $code, ?object $party = null): float
    {
        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')
            ->where('l.account_id', $this->acc[$code])
            ->when($party, fn ($q) => $q->where('l.party_type', $party->getMorphClass())->where('l.party_id', $party->id))
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    /** What we owe the supplier per its Khata (positive = we owe). */
    private function khata(Supplier $supplier): float
    {
        return -$this->gl('2110', $supplier);
    }

    private function stockValue(?Item $item = null): float
    {
        return round((float) StockBalance::where('item_id', ($item ?? $this->item)->id)->where('warehouse_id', $this->warehouse->id)->value('value'), 2);
    }

    private function stockQty(?Item $item = null): float
    {
        return (float) StockBalance::where('item_id', ($item ?? $this->item)->id)->where('warehouse_id', $this->warehouse->id)->value('quantity');
    }

    private function receive(User $user, float $qty, float $rate, ?Supplier $supplier = null, ?Item $item = null): GoodsReceipt
    {
        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'warehouse_id' => $this->warehouse->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => ($item ?? $this->item)->id, 'quantity' => $qty, 'rate' => $rate]],
        ])->assertSessionHasNoErrors();

        return GoodsReceipt::orderByDesc('id')->firstOrFail();
    }

    /** Posts the bill exactly the way the bills/create page sends it. */
    private function billFor(User $user, GoodsReceipt $grn, array $overrides = [], ?array $lines = null)
    {
        $grn->load('lines');

        return $this->actingAs($user)->post('/purchase/bills', array_merge([
            'supplier_id' => $grn->supplier_id,
            'goods_receipt_id' => $grn->id,
            'bill_date' => Carbon::now()->toDateString(),
            'due_date' => '',
            'supplier_invoice_no' => '',
            'tax_amount' => '',
            'memo' => '',
            'lines' => $lines ?? $grn->lines->map(fn ($l) => [
                'item_id' => $l->item_id, 'quantity' => (float) $l->quantity, 'rate' => (float) $l->rate,
            ])->all(),
        ], $overrides));
    }

    private function quickPurchase(User $user, float $qty, float $rate, ?float $paid = null, ?string $date = null): PurchaseBill
    {
        $this->actingAs($user)->post('/purchase/quick', array_filter([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => $date ?? Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => $qty, 'rate' => $rate]],
            'amount_paid' => $paid,
            'account_id' => $paid !== null ? $this->acc['1101'] : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();

        return PurchaseBill::orderByDesc('id')->firstOrFail();
    }

    /**
     * Was a bug: one maal-aamad can be billed twice. Nothing in PurchaseBillController::store
     * or PurchaseBillService::post checks that the GRN is still unbilled, so a double
     * click / second tab / back-button re-submit books the supplier twice.
     * Expected: 2nd bill rejected; AP = 1000, GRNI = 0. Actual: AP = 2000, GRNI debit 1000.
     */
    public function test_a_receipt_cannot_be_billed_twice(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100);

        $this->billFor($user, $grn)->assertSessionHasNoErrors();
        $this->billFor($user, $grn); // same form submitted again

        $this->assertSame(1, PurchaseBill::where('status', 'posted')->count(), 'the same maal-aamad was billed twice');
        $this->assertEqualsWithDelta(1000, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta(0, $this->gl('2115'), 0.01);
    }

    /**
     * Was a bug: a CANCELLED maal-aamad can still be billed (?goods_receipt_id=… stays in the
     * URL / old tab). The bill debits GRNI that was already reversed, and the supplier
     * is owed for goods that left the godown. Expected: rejected.
     */
    public function test_a_cancelled_receipt_cannot_be_billed(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100);
        $this->actingAs($user)->post("/purchase/receipts/{$grn->id}/cancel")->assertSessionHas('success');

        $this->billFor($user, $grn->fresh());

        $this->assertSame(0, PurchaseBill::where('status', 'posted')->count(), 'a bill was booked on a cancelled maal-aamad');
        $this->assertEqualsWithDelta(0, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta(0, $this->gl('2115'), 0.01);
    }

    /**
     * Was a bug: the bill's supplier is never checked against the maal-aamad's supplier. The
     * bills/create page lets the owner change the Supplier dropdown after picking the
     * receipt; the bill then books supplier B's Khata for supplier A's goods and marks
     * A's receipt billed. Expected: rejected.
     */
    public function test_bill_supplier_must_match_the_receipts_supplier(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100, $this->supplier);

        $this->billFor($user, $grn, ['supplier_id' => $this->supplier2->id]);

        $this->assertSame(0, PurchaseBill::where('supplier_id', $this->supplier2->id)->where('status', 'posted')->count());
        $this->assertEqualsWithDelta(0, $this->khata($this->supplier2), 0.01);
    }

    /**
     * Was a bug: GRNI never clears when the bill rate differs from the maal-aamad rate (the
     * bills/create page lets the owner type the supplier's real rate). The difference
     * stays on GRNI forever and never reaches stock / COGS.
     * GRN 10 @ 100 (Cr GRNI 1000); bill 10 @ 110 (Dr GRNI 1100, Cr AP 1100).
     * Expected: GRNI 0 and the extra 100 in stock value (goods still on hand) or a
     * price-variance account. Actual: GRNI has a 100 debit, stock still valued 6000.
     */
    public function test_bill_at_a_different_rate_clears_grni_and_reaches_stock_value(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100);

        $this->billFor($user, $grn, [], [['item_id' => $this->item->id, 'quantity' => 10, 'rate' => 110]])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(1100, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta(0, $this->gl('2115'), 0.01, 'GRNI left with the price difference');
        // Stock ledger and the Inventory account must agree with what was really paid.
        $this->assertEqualsWithDelta($this->gl('1123') + 7000.0, $this->stockValue() + $this->stockValue($this->item2), 0.01);
    }

    /**
     * Was a bug: billing fewer units than were received marked the whole receipt
     * billed and stranded GRNI. Now the bill must carry exactly the quantity that
     * came in (a short delivery is a Wapsi), with a plain message.
     */
    public function test_a_bill_for_fewer_units_than_received_is_refused(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100);

        $this->billFor($user, $grn, [], [['item_id' => $this->item->id, 'quantity' => 8, 'rate' => 100]])
            ->assertSessionHasErrors(['posting' => 'Shopping Bag: maal-aamad mein 10 aaya, bill mein 8 likha hai. Bill mein wohi tadaad rakhein jo aayi thi — kam maal ka hisaab "Supplier ko Wapsi" se karein.']);

        $this->assertSame(0, PurchaseBill::count());
        $this->assertFalse((bool) $grn->fresh()->billed);
        $this->assertEqualsWithDelta(-1000, $this->gl('2115'), 0.01);
        $this->actingAs($user)->get('/purchase/bills/create')->assertInertia(fn ($page) => $page
            ->where('unbilledReceipts', fn ($r) => collect($r)->contains('id', $grn->id)));
    }

    /**
     * Was a bug: a return against a bill debits the supplier only at our AVERAGE
     * stock cost, not at the price the supplier charged. Opening 50 @ 100, buy 10 @ 200
     * on credit (owe 2000), send all 10 back → supplier's own statement says 0, our
     * Khata still says we owe 833.33. Expected Khata 0. Actual 833.33.
     */
    public function test_returning_a_whole_bill_clears_the_supplier_khata(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 10, 200);
        $line = $bill->lines()->first();

        $this->actingAs($user)->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id,
            'purchase_bill_id' => $bill->id,
            'warehouse_id' => $this->warehouse->id,
            'return_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'purchase_bill_line_id' => $line->id, 'quantity' => 10]],
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0, $this->khata($this->supplier), 0.01, 'all goods returned but Khata still shows money owed');
        $this->assertEqualsWithDelta(0, $bill->fresh()->balanceDue(), 0.01);
    }

    /**
     * Was a bug: with a bill chosen, "Aur maal daalein" adds a line with no bill-line link, and
     * that line is never capped by what the bill had. Bill for 10 bags; the owner
     * returns 10 (linked) + 30 (extra line) = 40 bags "against" that bill.
     * Expected: refused (only 10 can go back on this bill). Actual: accepted.
     */
    public function test_return_against_a_bill_cannot_exceed_what_the_bill_had(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 10, 100);
        $line = $bill->lines()->first();

        $this->actingAs($user)->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id,
            'purchase_bill_id' => $bill->id,
            'warehouse_id' => $this->warehouse->id,
            'return_date' => Carbon::now()->toDateString(),
            'lines' => [
                ['item_id' => $this->item->id, 'purchase_bill_line_id' => $line->id, 'quantity' => 10],
                ['item_id' => $this->item->id, 'purchase_bill_line_id' => null, 'quantity' => 30],
            ],
        ]);

        $this->assertSame(0, PurchaseReturn::where('status', 'posted')->count(), '40 bags returned against a 10-bag bill');
    }

    /**
     * Was a bug: the return line's item is never checked against its bill line. On the form,
     * the Maal dropdown of a loaded bill line stays editable, so changing it keeps the
     * bill-line link: Poly Roll leaves stock while the BAG bill line is marked returned.
     * Expected: refused. Actual: accepted; BAG line returned_qty = 5, rolls left stock.
     */
    public function test_return_line_item_must_match_its_bill_line(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 10, 100);
        $line = $bill->lines()->first(); // BAG line

        $this->actingAs($user)->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id,
            'purchase_bill_id' => $bill->id,
            'warehouse_id' => $this->warehouse->id,
            'return_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item2->id, 'purchase_bill_line_id' => $line->id, 'quantity' => 5]],
        ]);

        $this->assertSame(0, PurchaseReturn::where('status', 'posted')->count(), 'rolls returned against a bag bill line');
        $this->assertEquals(50.0, $this->stockQty($this->item2));
    }

    /**
     * Was a bug: GoodsReceiptController::store validates supplier_id with a bare 'integer'.
     * A company-A user can post a maal-aamad naming company B's supplier; it posts,
     * and then the receipts list and the receipt page crash (500) for company A.
     * Expected: validation error, no GRN. Actual: GRN posted.
     */
    public function test_receipt_with_another_companys_supplier_is_rejected(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => $this->otherSupplier->id,
            'warehouse_id' => $this->warehouse->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 10]],
        ]);

        $this->actingAs($user)->get('/purchase/receipts')->assertOk();
        $this->assertSame(0, GoodsReceipt::acrossCompanies()->where('supplier_id', $this->otherSupplier->id)->count());
    }

    /**
     * Was a bug: same unscoped validation for warehouse_id / item_id → 500 instead of a
     * friendly error (InventoryService gets a null Warehouse / null item).
     */
    public function test_receipt_with_another_companys_warehouse_or_item_gives_an_error_not_a_crash(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->otherWarehouse->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 10]],
        ])->assertStatus(302);

        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->otherItem->id, 'quantity' => 1, 'rate' => 10]],
        ])->assertStatus(302);
    }

    /**
     * Was a bug: PurchaseBillController::store — supplier_id / goods_receipt_id / item_id /
     * account_id are bare 'integer'. Another company's supplier → 500 (null supplier).
     */
    public function test_bill_with_another_companys_supplier_gives_an_error_not_a_crash(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 2, 100);

        $this->billFor($user, $grn, ['supplier_id' => $this->otherSupplier->id])->assertStatus(302);
        $this->assertSame(0, PurchaseBill::acrossCompanies()->where('supplier_id', $this->otherSupplier->id)->count());
    }

    /**
     * Was a bug: PurchaseOrderController::store — supplier_id / warehouse_id / item_id are
     * bare 'integer'. A PO naming B's supplier is saved; then the PO list crashes (500).
     */
    public function test_purchase_order_with_another_companys_supplier_is_rejected(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/orders', [
            'supplier_id' => $this->otherSupplier->id,
            'order_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->otherItem->id, 'quantity' => 1, 'rate' => 10]],
        ]);

        $this->actingAs($user)->get('/purchase/orders')->assertOk();
        $this->assertSame(0, PurchaseOrder::acrossCompanies()->where('supplier_id', $this->otherSupplier->id)->count());
    }

    /**
     * Was a bug: a maal-aamad line may point at ANY purchase-order line (another PO, another
     * item); its received_qty is bumped and that PO can flip to "received" though
     * nothing for it arrived. Expected: refused. Actual: PO-2 line received_qty = 5.
     */
    public function test_receipt_line_cannot_tick_off_another_orders_line(): void
    {
        $user = $this->owner();
        foreach ([1, 2] as $n) {
            $this->actingAs($user)->post('/purchase/orders', [
                'supplier_id' => $this->supplier->id,
                'warehouse_id' => $this->warehouse->id,
                'order_date' => Carbon::now()->toDateString(),
                'lines' => [['item_id' => $n === 1 ? $this->item->id : $this->item2->id, 'quantity' => 5, 'rate' => 100]],
            ])->assertSessionHasNoErrors();
        }
        [$po1, $po2] = PurchaseOrder::orderBy('id')->get()->all();
        $po2Line = PurchaseOrderLine::where('purchase_order_id', $po2->id)->first();

        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_order_id' => $po1->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'purchase_order_line_id' => $po2Line->id, 'quantity' => 5, 'rate' => 100]],
        ]);

        $this->assertEquals(0.0, (float) $po2Line->fresh()->received_qty, 'PO-2 (rolls) marked received by a bag receipt for PO-1');
    }

    /**
     * Was a bug: a typed/garbled date in the URL crashes these screens (500) — Request::date()
     * throws on bad input. The bills list already guards this with dateFilter().
     */
    public function test_bad_dates_in_the_url_do_not_crash_purchase_reports(): void
    {
        $user = $this->owner();
        $this->quickPurchase($user, 1, 100);

        $statuses = [];
        foreach ([
            "/purchase/supplier-ledger/{$this->supplier->id}?from=abc",
            '/purchase/purchase-register?from=abc',
            '/reports/aged-payables?as_of=abc',
            '/reports/aged-receivables?as_of=kal',
            '/reports/stock-aging?as_of=31/12/2026',
            '/reports/sales-tax?from=abc&to=2026-02-30',
        ] as $url) {
            $statuses[$url] = $this->actingAs($user)->get($url)->getStatusCode();
        }

        $this->assertSame([200, 200, 200, 200, 200, 200], array_values($statuses), json_encode($statuses));
    }

    /**
     * Was a bug: clearing "Udhaar ke din" on Naya Supplier sends '' → null, and
     * Supplier::create() writes NULL into the NOT NULL payment_terms_days column → 500.
     * update() already casts it with (int); store() does not.
     */
    public function test_new_supplier_with_empty_terms_is_saved(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/suppliers', [
            'code' => 'S9', 'name' => 'Naya Wala', 'tax_registration_no' => '', 'phone' => '',
            'email' => '', 'address' => '', 'payment_terms_days' => '',
        ])->assertStatus(302)->assertSessionHasNoErrors();

        $this->assertSame(1, Supplier::where('code', 'S9')->count());
    }

    /**
     * Was a bug: a maal-aamad where everything came free (rate 0 — "bonus maal",
     * samples) cannot be saved; the owner gets accountant jargon
     * "Voucher mein kam az kam do lines honi chahiye." Expected: stock received at
     * zero cost (no voucher needed). Same on Nai Khareed.
     */
    public function test_free_goods_can_be_received(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 0]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(55.0, $this->stockQty());
    }

    /**
     * Was a bug: the bill cancel dialog ticks "Maal-aamad bhi cancel karein" by
     * default. Once any of the goods were used/sold the whole cancel fails, and the
     * owner only sees a bare stock message ("Shopping Bag ka stock kam hai…") with no
     * hint that it is the maal-aamad part — the bill itself could be cancelled.
     * GoodsReceiptController::cancel prefixes "Maal-aamad cancel nahi ho sakti — ";
     * PurchaseBillController::cancel does not.
     */
    public function test_bill_cancel_with_goods_used_explains_the_receipt_part(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 10, 100);
        // 55 of the 60 bags leave the godown (a stock durusti / sale).
        app(TenantManager::class)->set($this->company);
        app(InventoryService::class)->issue($this->item, $this->warehouse, 55);
        app(TenantManager::class)->forget();

        $this->actingAs($user)->post("/purchase/bills/{$bill->id}/cancel", ['cancel_receipt' => true, 'undo_payments' => false]);

        $this->assertStringContainsString('aamad', (string) session('error'), 'message: '.session('error'));
    }

    // ================================================================== New behaviour around the fixes

    /** The stock value and the Inventory account move together (opening stock had no voucher). */
    private function assertStockMatchesLedger(float $stockBefore, float $glBefore, string $why): void
    {
        $this->assertEqualsWithDelta(
            round($this->stockValue() - $stockBefore, 2),
            round($this->gl('1123') - $glBefore, 2),
            0.01,
            $why,
        );
    }

    /**
     * A bill priced above the receipt while half of the goods were already used:
     * the half still in the godown raises the stock value, the used half goes to
     * 5500. Cancelling the bill puts everything back exactly.
     */
    public function test_rate_difference_splits_between_stock_and_variance_and_cancel_undoes_it(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100);
        app(TenantManager::class)->set($this->company);
        app(InventoryService::class)->issue($this->item, $this->warehouse, 55); // 5 of 60 left
        app(TenantManager::class)->forget();
        $stock = $this->stockValue();
        $ledger = $this->gl('1123');

        $this->billFor($user, $grn, [], [['item_id' => $this->item->id, 'quantity' => 10, 'rate' => 120]])->assertSessionHasNoErrors();
        $bill = PurchaseBill::firstOrFail();

        $this->assertEqualsWithDelta(1200, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta(0, $this->gl('2115'), 0.01, 'GRNI cleared exactly');
        $this->assertEqualsWithDelta(100, $this->gl('5500'), 0.01, 'used half of the 200 difference');
        $this->assertEqualsWithDelta($stock + 100, $this->stockValue(), 0.01, 'half still in the godown');
        $this->assertStockMatchesLedger($stock, $ledger, 'bill');

        $this->actingAs($user)->post("/purchase/bills/{$bill->id}/cancel", ['cancel_receipt' => false])->assertSessionHas('success');

        $this->assertEqualsWithDelta(0, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta(-1000, $this->gl('2115'), 0.01, 'receipt accrual is back');
        $this->assertEqualsWithDelta(0, $this->gl('5500'), 0.01);
        $this->assertEqualsWithDelta($stock, $this->stockValue(), 0.01);
        $this->assertStockMatchesLedger($stock, $ledger, 'bill cancel');
    }

    /** Cancelling a higher-priced bill after ALL the goods were used: stock stays, Inventory is squared with 5500. */
    public function test_cancelling_a_rate_difference_after_the_goods_are_gone_keeps_stock_equal_to_ledger(): void
    {
        $user = $this->owner();
        $grn = $this->receive($user, 10, 100);
        $this->billFor($user, $grn, [], [['item_id' => $this->item->id, 'quantity' => 10, 'rate' => 120]])->assertSessionHasNoErrors();
        $bill = PurchaseBill::firstOrFail();
        app(TenantManager::class)->set($this->company);
        app(InventoryService::class)->issue($this->item, $this->warehouse, 60); // all gone
        app(TenantManager::class)->forget();
        $stock = $this->stockValue();
        $ledger = $this->gl('1123');

        $this->actingAs($user)->post("/purchase/bills/{$bill->id}/cancel", ['cancel_receipt' => false])->assertSessionHas('success');

        $this->assertEqualsWithDelta(0, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta(-1000, $this->gl('2115'), 0.01);
        $this->assertEqualsWithDelta(-200, $this->gl('5500'), 0.01, 'the difference already in COGS comes back through 5500');
        $this->assertStockMatchesLedger($stock, $ledger, 'cancel after the goods were used');
    }

    /** A bill-priced return and its cancel: the Khata and the stock both come back exactly. */
    public function test_cancelling_a_return_at_bill_price_restores_khata_and_stock(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 10, 200);
        $stock = $this->stockValue();
        $ledger = $this->gl('1123');

        $this->actingAs($user)->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id, 'purchase_bill_id' => $bill->id, 'warehouse_id' => $this->warehouse->id,
            'return_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'purchase_bill_line_id' => $bill->lines()->first()->id, 'quantity' => 10]],
        ])->assertSessionHasNoErrors();
        $return = PurchaseReturn::firstOrFail();
        $this->assertEqualsWithDelta(2000, (float) $return->total, 0.01);
        $this->assertEqualsWithDelta(5000, $this->stockValue(), 0.01, 'old stock back at its own cost');
        $this->assertStockMatchesLedger($stock, $ledger, 'return');

        $this->actingAs($user)->post("/purchase/returns/{$return->id}/reverse")->assertSessionHas('success');

        $this->assertEqualsWithDelta(2000, $this->khata($this->supplier), 0.01);
        $this->assertEqualsWithDelta($stock, $this->stockValue(), 0.01);
        $this->assertEqualsWithDelta(0, $this->gl('5500'), 0.01);
        $this->assertStockMatchesLedger($stock, $ledger, 'return cancel');
    }

    /** Nai Khareed of free goods only: stock in, no bill, a plain success message. */
    public function test_quick_purchase_of_free_goods_needs_no_bill(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/quick', [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id,
            'purchase_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 3, 'rate' => 0]],
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertEquals(53.0, $this->stockQty());
        $this->assertSame(0, PurchaseBill::count());
        $this->assertNull(GoodsReceipt::firstOrFail()->journal_id);
    }

    /** "Udhaar ke din" of the supplier set the bill's pay-by date when none is given. */
    public function test_supplier_terms_set_the_bill_due_date(): void
    {
        $user = $this->owner();
        $this->supplier->update(['payment_terms_days' => 30]);

        $bill = $this->quickPurchase($user, 1, 100);

        $this->assertSame(Carbon::now()->addDays(30)->toDateString(), $bill->due_date->toDateString());
    }

    /** The bill page shows paid / still owed; an old link to a billed receipt goes back to it. */
    public function test_bill_page_shows_paid_and_baqi_and_a_billed_receipt_cannot_reopen_the_form(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 10, 100, 400);

        $this->actingAs($user)->get("/purchase/bills/{$bill->id}")->assertInertia(fn ($page) => $page
            ->where('bill.amount_paid', fn ($v) => abs((float) $v - 400) < 0.01)
            ->where('bill.balance', fn ($v) => abs((float) $v - 600) < 0.01)
            ->where('bill.supplier_id', $this->supplier->id)
            ->where('bill.receipt.goods_in_stock', true));

        $this->actingAs($user)->get("/purchase/bills/create?goods_receipt_id={$bill->goods_receipt_id}")
            ->assertRedirect("/purchase/receipts/{$bill->goods_receipt_id}")
            ->assertSessionHas('error');
    }

    /** Roman-Urdu messages and bill links where the owner reads them. */
    public function test_receipt_and_order_messages_are_urdu_and_register_rows_link_to_bills(): void
    {
        $user = $this->owner();
        $this->actingAs($user)->post('/purchase/receipts', [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id,
            'receipt_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 10]],
        ])->assertSessionHas('success', 'Maal-aamad GRN-00001 pakki ho gayi — maal stock mein aa gaya.');

        $this->actingAs($user)->post('/purchase/orders', [
            'supplier_id' => $this->supplier->id, 'order_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 10]],
        ])->assertSessionHas('success', 'Kharidari order PO-00001 ban gaya.');

        $bill = $this->quickPurchase($user, 1, 100);
        $this->actingAs($user)->get('/purchase/purchase-register')->assertInertia(fn ($page) => $page
            ->where('rows.0.id', $bill->id));
    }
}
