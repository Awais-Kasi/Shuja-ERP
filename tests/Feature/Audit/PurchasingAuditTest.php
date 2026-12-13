<?php

namespace Tests\Feature\Audit;

use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\PurchaseBill;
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
 * QA audit — purchasing and money going out.
 * STATUS (v1.11.0): every bug in this file is FIXED — the tests now guard against
 * regressions and must stay green. Each asserts the correct behaviour; its
 * docblock still describes what used to go wrong.
 */
class PurchasingAuditTest extends TestCase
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
            'purchase.payment.manage', 'purchase.return.create', 'accounting.report.view',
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

    // ================================================================== Aged payables

    /**
     * BUG: Aged Payables "as of" a past date uses today's amount_paid, so a bill that
     * was unpaid on that date but paid since then disappears from the old report
     * (returns ARE filtered by date — payments are not).
     * Bill dated 10 days ago (unpaid), paid today; report as of yesterday must show 1000.
     */
    public function test_aged_payables_as_of_a_past_date_ignores_later_payments(): void
    {
        $user = $this->owner();
        $tenDaysAgo = Carbon::now()->subDays(10)->toDateString();
        if (Carbon::parse($tenDaysAgo)->year !== Carbon::now()->year) {
            $this->markTestSkipped('needs both dates in one fiscal year');
        }
        $this->quickPurchase($user, 10, 100, null, $tenDaysAgo);

        $this->actingAs($user)->post('/purchase/payments', [
            'party_id' => $this->supplier->id, 'account_id' => $this->acc['1101'],
            'payment_date' => Carbon::now()->toDateString(), 'amount' => 1000, 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();

        $report = $this->actingAs($user)->get('/reports/aged-payables?as_of='.Carbon::now()->subDay()->toDateString())
            ->viewData('page')['props']['report'];

        $this->assertEqualsWithDelta(1000, $report['totals']['total'], 0.01, 'bill owed on that date is missing from the as-of report');
    }

    // ================================================================== Quick purchase

    /**
     * BUG: "Poora" on Nai Khareed fills total.toFixed(2). For 12.5 kg @ 333.33 the bill
     * is 4166.625 and the form sends 4166.63; the controller ties min(paid,
     * round(balanceDue,2)) = 4166.63 to a bill that only owes 4166.625, PaymentService
     * refuses it ("sirf 4,166.63 baqi hai, aap 4,166.63 laga rahe hain"), the cash is
     * NOT recorded, and the draft Payment row is left behind (catch never deletes it).
     * Expected: bill fully paid, 1 posted payment. Actual: payment fails, draft left.
     */
    public function test_quick_purchase_paid_in_full_with_half_paisa_total_records_the_payment(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->post('/purchase/quick', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 12.5, 'rate' => 333.33]],
            'amount_paid' => '4166.63', // what the "Poora" button puts in
            'account_id' => $this->acc['1101'],
        ]);

        $facts = [
            'flash_error' => session('error'),
            'draft_payments_left' => Payment::where('status', 'draft')->count(),
            'posted_payments' => Payment::where('status', 'posted')->count(),
            'bill_baqi' => PurchaseBill::firstOrFail()->balanceDue(),
        ];
        $this->assertSame(
            ['flash_error' => null, 'draft_payments_left' => 0, 'posted_payments' => 1, 'bill_baqi' => 0.0],
            $facts,
        );
    }

    /**
     * Same root cause on Paisa Diya: the bill table shows Baqi "4,166.63" (2 dp);
     * typing exactly that into the bill's box is refused by PaymentService
     * (EPSILON 0.0001 against a 4-dp balance).
     */
    public function test_paisa_diya_accepts_the_baqi_shown_on_screen(): void
    {
        $user = $this->owner();
        $bill = $this->quickPurchase($user, 12.5, 333.33); // 4166.625 on credit

        $this->actingAs($user)->post('/purchase/payments', [
            'party_id' => $this->supplier->id, 'account_id' => $this->acc['1101'],
            'payment_date' => Carbon::now()->toDateString(), 'amount' => '4166.63', 'auto_allocate' => false,
            'allocations' => [['id' => $bill->id, 'amount' => 4166.63]],
        ])->assertSessionHasNoErrors();
    }

    // ================================================================== Cancels

    /**
     * BUG (low, FIFO only): cancelling a maal-aamad of a FIFO item takes the goods out of
     * the OLDEST layer, then spreads the price gap over all remaining layers, so the
     * old stock's unit cost is rewritten (100 → 80) and the next sales get wrong COGS.
     * Opening 50 @ 100 (FIFO), receive 10 @ 200, cancel → remaining layers should be
     * exactly the original 50 @ 100.
     */
    public function test_cancelling_a_fifo_receipt_leaves_the_old_layers_untouched(): void
    {
        $user = $this->owner();
        $this->item->update(['valuation_method' => 'fifo']);
        // Rebuild opening as FIFO layers.
        DB::table('stock_balances')->where('item_id', $this->item->id)->delete();
        DB::table('stock_ledger_entries')->where('item_id', $this->item->id)->delete();
        app(TenantManager::class)->set($this->company);
        app(InventoryService::class)->receive($this->item->fresh(), $this->warehouse, 50, 100);
        app(TenantManager::class)->forget();

        $grn = $this->receive($user, 10, 200);
        $this->actingAs($user)->post("/purchase/receipts/{$grn->id}/cancel")->assertSessionHas('success');

        $this->assertEqualsWithDelta(5000, $this->stockValue(), 0.01);
        $rates = DB::table('stock_fifo_layers')->where('item_id', $this->item->id)->where('remaining_qty', '>', 0)->pluck('rate')->map(fn ($r) => (float) $r)->all();
        $this->assertSame([100.0], array_values(array_unique($rates)), 'FIFO layer rates rewritten: '.json_encode($rates));
    }

    /**
     * BUG (cash book): an ADVANCE paid weeks before a bill is auto-applied to that bill
     * by AdvanceApplier; BillPayments then calls it this bill's "own" payment
     * (only_this_bill), and the cancel dialog offers "Adaigi PAY-… bhi wapas karein"
     * TICKED by default. Cancelling the bill with the dialog's defaults reverses the
     * advance: Cash shows the money back though the supplier still holds it.
     * Expected: the earlier advance stays posted (freed back to an advance).
     */
    public function test_cancelling_a_bill_does_not_undo_an_earlier_advance_by_default(): void
    {
        $user = $this->owner();
        $this->actingAs($user)->post('/purchase/payments', [
            'party_id' => $this->supplier->id, 'account_id' => $this->acc['1101'],
            'payment_date' => Carbon::now()->toDateString(), 'amount' => 1000, 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();
        $advance = Payment::firstOrFail();

        $bill = $this->quickPurchase($user, 10, 100); // advance pays it automatically
        $this->assertEqualsWithDelta(1000, (float) $bill->fresh()->amount_paid, 0.01);

        // What bills/show.tsx sends with the dialog untouched (both boxes ticked).
        $own = $this->actingAs($user)->get("/purchase/bills/{$bill->id}")->viewData('page')['props']['bill']['payments'];
        $this->actingAs($user)->post("/purchase/bills/{$bill->id}/cancel", ['cancel_receipt' => true, 'undo_payments' => true])
            ->assertSessionHas('success');

        $this->assertSame('posted', $advance->fresh()->status, 'the earlier advance was reversed; dialog listed it as own payment: '.json_encode($own));
        $this->assertEqualsWithDelta(-1000, $this->gl('1101'), 0.01, 'cash shows the advance as returned');
    }

    // ================================================================== Money out / Khata agreement

    /**
     * BUG: goods sent back on a bill that was ALREADY PAID leave a credit with the
     * supplier, but that credit never reaches the next bill. After paying the Khata in
     * full ("Poora baqi"), the next bill still shows Baqi 300 in the bills list, Paisa
     * Diya's bill table and Aged Payables — while the Khata (and Udhaar) say 0.
     * Expected: Aged Payables total == supplier Khata (0). Actual: 300.
     */
    public function test_aged_payables_agrees_with_the_khata_after_a_return_on_a_paid_bill(): void
    {
        $user = $this->owner();
        $b1 = $this->quickPurchase($user, 10, 100, 1000); // paid in full
        $this->actingAs($user)->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id, 'purchase_bill_id' => $b1->id, 'warehouse_id' => $this->warehouse->id,
            'return_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'purchase_bill_line_id' => $b1->lines()->first()->id, 'quantity' => 3]],
        ])->assertSessionHasNoErrors();
        $this->quickPurchase($user, 10, 100); // B2 on credit — Khata now 700

        // Owner pays "Poora baqi" (the Khata figure) on Paisa Diya, untouched table.
        $this->actingAs($user)->post('/purchase/payments', [
            'party_id' => $this->supplier->id, 'account_id' => $this->acc['1101'],
            'payment_date' => Carbon::now()->toDateString(), 'amount' => $this->khata($this->supplier), 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0, $this->khata($this->supplier), 0.01);
        $report = $this->actingAs($user)->get('/reports/aged-payables')->viewData('page')['props']['report'];
        $this->assertEqualsWithDelta(0, $report['totals']['total'], 0.01, 'Aged Payables shows money owed that the Khata says is paid');
    }

    /**
     * Same gap for a return made "Bina bill ke" (allowed on the form): the Khata drops,
     * no bill's Baqi does, so Aged Payables / Paisa Diya's bill table overstate the debt.
     */
    public function test_aged_payables_agrees_with_the_khata_after_a_return_without_a_bill(): void
    {
        $user = $this->owner();
        $this->quickPurchase($user, 10, 100); // owe 1000
        $this->actingAs($user)->post('/purchase/returns', [
            'supplier_id' => $this->supplier->id, 'purchase_bill_id' => '', 'warehouse_id' => $this->warehouse->id,
            'return_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'purchase_bill_line_id' => null, 'quantity' => 4]],
        ])->assertSessionHasNoErrors();

        $report = $this->actingAs($user)->get('/reports/aged-payables')->viewData('page')['props']['report'];
        $this->assertEqualsWithDelta($this->khata($this->supplier), $report['totals']['total'], 0.01, 'Khata '.$this->khata($this->supplier).' vs aged '.$report['totals']['total']);
    }
}
