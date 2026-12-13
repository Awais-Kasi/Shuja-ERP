<?php

namespace Tests\Feature;

use App\Companies\CompanyProvisioner;
use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\Bom;
use App\Models\Company;
use App\Models\ConsignmentDispatch;
use App\Models\ConsignmentExpense;
use App\Models\ConsignmentSettlement;
use App\Models\ConsignmentTrip;
use App\Models\Customer;
use App\Models\Item;
use App\Models\SalesInvoice;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use App\Models\StockFifoLayer;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for the stock, production and consignment audit (2026-12-13).
 *
 * A realistic company is stood up exactly like a real sign-up (CompanyProvisioner: full
 * chart of accounts, Owner role with every permission). Godowns and maal are then created
 * through the same HTTP endpoints the React screens call, and every feature is "used" the
 * way the owner would use it.
 *
 * Each "Was:" docblock records the bug the test used to expose; the test asserts the
 * fixed behaviour.
 */
class InventoryAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    private Warehouse $main;

    private Warehouse $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->company = app(CompanyProvisioner::class)->provision([
            'name' => 'Makran Industries', 'code' => 'MAK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7,
        ], $this->owner);
        $this->owner->refresh();

        $this->main = $this->makeGodown('MAIN', 'Main Godown');
        $this->shop = $this->makeGodown('SHOP', 'Dukaan');
    }

    // ================================================================ multi-company / validation

    /**
     * Was: StockTransferController::store never checks that the godowns / maal belong to the
     * company (no `exists` rule at all). A foreign or non-existent godown id gives a 500, and the
     * foreign one leaves a draft transfer behind that breaks the Transfers list for good
     * (`$t->toWarehouse->code` on null).
     */
    public function test_transfer_to_a_godown_of_another_business_is_rejected_and_the_list_still_opens(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $other = Company::create(['name' => 'Rival', 'code' => 'RIV', 'base_currency' => 'PKR']);
        $foreign = Warehouse::create(['company_id' => $other->id, 'code' => 'X', 'name' => 'Rival godown']);

        $this->actingAs($this->owner)->from('/inventory/transfers/create')->post('/inventory/transfers', [
            'transfer_date' => now()->toDateString(), 'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $foreign->id,
            'lines' => [['item_id' => $bag->id, 'quantity' => 10]],
        ])->assertRedirect('/inventory/transfers/create')->assertSessionHasErrors('to_warehouse_id');

        $this->actingAs($this->owner)->from('/inventory/transfers/create')->post('/inventory/transfers', [
            'transfer_date' => now()->toDateString(), 'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => 999999,
            'lines' => [['item_id' => $bag->id, 'quantity' => 10]],
        ])->assertRedirect('/inventory/transfers/create')->assertSessionHasErrors('to_warehouse_id');

        $this->assertSame(0, StockTransfer::acrossCompanies()->count());
        $this->actingAs($this->owner)->get('/inventory/transfers')->assertOk();
    }

    /**
     * Was: BomController::store does not validate item_id / lines.*.component_item_id against the
     * company. A foreign output item is saved, and from then on the BOM list (`$b->item->code`)
     * returns 500 for the whole company.
     */
    public function test_bom_with_maal_of_another_business_is_rejected_and_the_bom_list_still_opens(): void
    {
        $granule = $this->makeItem('GRN', 'Granule', 'raw_material');
        $other = Company::create(['name' => 'Rival', 'code' => 'RIV', 'base_currency' => 'PKR']);
        $foreignItem = Item::create(['company_id' => $other->id, 'code' => 'FX', 'name' => 'Rival maal']);

        $this->actingAs($this->owner)->post('/manufacturing/boms', [
            'code' => 'B1', 'name' => 'Shopper nuskha', 'item_id' => $foreignItem->id, 'output_qty' => 1,
            'lines' => [['component_item_id' => $granule->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('item_id');

        $this->assertSame(0, Bom::acrossCompanies()->count());
        $this->actingAs($this->owner)->get('/manufacturing/boms')->assertOk();
    }

    /**
     * Was: WorkOrderController::store does not validate source/target_warehouse_id against the
     * company. A foreign godown is saved; the work order page then 500s, and "Maal Istemaal
     * Karein" 500s (TypeError: issue() gets a null Warehouse).
     */
    public function test_work_order_with_godown_of_another_business_is_rejected(): void
    {
        $granule = $this->makeItem('GRN', 'Granule', 'raw_material');
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $bom = $this->makeBom($bag, [[$granule, 1]]);
        $other = Company::create(['name' => 'Rival', 'code' => 'RIV', 'base_currency' => 'PKR']);
        $foreignWh = Warehouse::create(['company_id' => $other->id, 'code' => 'X', 'name' => 'Rival godown']);

        $this->actingAs($this->owner)->post('/manufacturing/work-orders', [
            'bom_id' => $bom->id, 'quantity' => 5, 'source_warehouse_id' => $foreignWh->id, 'target_warehouse_id' => $this->main->id,
            'order_date' => now()->toDateString(),
        ])->assertSessionHasErrors('source_warehouse_id');

        $this->assertSame(0, WorkOrder::acrossCompanies()->count());
    }

    /**
     * Was: ConsignmentSettlementController::store does not validate lines.*.item_id against the
     * company; a foreign item id gives a 500 (null item in the service) and leaves a draft.
     */
    public function test_settlement_line_with_maal_of_another_business_is_rejected(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $d = $this->dispatchTo($con, $bag, 10);
        $other = Company::create(['name' => 'Rival', 'code' => 'RIV', 'base_currency' => 'PKR']);
        $foreignItem = Item::create(['company_id' => $other->id, 'code' => 'FX', 'name' => 'Rival maal']);

        $this->actingAs($this->owner)->post('/consignment/settlements', [
            'consignment_dispatch_id' => $d->id, 'consignment_warehouse_id' => $con->id,
            'settlement_date' => now()->toDateString(),
            'lines' => [['item_id' => $foreignItem->id, 'sold_qty' => 2, 'rate' => 80]],
        ])->assertSessionHasErrors();

        $this->assertSame(0, ConsignmentSettlement::acrossCompanies()->count());
    }

    // ================================================================ production

    /**
     * Was: ProductionService::issueMaterials always posts "Dr WIP <material cost>" plus credits
     * only for accounts with cost > 0.005. When every component has zero cost (the owner put
     * opening stock in through Stock Durusti and left the optional Rate blank) the journal has
     * ONE line and PostingEngine refuses: "Voucher mein kam az kam do lines honi chahiye." The
     * work order is stuck in draft forever.
     */
    public function test_production_with_zero_cost_components_can_still_issue_materials(): void
    {
        $granule = $this->makeItem('GRN', 'Granule', 'raw_material');
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($granule, $this->main, 100, null); // rate left blank on the form
        $bom = $this->makeBom($bag, [[$granule, 2]]);
        $this->actingAs($this->owner)->post('/manufacturing/work-orders', [
            'bom_id' => $bom->id, 'quantity' => 5, 'source_warehouse_id' => $this->main->id, 'target_warehouse_id' => $this->main->id,
            'order_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::acrossCompanies()->firstOrFail();

        $this->actingAs($this->owner)->post("/manufacturing/work-orders/{$wo->id}/issue")->assertSessionHasNoErrors();

        $this->assertSame('in_progress', $wo->fresh()->status);
        $this->assertSame(['qty' => 90.0, 'value' => 0.0], $this->bal($granule, $this->main));
    }

    // ================================================================ stock durusti cancel

    /**
     * Was: StockAdjustmentService::cancel undoes the lines in their ORIGINAL order. A durusti
     * that adds 10 and then removes 3 of the same maal (net +7) cannot be cancelled: the cancel
     * tries to take the 10 out first while only 7 are on hand ("…sirf 7 hai, aap 10 nikal rahe
     * hain"). Undo must run the lines in reverse order (or net them per item+godown).
     */
    public function test_stock_durusti_with_plus_and_minus_of_the_same_maal_can_be_cancelled(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->actingAs($this->owner)->post('/inventory/adjustments', [
            'adjustment_date' => now()->toDateString(), 'reason' => 'count', 'offset_account_id' => $this->acc('5500'),
            'lines' => [
                ['item_id' => $bag->id, 'warehouse_id' => $this->main->id, 'quantity' => 10, 'rate' => 50],
                ['item_id' => $bag->id, 'warehouse_id' => $this->main->id, 'quantity' => -3],
            ],
        ])->assertSessionHasNoErrors();
        $adj = StockAdjustment::acrossCompanies()->firstOrFail();
        $this->assertSame(['qty' => 7.0, 'value' => 350.0], $this->bal($bag, $this->main));

        $this->actingAs($this->owner)->post("/inventory/adjustments/{$adj->id}/cancel")->assertSessionMissing('error');

        $this->assertSame('cancelled', $adj->fresh()->status);
        $this->assertSame(['qty' => 0.0, 'value' => 0.0], $this->bal($bag, $this->main));
        $this->assertSame(0.0, $this->gl(['1123']));
        $this->assertSame(0.0, $this->gl(['5500']));
    }

    // ================================================================ consignment

    /**
     * Was: zero-cost stock cannot be sent on consignment. ConsignmentDispatchService::post builds
     * no ledger lines when the cost is 0 and PostingEngine refuses ("Voucher mein kam az kam do
     * lines honi chahiye."). Same root cause as the production bug: a zero-value movement should
     * skip the journal (as StockAdjustmentService does with `count($lines) >= 2`).
     */
    public function test_zero_cost_stock_can_be_sent_on_consignment(): void
    {
        $roll = $this->makeItem('ROLL', 'Roll');
        $this->opening($roll, $this->main, 10, null); // rate left blank
        $con = $this->configuredConsignmentGodown();

        $this->actingAs($this->owner)->post('/consignment/dispatches', [
            'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $con->id, 'dispatch_date' => now()->toDateString(),
            'agent_customer_id' => $this->agent()->id,
            'lines' => [['item_id' => $roll->id, 'quantity' => 5]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['qty' => 5.0, 'value' => 0.0], $this->bal($roll, $con));
    }

    /**
     * Was: ConsignmentSettlementController::store catches ConsignmentException|PostingException
     * but NOT InventoryException. When the consignment godown holds less than the dispatch's
     * "remaining" (e.g. some bags were moved out with an ordinary Maal Transfer — that screen
     * offers consignment godowns too) the settlement 500s and leaves a numberless draft behind.
     */
    public function test_settlement_when_the_consignment_godown_is_short_shows_an_error_not_a_500(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $agent = Customer::create(['company_id' => $this->company->id, 'code' => 'AG', 'name' => 'Agent Akram']);
        $d = $this->dispatchTo($con, $bag, 10, false, $agent->id);
        $this->actingAs($this->owner)->post('/inventory/transfers', [
            'transfer_date' => now()->toDateString(), 'from_warehouse_id' => $con->id, 'to_warehouse_id' => $this->main->id,
            'lines' => [['item_id' => $bag->id, 'quantity' => 6]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->from("/consignment/settlements/create?dispatch_id={$d->id}")->post('/consignment/settlements', [
            'consignment_dispatch_id' => $d->id, 'consignment_warehouse_id' => $con->id, 'agent_customer_id' => $agent->id,
            'settlement_date' => now()->toDateString(),
            'lines' => [['consignment_dispatch_line_id' => $d->lines()->first()->id, 'item_id' => $bag->id, 'sold_qty' => 8, 'rate' => 80]],
        ])->assertRedirect("/consignment/settlements/create?dispatch_id={$d->id}")->assertSessionHasErrors('posting');

        $this->assertSame(0, ConsignmentSettlement::acrossCompanies()->count());
    }

    /**
     * Was: after a consignment expense is reversed, the dispatch page says can_reverse = true
     * (show() only looks at POSTED expenses) but ConsignmentDispatchService::reverse() refuses
     * on ANY expense row (`$dispatch->expenses()->exists()`), with an English "not yet
     * supported" message. The owner is shown an undo button that can never work.
     */
    public function test_dispatch_reverse_works_after_its_expense_was_reversed(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $d = $this->dispatchTo($con, $bag, 10);
        $this->actingAs($this->owner)->post('/consignment/expenses', [
            'consignment_dispatch_id' => $d->id, 'warehouse_id' => $con->id, 'credit_account_id' => $this->acc('1101'),
            'expense_date' => now()->toDateString(), 'allocation_basis' => 'value',
            'lines' => [['expense_type' => 'freight', 'amount' => 1000, 'capitalise' => true]],
        ])->assertSessionHasNoErrors();
        $expense = ConsignmentExpense::acrossCompanies()->firstOrFail();
        $this->actingAs($this->owner)->post("/consignment/expenses/{$expense->id}/reverse")->assertSessionHasNoErrors();

        $props = $this->actingAs($this->owner)->get("/consignment/dispatches/{$d->id}")->viewData('page')['props'];
        $this->assertTrue($props['dispatch']['can_reverse']); // the page offers the undo…

        $this->actingAs($this->owner)->post("/consignment/dispatches/{$d->id}/reverse")->assertSessionHasNoErrors(); // …so it must work
        $this->assertSame('reversed', $d->fresh()->status);
        $this->assertSame(['qty' => 100.0, 'value' => 5000.0], $this->bal($bag, $this->main));
    }

    /**
     * Was: consignment stock is pooled per (item, godown), but ConsignmentExpenseService::reverse
     * only guards against settlements of ITS OWN dispatch. Two dispatches to the same agent
     * godown (10 + 10 bags @50); freight 1,000 capitalised on dispatch 2 spreads over all 20
     * bags; dispatch 1's settlement sells 10 bags carrying 500 of that freight into COGS; then
     * reversing the expense pulls the full 1,000 off the 10 bags left → they sit at value 0
     * (should be 500) and COGS keeps 500 of freight that was "reversed". The reversal must be
     * refused (or only remove what is still on hand).
     */
    public function test_consignment_expense_reversal_does_not_wipe_out_stock_value_of_a_shared_godown(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $agent = Customer::create(['company_id' => $this->company->id, 'code' => 'AG', 'name' => 'Agent Akram']);
        $d1 = $this->dispatchTo($con, $bag, 10, false, $agent->id);
        $d2 = $this->dispatchTo($con, $bag, 10, false, $agent->id);
        $this->actingAs($this->owner)->post('/consignment/expenses', [
            'consignment_dispatch_id' => $d2->id, 'warehouse_id' => $con->id, 'credit_account_id' => $this->acc('1101'),
            'expense_date' => now()->toDateString(), 'allocation_basis' => 'value',
            'lines' => [['expense_type' => 'freight', 'amount' => 1000, 'capitalise' => true]],
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post('/consignment/settlements', [
            'consignment_dispatch_id' => $d1->id, 'consignment_warehouse_id' => $con->id, 'agent_customer_id' => $agent->id,
            'settlement_date' => now()->toDateString(),
            'lines' => [['consignment_dispatch_line_id' => $d1->lines()->first()->id, 'item_id' => $bag->id, 'sold_qty' => 10, 'rate' => 120]],
        ])->assertSessionHasNoErrors();
        $expense = ConsignmentExpense::acrossCompanies()->firstOrFail();

        $this->actingAs($this->owner)->post("/consignment/expenses/{$expense->id}/reverse");

        $left = $this->bal($bag, $con);
        $this->assertSame(10.0, $left['qty']);
        $this->assertTrue(
            $expense->fresh()->status === 'posted' || abs($left['value'] - 500.0) < 0.01,
            "Expense reversed and the 10 bags still at the agent are now valued at {$left['value']} (should be 500)",
        );
    }

    /**
     * Was: once a dispatch's only settlement has been reversed (dispatch back to 'posted', nothing
     * drawn down) the dispatch can never be reversed: both show() and reverse() test
     * `$dispatch->settlements()->exists()`, which counts the REVERSED settlement. The undo chain
     * "reverse settlement → reverse dispatch" is a dead end.
     */
    public function test_dispatch_can_be_reversed_after_its_only_settlement_was_reversed(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $agent = Customer::create(['company_id' => $this->company->id, 'code' => 'AG', 'name' => 'Agent Akram']);
        $d = $this->dispatchTo($con, $bag, 10, false, $agent->id);
        $this->actingAs($this->owner)->post('/consignment/settlements', [
            'consignment_dispatch_id' => $d->id, 'consignment_warehouse_id' => $con->id, 'agent_customer_id' => $agent->id,
            'settlement_date' => now()->toDateString(),
            'lines' => [['consignment_dispatch_line_id' => $d->lines()->first()->id, 'item_id' => $bag->id, 'sold_qty' => 4, 'rate' => 80]],
        ])->assertSessionHasNoErrors();
        $s = ConsignmentSettlement::acrossCompanies()->firstOrFail();
        $this->actingAs($this->owner)->post("/consignment/settlements/{$s->id}/reverse")->assertSessionHasNoErrors();
        $this->assertSame('posted', $d->fresh()->status);

        $this->actingAs($this->owner)->post("/consignment/dispatches/{$d->id}/reverse")->assertSessionHasNoErrors();

        $this->assertSame('reversed', $d->fresh()->status);
        $this->assertSame(['qty' => 100.0, 'value' => 5000.0], $this->bal($bag, $this->main));
    }

    /**
     * Was: a consignment godown made on the Godown screen never gets an inventory account
     * override (WarehouseController::store can't set inventory_account_id; only ConsignmentSeeder
     * does). Consignment stock therefore stays booked in 1123 Finished Goods, 1124 "Inventory on
     * Consignment" is never used, and the Consignment Stock page always shows the red
     * "Maal ka khaata GL se nahi milta" (stock 500 vs GL 1124+1140 = 0).
     */
    public function test_consignment_godown_made_on_the_godown_screen_reconciles_with_the_ledger(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->makeGodown('KHI', 'Karachi agent', 'consignment');
        $this->dispatchTo($con, $bag, 10);

        $props = $this->actingAs($this->owner)->get('/consignment/stock')->viewData('page')['props'];

        $this->assertSame(500.0, (float) $props['stockValue']);
        $this->assertSame(500.0, (float) $props['glValue']);
        $this->assertTrue($props['reconciled']);
    }

    /**
     * Was: a "via transit" dispatch books the goods to GL 1140 Goods-in-Transit but puts them in no
     * godown, while ConsignmentReportController::stock sums GL 1124+1140 against stock in
     * consignment/transit godowns only. Every in-transit dispatch makes the page go red
     * (stock 500 vs GL 750 here), even with a correctly configured 1124 godown.
     */
    public function test_in_transit_dispatch_keeps_the_consignment_stock_page_reconciled(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $this->dispatchTo($con, $bag, 10);
        $this->dispatchTo($con, $bag, 5, true); // on the truck

        $props = $this->actingAs($this->owner)->get('/consignment/stock')->viewData('page')['props'];

        $this->assertEqualsWithDelta((float) $props['glValue'], (float) $props['stockValue'], 0.01);
        $this->assertTrue($props['reconciled']);
    }

    /**
     * Was: StockTransferService posts no journal ("no GL entry is required when both warehouses
     * share an inventory account") but godowns can carry their own inventory account (consignment
     * → 1124 via AccountResolver). Moving 4 bags out of the consignment godown with Maal Transfer
     * moves the stock but leaves their 200 on GL 1124 — the 1124 balance (500) no longer matches
     * the consignment stock (300). Same gap in StockAdjustmentService, ProductionService (they use
     * $item->inventory_account_id, ignoring the godown override).
     */
    public function test_transfer_out_of_a_consignment_godown_moves_the_ledger_too(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $this->dispatchTo($con, $bag, 10);

        $this->actingAs($this->owner)->post('/inventory/transfers', [
            'transfer_date' => now()->toDateString(), 'from_warehouse_id' => $con->id, 'to_warehouse_id' => $this->main->id,
            'lines' => [['item_id' => $bag->id, 'quantity' => 4]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(300.0, $this->bal($bag, $con)['value']);
        $this->assertSame(300.0, $this->gl(['1124']));
        $this->assertSame($this->bal($bag, $this->main)['value'], $this->gl(['1123']));
    }

    /**
     * Was: SalesInvoiceService / SalesReturnService booked stock on the maal's own account (1123)
     * even when the godown carries its own (agent godown → 1124), so a bill straight from the
     * agent's godown left 1124 high and 1123 negative. Sale, return and cancel now follow the
     * godown's khata, like transfers and durusti do.
     */
    public function test_a_sale_and_return_straight_from_an_agent_godown_keep_its_khata_matched(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $this->dispatchTo($con, $bag, 10);
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C-9', 'name' => 'Agent gahak']);

        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $customer->id, 'warehouse_id' => $con->id, 'invoice_date' => now()->toDateString(),
            'lines' => [['item_id' => $bag->id, 'quantity' => 4, 'rate' => 80]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(300.0, $this->bal($bag, $con)['value']);
        $this->assertSame(300.0, $this->gl(['1124']));
        $this->assertSame($this->bal($bag, $this->main)['value'], $this->gl(['1123']));

        $invoice = SalesInvoice::acrossCompanies()->latest('id')->firstOrFail();
        $this->actingAs($this->owner)->post("/sales/invoices/{$invoice->id}/cancel")->assertSessionHasNoErrors();

        $this->assertSame(500.0, $this->bal($bag, $con)['value']);
        $this->assertSame(500.0, $this->gl(['1124']));
        $this->assertSame($this->bal($bag, $this->main)['value'], $this->gl(['1123']));
    }

    /**
     * Was: ConsignmentTripService capitalises every leg cost with addLandedCost() onto the WHOLE
     * (item, godown) balance, not onto the trip's batch. With 900 bags already in Main Godown,
     * 900/1000 of this trip's 1,000 freight lands on the old bags. The trip is then settled at
     * pooled WAC: COGS 1,100 instead of 2,000, so the trip "profit" is 1,900 instead of 1,000,
     * and the old bags are over-valued by 900. (Trip show even displays total_cost 2,000.)
     */
    public function test_trip_profit_counts_only_this_batchs_landed_cost(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 900, 10);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'code' => 'S1', 'name' => 'Poly Traders']);
        $buyer = Customer::create(['company_id' => $this->company->id, 'code' => 'C1', 'name' => 'Buyer']);
        $this->actingAs($this->owner)->post('/consignment/trips', [
            'source' => 'purchase', 'item_id' => $bag->id, 'warehouse_id' => $this->main->id, 'supplier_id' => $supplier->id,
            'quantity' => 100, 'goods_rate' => 10, 'trip_date' => now()->toDateString(),
            'steps' => [['type' => 'freight', 'basis' => 'flat', 'rate' => 1000]],
        ])->assertSessionHasNoErrors();
        $trip = ConsignmentTrip::acrossCompanies()->firstOrFail();
        $this->actingAs($this->owner)->post("/consignment/trips/{$trip->id}/post")->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post("/consignment/trips/{$trip->id}/settle", [
            'settlement_date' => now()->toDateString(),
            'lines' => [['customer_id' => $buyer->id, 'quantity' => 100, 'amount' => 3000]],
        ])->assertSessionHasNoErrors();

        $trip->refresh();
        $this->assertSame(2000.0, (float) $trip->total_cost);
        $this->assertSame(2000.0, (float) $trip->cogs_total);
        $this->assertSame(1000.0, (float) $trip->profit);
        $this->assertSame(['qty' => 900.0, 'value' => 9000.0], $this->bal($bag, $this->main));
    }

    /**
     * Was: a "purchase" trip may be saved without a supplier (supplier_id nullable). Posting it
     * credits 2110 Accounts Payable with NO party — a payable that appears in no supplier khata
     * and can never be paid off against a supplier.
     */
    public function test_purchase_trip_payable_always_belongs_to_a_supplier(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->actingAs($this->owner)->post('/consignment/trips', [
            'source' => 'purchase', 'item_id' => $bag->id, 'warehouse_id' => $this->shop->id,
            'quantity' => 100, 'goods_rate' => 10, 'trip_date' => now()->toDateString(),
        ]);
        $trip = ConsignmentTrip::acrossCompanies()->first();
        if ($trip) {
            $this->actingAs($this->owner)->post("/consignment/trips/{$trip->id}/post");
        }

        $orphanPayable = DB::table('journal_lines')->where('account_id', $this->acc('2110'))->whereNull('party_id')->count();
        $this->assertSame(0, $orphanPayable, 'Accounts Payable was credited without a supplier');
    }

    // ================================================================ rounding

    /**
     * Was (low): StockAdjustmentService::post drops an inventory-account line whose net is under
     * 0.005 but still puts the full amount on the offset account. With two maal on different
     * inventory accounts (1121 raw + 1123 finished) and one tiny line (0.001 kg @ 4 = 0.004) the
     * journal is unbalanced and the owner sees the self-contradictory
     * "Voucher barabar nahi: Debit 10.00 aur Credit 10.00 ek jaise hone chahiye."
     * (ProductionService::issueMaterials has the same 0.005 filter on credits but not on the WIP debit.)
     */
    public function test_stock_durusti_with_a_tiny_line_on_a_second_account_still_posts(): void
    {
        $granule = $this->makeItem('GRN', 'Granule', 'raw_material');
        $ink = $this->makeItem('INK', 'Printing ink');
        $this->actingAs($this->owner)->post('/inventory/adjustments', [
            'adjustment_date' => now()->toDateString(), 'reason' => 'count', 'offset_account_id' => $this->acc('5500'),
            'lines' => [
                ['item_id' => $granule->id, 'warehouse_id' => $this->main->id, 'quantity' => 1, 'rate' => 10],
                ['item_id' => $ink->id, 'warehouse_id' => $this->main->id, 'quantity' => 0.001, 'rate' => 4],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('posted', StockAdjustment::acrossCompanies()->firstOrFail()->status);
    }

    // ================================================================ follow-up fixes

    /**
     * Cancelling a FIFO receipt (Stock Durusti cancel / goods-receipt cancel, both via
     * InventoryService::issueAtCost) must take back the receipt's OWN layer. It used to eat
     * the oldest layer and re-price the rest: 50@100 + 10@200, cancel the 10 → layers 80/180
     * instead of an untouched 50@100.
     */
    public function test_cancelling_a_fifo_stock_durusti_takes_back_its_own_layer(): void
    {
        $bag = $this->makeItem('FIF', 'Fifo bori', 'finished_good', ['valuation_method' => 'fifo']);
        $this->opening($bag, $this->main, 50, 100);
        $this->actingAs($this->owner)->post('/inventory/adjustments', [
            'adjustment_date' => now()->toDateString(), 'reason' => 'count', 'offset_account_id' => $this->acc('5500'),
            'lines' => [['item_id' => $bag->id, 'warehouse_id' => $this->main->id, 'quantity' => 10, 'rate' => 200]],
        ])->assertSessionHasNoErrors();
        $receipt = StockAdjustment::acrossCompanies()->latest('id')->firstOrFail();

        $this->actingAs($this->owner)->post("/inventory/adjustments/{$receipt->id}/cancel")->assertSessionHasNoErrors();

        $this->assertSame(['qty' => 50.0, 'value' => 5000.0], $this->bal($bag, $this->main));
        $open = StockFifoLayer::acrossCompanies()->where('item_id', $bag->id)->where('remaining_qty', '>', 0)->get();
        $this->assertCount(1, $open);
        $this->assertEqualsWithDelta(50, (float) $open[0]->remaining_qty, 0.0001);
        $this->assertEqualsWithDelta(100, (float) $open[0]->rate, 0.0001);
    }

    /** The same, found by the document's own stock entries (how a goods-receipt cancel calls it). */
    public function test_issue_at_cost_for_fifo_consumes_the_layer_of_its_own_source(): void
    {
        $bag = $this->makeItem('FIF', 'Fifo bori', 'finished_good', ['valuation_method' => 'fifo']);
        $this->opening($bag, $this->main, 50, 100);
        $this->opening($bag, $this->main, 10, 200);
        $receipt = StockAdjustment::acrossCompanies()->latest('id')->firstOrFail();

        app(TenantManager::class)->set($this->company);
        $out = app(InventoryService::class)->issueAtCost($bag->fresh(), $this->main->fresh(), 10, 2000, [
            'posting_date' => now()->toDateString(), 'entry_type' => 'issue', 'source' => $receipt,
        ]);

        $this->assertEqualsWithDelta(2000, $out['value'], 0.0001);
        $this->assertCount(1, $out['entries']); // no price-gap correction was needed
        $this->assertSame(['qty' => 50.0, 'value' => 5000.0], $this->bal($bag, $this->main));
        $this->assertEqualsWithDelta(50, (float) StockFifoLayer::acrossCompanies()->where('item_id', $bag->id)->where('rate', 100)->value('remaining_qty'), 0.0001);
    }

    /** Stock Durusti: a plus line with Rate left blank comes in at the maal's current average. */
    public function test_stock_durusti_plus_line_with_blank_rate_uses_the_current_average(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 10, 50);
        $this->actingAs($this->owner)->post('/inventory/adjustments', [
            'adjustment_date' => now()->toDateString(), 'reason' => 'count', 'offset_account_id' => $this->acc('5500'),
            'lines' => [
                ['item_id' => $bag->id, 'warehouse_id' => $this->main->id, 'quantity' => 5, 'rate' => null],  // godown average
                ['item_id' => $bag->id, 'warehouse_id' => $this->shop->id, 'quantity' => 2, 'rate' => null],  // none in Dukaan: maal-wide average
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['qty' => 15.0, 'value' => 750.0], $this->bal($bag, $this->main));
        $this->assertSame(['qty' => 2.0, 'value' => 100.0], $this->bal($bag, $this->shop));

        // No stock anywhere yet: falls back to the maal's standard cost.
        $ink = $this->makeItem('INK', 'Printing ink', 'finished_good', ['standard_cost' => 30]);
        $this->opening($ink, $this->main, 4, null);
        $this->assertSame(['qty' => 4.0, 'value' => 120.0], $this->bal($ink, $this->main));
    }

    /** Production is booked on the day it is completed, not on the work order's date. */
    public function test_production_completion_posts_on_the_completion_date(): void
    {
        $granule = $this->makeItem('GRN', 'Granule', 'raw_material');
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($granule, $this->main, 100, 10);
        $bom = $this->makeBom($bag, [[$granule, 2]]);
        // Same month either way, so the period is open.
        $orderDate = now()->day > 1 ? now()->subDay()->toDateString() : now()->addDay()->toDateString();
        $this->actingAs($this->owner)->post('/manufacturing/work-orders', [
            'bom_id' => $bom->id, 'quantity' => 5, 'source_warehouse_id' => $this->main->id, 'target_warehouse_id' => $this->main->id,
            'order_date' => $orderDate,
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::acrossCompanies()->firstOrFail();

        $this->actingAs($this->owner)->post("/manufacturing/work-orders/{$wo->id}/issue")->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post("/manufacturing/work-orders/{$wo->id}/complete", ['overhead' => 0])->assertSessionHasNoErrors();

        $wo->refresh();
        $this->assertSame('completed', $wo->status);
        $this->assertNotNull($wo->completion_journal_id);
        $entryDate = (string) DB::table('journals')->where('id', $wo->completion_journal_id)->value('entry_date');
        $this->assertSame(now()->toDateString(), substr($entryDate, 0, 10));
        $this->assertSame(['qty' => 5.0, 'value' => 100.0], $this->bal($bag, $this->main));
    }

    /** A settlement line must settle the same maal its dispatch line sent. */
    public function test_settlement_line_must_match_its_dispatch_lines_maal(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $ink = $this->makeItem('INK', 'Printing ink');
        $this->opening($bag, $this->main, 100, 50);
        $this->opening($ink, $this->main, 100, 5);
        $con = $this->configuredConsignmentGodown();
        $d = $this->dispatchTo($con, $bag, 10);

        $this->actingAs($this->owner)->post('/consignment/settlements', [
            'consignment_dispatch_id' => $d->id, 'consignment_warehouse_id' => $con->id,
            'agent_customer_id' => $d->agent_customer_id, 'settlement_date' => now()->toDateString(),
            'lines' => [['consignment_dispatch_line_id' => $d->lines()->value('id'), 'item_id' => $ink->id, 'sold_qty' => 2, 'rate' => 80]],
        ])->assertSessionHasErrors('posting');

        $this->assertSame(0, ConsignmentSettlement::acrossCompanies()->count());
        $this->assertSame(['qty' => 10.0, 'value' => 500.0], $this->bal($bag, $con));
    }

    /** Returned maal must come back to one of our own godowns, not stay with an agent. */
    public function test_settlement_return_godown_cannot_be_the_agents_godown(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        $con = $this->configuredConsignmentGodown();
        $d = $this->dispatchTo($con, $bag, 10);

        $this->actingAs($this->owner)->post('/consignment/settlements', [
            'consignment_dispatch_id' => $d->id, 'consignment_warehouse_id' => $con->id, 'return_warehouse_id' => $con->id,
            'settlement_date' => now()->toDateString(),
            'lines' => [['item_id' => $bag->id, 'returned_qty' => 3]],
        ])->assertSessionHasErrors('posting');

        $this->assertSame(0, ConsignmentSettlement::acrossCompanies()->count());
        $this->assertSame(['qty' => 10.0, 'value' => 500.0], $this->bal($bag, $con));
    }

    /** A "manufactured" trip needs the maal in the godown, and costs it at what it really cost. */
    public function test_manufactured_trip_uses_the_godowns_real_cost_and_needs_the_stock(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 50, 12);
        $trip = function (float $qty) use ($bag): ConsignmentTrip {
            $this->actingAs($this->owner)->post('/consignment/trips', [
                'source' => 'manufacture', 'item_id' => $bag->id, 'warehouse_id' => $this->main->id,
                'quantity' => $qty, 'goods_rate' => 99, 'trip_date' => now()->toDateString(),
                'steps' => [['type' => 'freight', 'basis' => 'flat', 'rate' => 100]],
            ])->assertSessionHasNoErrors();

            return ConsignmentTrip::acrossCompanies()->latest('id')->firstOrFail();
        };

        $tooBig = $trip(80);
        $this->actingAs($this->owner)->post("/consignment/trips/{$tooBig->id}/post")->assertSessionHasErrors('posting');
        $this->assertSame('draft', $tooBig->fresh()->status);

        $ok = $trip(20);
        $this->actingAs($this->owner)->post("/consignment/trips/{$ok->id}/post")->assertSessionHasNoErrors();
        $ok->refresh();
        $this->assertSame(12.0, (float) $ok->goods_rate);
        $this->assertSame(340.0, (float) $ok->total_cost); // 20 x 12 + 100 freight
    }

    /** A purchase trip paid in cash needs no supplier; only an udhaar (payable) one does. */
    public function test_purchase_trip_paid_in_cash_needs_no_supplier(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $cash = (int) Account::acrossCompanies()->where('company_id', $this->company->id)->where('control_type', 'cash')->where('is_group', false)->value('id');

        $this->actingAs($this->owner)->post('/consignment/trips', [
            'source' => 'purchase', 'item_id' => $bag->id, 'warehouse_id' => $this->shop->id,
            'quantity' => 100, 'goods_rate' => 10, 'trip_date' => now()->toDateString(),
        ])->assertSessionHasErrors('supplier_id');

        $this->actingAs($this->owner)->post('/consignment/trips', [
            'source' => 'purchase', 'item_id' => $bag->id, 'warehouse_id' => $this->shop->id, 'goods_credit_account_id' => $cash,
            'quantity' => 100, 'goods_rate' => 10, 'trip_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $trip = ConsignmentTrip::acrossCompanies()->firstOrFail();
        $this->actingAs($this->owner)->post("/consignment/trips/{$trip->id}/post")->assertSessionHasNoErrors();
        $this->assertSame(['qty' => 100.0, 'value' => 1000.0], $this->bal($bag, $this->shop));
    }

    /** Godowns made as agent / transit godowns get their own stock account (1124 / 1140). */
    public function test_new_consignment_and_transit_godowns_get_their_own_stock_account(): void
    {
        $this->assertSame($this->acc('1124'), (int) $this->makeGodown('AG1', 'Quetta agent', 'consignment')->inventory_account_id);
        $this->assertSame($this->acc('1140'), (int) $this->makeGodown('TR1', 'Truck', 'transit')->inventory_account_id);
        $this->assertNull($this->main->inventory_account_id);
    }

    /**
     * The backfill migration gives an existing agent godown its 1124 account and moves the
     * value it already holds there, so the Consignment Stock page reconciles.
     */
    public function test_backfill_migration_moves_an_old_agent_godown_onto_1124(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16');
        $this->opening($bag, $this->main, 100, 50);
        // An agent godown made before the fix: no stock-account override.
        $old = Warehouse::create(['company_id' => $this->company->id, 'code' => 'OLD', 'name' => 'Purana agent', 'type' => 'consignment']);
        $this->dispatchTo($old, $bag, 10);
        $this->assertSame(0.0, $this->gl(['1124']));

        (require base_path('database/migrations/2026_12_14_100310_backfill_consignment_godown_accounts.php'))->up();

        $this->assertSame($this->acc('1124'), (int) $old->fresh()->inventory_account_id);
        $this->assertSame(500.0, $this->gl(['1124']));
        $this->assertSame($this->bal($bag, $this->main)['value'], $this->gl(['1123']));

        // Running it again changes nothing.
        (require base_path('database/migrations/2026_12_14_100310_backfill_consignment_godown_accounts.php'))->up();
        $this->assertSame(500.0, $this->gl(['1124']));
    }

    /** Maal sitting with an agent can't be sold from here: it must not hide a shortage on the dashboard. */
    public function test_dashboard_low_stock_ignores_maal_with_agents(): void
    {
        $bag = $this->makeItem('BAG', 'Shopper 12x16', 'finished_good', ['reorder_level' => 20]);
        $this->opening($bag, $this->main, 30, 50);
        $this->dispatchTo($this->configuredConsignmentGodown(), $bag, 15);

        $low = collect($this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['lowStock']);

        $row = $low->firstWhere('code', 'BAG');
        $this->assertNotNull($row, 'Only 15 left in our own godowns (reorder 20) — should be listed');
        $this->assertSame(15.0, (float) $row['on_hand']);
    }

    // ================================================================ helpers

    private function makeGodown(string $code, string $name, string $type = 'warehouse'): Warehouse
    {
        $this->actingAs($this->owner)->post('/inventory/warehouses', ['code' => $code, 'name' => $name, 'type' => $type])
            ->assertSessionHasNoErrors();

        return Warehouse::acrossCompanies()->where('company_id', $this->company->id)->where('code', $code)->firstOrFail();
    }

    /** A consignment godown set up exactly as ConsignmentSeeder does (the UI cannot set the 1124 override). */
    private function configuredConsignmentGodown(): Warehouse
    {
        return Warehouse::create([
            'company_id' => $this->company->id, 'code' => 'KHI', 'name' => 'Karachi agent', 'type' => 'consignment',
            'inventory_account_id' => $this->acc('1124'),
        ]);
    }

    private function acc(string $code): int
    {
        return (int) Account::acrossCompanies()->where('company_id', $this->company->id)->where('code', $code)->value('id');
    }

    /** Create maal the way the "Naya Maal" dialog does (accounts picked from the type). */
    private function makeItem(string $code, string $name, string $type = 'finished_good', array $extra = []): Item
    {
        $payload = array_merge([
            'code' => $code, 'name' => $name, 'type' => $type,
            'inventory_account_id' => $type === 'service' ? null : $this->acc($type === 'raw_material' ? '1121' : '1123'),
            'income_account_id' => $type === 'raw_material' ? null : $this->acc('4100'),
            'cogs_account_id' => $type === 'raw_material' ? null : $this->acc('5100'),
        ], $extra);
        $this->actingAs($this->owner)->post('/inventory/items', $payload)->assertSessionHasNoErrors();

        return Item::acrossCompanies()->where('company_id', $this->company->id)->where('code', $code)->firstOrFail();
    }

    /** @param array<int, array{0: Item, 1: float}> $components */
    private function makeBom(Item $output, array $components, float $outputQty = 1): Bom
    {
        $this->actingAs($this->owner)->post('/manufacturing/boms', [
            'code' => 'B-'.$output->code, 'name' => $output->name.' nuskha', 'item_id' => $output->id, 'output_qty' => $outputQty,
            'lines' => array_map(fn ($c) => ['component_item_id' => $c[0]->id, 'quantity' => $c[1]], $components),
        ])->assertSessionHasNoErrors();

        return Bom::acrossCompanies()->where('code', 'B-'.$output->code)->firstOrFail();
    }

    /** Opening stock through "Stock Durusti" (reason opening, offset 3100). */
    private function opening(Item $item, Warehouse $wh, float $qty, ?float $rate): void
    {
        $this->actingAs($this->owner)->post('/inventory/adjustments', [
            'adjustment_date' => now()->toDateString(), 'reason' => 'opening', 'offset_account_id' => $this->acc('3100'),
            'lines' => [['item_id' => $item->id, 'warehouse_id' => $wh->id, 'quantity' => $qty, 'rate' => $rate]],
        ])->assertSessionHasNoErrors();
    }

    private function dispatchTo(Warehouse $con, Item $item, float $qty, bool $transit = false, ?int $agentId = null): ConsignmentDispatch
    {
        $this->actingAs($this->owner)->post('/consignment/dispatches', [
            'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $con->id, 'dispatch_date' => now()->toDateString(),
            'via_transit' => $transit, 'agent_customer_id' => $agentId ?? $this->agent()->id,
            'lines' => [['item_id' => $item->id, 'quantity' => $qty]],
        ])->assertSessionHasNoErrors();

        return ConsignmentDispatch::acrossCompanies()->latest('id')->firstOrFail();
    }

    /** The agent every dispatch now names (made once per test). */
    private function agent(): Customer
    {
        return Customer::acrossCompanies()->firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'AGT'],
            ['name' => 'Karachi wala agent'],
        );
    }

    private function bal(Item $item, Warehouse $wh): array
    {
        $b = StockBalance::acrossCompanies()->where('item_id', $item->id)->where('warehouse_id', $wh->id)->first();

        return ['qty' => round((float) ($b->quantity ?? 0), 4), 'value' => round((float) ($b->value ?? 0), 4)];
    }

    /** Net (Dr − Cr) of posted journal lines on the given account codes for this company. */
    private function gl(array $codes): float
    {
        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $this->company->id)
            ->where('j.status', 'posted')
            ->whereIn('a.code', $codes)
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }
}
