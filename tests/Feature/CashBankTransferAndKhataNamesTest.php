<?php

namespace Tests\Feature;

use App\Companies\CompanyProvisioner;
use App\Models\Account;
use App\Models\Company;
use App\Models\ConsignmentDispatch;
use App\Models\ConsignmentSettlement;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Journal;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * v1.12: "Paisa ek khate se doosre mein" (cash ↔ bank), the gahak / supplier
 * name on voucher lines, and the consignment screens requiring the agent or
 * supplier whose Khata the money lands in.
 */
class CashBankTransferAndKhataNamesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->company = app(CompanyProvisioner::class)->provision([
            'name' => 'Makran Industries', 'code' => 'MAK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7,
        ], $this->owner);
        $this->owner->refresh();
    }

    // ------------------------------------------------------------ Cash ↔ Bank

    public function test_cash_deposited_in_the_bank_moves_between_the_two_khate_only(): void
    {
        $cash = $this->acc('1101');
        $bank = $this->newBank('HBL');
        $this->fund($cash, 50000);

        $this->actingAs($this->owner)->post('/transfer', [
            'from_account_id' => $cash, 'to_account_id' => $bank, 'amount' => '20000',
            'transfer_date' => now()->toDateString(), 'note' => 'Slip 123',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $journal = Journal::acrossCompanies()->where('type', 'transfer')->firstOrFail();
        $this->assertStringContainsString('HBL', (string) $journal->memo);
        $this->assertStringContainsString('Slip 123', (string) $journal->memo);
        $this->assertSame(30000.0, $this->balance($cash));
        $this->assertSame(20000.0, $this->balance($bank));

        // Neither "aaya" nor "gaya": the day book and the dashboard count only the opening money.
        $day = $this->actingAs($this->owner)->get('/day-book')->viewData('page')['props']['summary'];
        $this->assertSame(50000.0, (float) $day['cash_in']);
        $this->assertSame(0.0, (float) $day['cash_out']);
        $today = $this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['today'];
        $this->assertSame(50000.0, (float) $today['cash_in']);
    }

    public function test_a_transfer_can_be_undone_from_its_list(): void
    {
        $cash = $this->acc('1101');
        $bank = $this->newBank('Meezan');
        $this->fund($cash, 10000);
        $this->actingAs($this->owner)->post('/transfer', [
            'from_account_id' => $cash, 'to_account_id' => $bank, 'amount' => 4000, 'transfer_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $journal = Journal::acrossCompanies()->where('type', 'transfer')->firstOrFail();

        $rows = $this->actingAs($this->owner)->get('/transfers')->viewData('page')['props']['rows']['data'];
        $this->assertCount(1, $rows);
        $this->assertSame('Meezan', $rows[0]['account_name']);

        $this->actingAs($this->owner)->post("/transfers/{$journal->id}/reverse")->assertSessionHas('success');
        $this->assertSame(10000.0, $this->balance($cash));
        $this->assertSame(0.0, $this->balance($bank));

        // Only transfers can be undone here.
        $other = Journal::acrossCompanies()->where('type', 'manual')->firstOrFail();
        $this->actingAs($this->owner)->post("/transfers/{$other->id}/reverse")->assertSessionHas('error');
    }

    public function test_a_transfer_needs_two_different_money_khate_of_this_business(): void
    {
        $cash = $this->acc('1101');
        $bank = $this->newBank('HBL');
        $base = ['amount' => 100, 'transfer_date' => now()->toDateString()];

        $this->actingAs($this->owner)->post('/transfer', $base + ['from_account_id' => $cash, 'to_account_id' => $cash])
            ->assertSessionHasErrors('to_account_id');
        // A sales khata is not money.
        $this->actingAs($this->owner)->post('/transfer', $base + ['from_account_id' => $cash, 'to_account_id' => $this->acc('4100')])
            ->assertSessionHasErrors('to_account_id');

        $other = app(CompanyProvisioner::class)->provision([
            'name' => 'Doosra', 'code' => 'DOS', 'base_currency' => 'PKR', 'fiscal_start_month' => 7,
        ], User::factory()->create());
        $foreignCash = (int) Account::acrossCompanies()->where('company_id', $other->id)->where('code', '1101')->value('id');
        $this->actingAs($this->owner)->post('/transfer', $base + ['from_account_id' => $foreignCash, 'to_account_id' => $bank])
            ->assertSessionHasErrors('from_account_id');

        $this->assertSame(0, Journal::acrossCompanies()->where('type', 'transfer')->count());
    }

    public function test_the_transfer_screens_open_with_balances(): void
    {
        $cash = $this->acc('1101');
        $this->fund($cash, 2500);

        $props = $this->actingAs($this->owner)->get('/transfer')->assertOk()->viewData('page')['props'];
        $row = collect($props['accounts'])->firstWhere('id', $cash);
        $this->assertSame(2500.0, (float) $row['balance']);

        $this->actingAs($this->owner)->get('/transfers')->assertOk();
    }

    // ------------------------------------------------------- Voucher party names

    public function test_a_voucher_shows_whose_khata_each_line_belongs_to(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C-7', 'name' => 'Ali Traders']);
        $item = $this->stockedItem();

        $this->actingAs($this->owner)->post('/sales/invoices', [
            'customer_id' => $customer->id, 'warehouse_id' => $this->mainGodown()->id, 'invoice_date' => now()->toDateString(),
            'lines' => [['item_id' => $item->id, 'quantity' => 2, 'rate' => 500]],
        ])->assertSessionHasNoErrors();
        $journal = SalesInvoice::acrossCompanies()->firstOrFail()->journal;

        $lines = $this->actingAs($this->owner)->get("/accounting/journals/{$journal->id}")->viewData('page')['props']['journal']['lines'];
        $ar = collect($lines)->first(fn ($l) => $l['party'] !== null);
        $this->assertSame('Gahak', $ar['party']['kind']);
        $this->assertStringContainsString('Ali Traders', $ar['party']['name']);
        $this->assertSame("/sales/customer-ledger/{$customer->id}", $ar['party']['url']);
        // Lines without a khata name stay plain.
        $this->assertTrue(collect($lines)->contains(fn ($l) => $l['party'] === null));
    }

    // ----------------------------------------------- Consignment: agent required

    public function test_maal_cannot_go_to_an_agent_godown_without_naming_the_agent(): void
    {
        [$item, $con] = [$this->stockedItem(), $this->agentGodown()];

        $this->actingAs($this->owner)->post('/consignment/dispatches', [
            'from_warehouse_id' => $this->mainGodown()->id, 'to_warehouse_id' => $con->id, 'dispatch_date' => now()->toDateString(),
            'lines' => [['item_id' => $item->id, 'quantity' => 2]],
        ])->assertSessionHasErrors('agent_customer_id');

        $this->assertSame(0, ConsignmentDispatch::acrossCompanies()->count());
    }

    public function test_selling_on_a_settlement_needs_the_agent_and_lands_in_his_khata(): void
    {
        [$item, $con] = [$this->stockedItem(), $this->agentGodown()];
        $agent = Customer::create(['company_id' => $this->company->id, 'code' => 'AG-1', 'name' => 'Karachi Agent']);
        $this->actingAs($this->owner)->post('/consignment/dispatches', [
            'from_warehouse_id' => $this->mainGodown()->id, 'to_warehouse_id' => $con->id, 'dispatch_date' => now()->toDateString(),
            'agent_customer_id' => $agent->id, 'lines' => [['item_id' => $item->id, 'quantity' => 5]],
        ])->assertSessionHasNoErrors();
        $dispatch = ConsignmentDispatch::acrossCompanies()->firstOrFail();
        $line = ['consignment_dispatch_line_id' => $dispatch->lines()->value('id'), 'item_id' => $item->id, 'sold_qty' => 2, 'rate' => 900];
        $base = ['consignment_dispatch_id' => $dispatch->id, 'consignment_warehouse_id' => $con->id, 'settlement_date' => now()->toDateString(), 'lines' => [$line]];

        // An old dispatch without an agent, or a cleared box: refused.
        $this->actingAs($this->owner)->post('/consignment/settlements', $base + ['agent_customer_id' => ''])
            ->assertSessionHasErrors('agent_customer_id');
        $this->assertSame(0, ConsignmentSettlement::acrossCompanies()->count());

        $this->actingAs($this->owner)->post('/consignment/settlements', $base + ['agent_customer_id' => $agent->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(1800.0, $this->partyBalance('1110', $agent));
    }

    public function test_an_agent_expense_on_credit_names_the_supplier(): void
    {
        [$item, $con] = [$this->stockedItem(), $this->agentGodown()];
        $agent = Customer::create(['company_id' => $this->company->id, 'code' => 'AG-1', 'name' => 'Karachi Agent']);
        $carrier = Supplier::create(['company_id' => $this->company->id, 'code' => 'TR-1', 'name' => 'Baloch Goods']);
        $this->actingAs($this->owner)->post('/consignment/dispatches', [
            'from_warehouse_id' => $this->mainGodown()->id, 'to_warehouse_id' => $con->id, 'dispatch_date' => now()->toDateString(),
            'agent_customer_id' => $agent->id, 'lines' => [['item_id' => $item->id, 'quantity' => 5]],
        ])->assertSessionHasNoErrors();
        $dispatch = ConsignmentDispatch::acrossCompanies()->firstOrFail();
        $base = [
            'consignment_dispatch_id' => $dispatch->id, 'warehouse_id' => $con->id, 'credit_account_id' => $this->acc('2110'),
            'expense_date' => now()->toDateString(), 'allocation_basis' => 'value',
            'lines' => [['expense_type' => 'freight', 'amount' => 700, 'capitalise' => true]],
        ];

        $this->actingAs($this->owner)->post('/consignment/expenses', $base)->assertSessionHasErrors('supplier_id');

        $this->actingAs($this->owner)->post('/consignment/expenses', $base + ['supplier_id' => $carrier->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(-700.0, $this->partyBalance('2110', $carrier));
    }

    public function test_a_trip_leg_cannot_be_put_on_a_khata_account_without_a_name(): void
    {
        $item = $this->stockedItem();
        $supplier = Supplier::create(['company_id' => $this->company->id, 'code' => 'S-1', 'name' => 'Maal wala']);

        $this->actingAs($this->owner)->post('/consignment/trips', [
            'source' => 'purchase', 'item_id' => $item->id, 'warehouse_id' => $this->mainGodown()->id,
            'supplier_id' => $supplier->id, 'quantity' => 10, 'goods_rate' => 100, 'trip_date' => now()->toDateString(),
            'steps' => [['type' => 'freight', 'basis' => 'flat', 'rate' => 500, 'credit_account_id' => $this->acc('2110')]],
        ])->assertSessionHasErrors('steps.0.credit_account_id');
    }

    // ---------------------------------------------------------------- helpers

    private function acc(string $code): int
    {
        return (int) Account::acrossCompanies()->where('company_id', $this->company->id)->where('code', $code)->value('id');
    }

    private function newBank(string $name): int
    {
        $this->actingAs($this->owner)->postJson('/bank-accounts/quick', ['kind' => 'bank', 'name' => $name])->assertSuccessful();

        return (int) Account::acrossCompanies()->where('company_id', $this->company->id)->where('name', $name)->value('id');
    }

    /** Opening money (Dr cash / Cr capital) through a hand-made (manual) voucher. */
    private function fund(int $accountId, float $amount): void
    {
        $this->actingAs($this->owner)->post('/accounting/journals', [
            'entry_date' => now()->toDateString(), 'memo' => 'Shuruaati paisa',
            'lines' => [
                ['account_id' => $accountId, 'debit' => $amount],
                ['account_id' => $this->acc('3100'), 'credit' => $amount],
            ],
        ])->assertSessionHasNoErrors();
    }

    private function balance(int $accountId): float
    {
        return round((float) DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')->where('l.account_id', $accountId)
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    private function partyBalance(string $code, Customer|Supplier $party): float
    {
        return round((float) DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')->where('l.account_id', $this->acc($code))
            ->where('l.party_type', $party->getMorphClass())->where('l.party_id', $party->id)
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    private function mainGodown(): Warehouse
    {
        return Warehouse::acrossCompanies()->where('company_id', $this->company->id)->firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'MAIN'], ['name' => 'Main Godown', 'type' => 'warehouse'],
        );
    }

    private function agentGodown(): Warehouse
    {
        return Warehouse::create([
            'company_id' => $this->company->id, 'code' => 'KHI', 'name' => 'Karachi agent', 'type' => 'consignment',
            'inventory_account_id' => $this->acc('1124'),
        ]);
    }

    /** A maal with 50 in the main godown at Rs 100. */
    private function stockedItem(): Item
    {
        $this->actingAs($this->owner)->post('/inventory/items', [
            'code' => 'BAG', 'name' => 'Shopper', 'type' => 'finished_good',
            'inventory_account_id' => $this->acc('1123'), 'income_account_id' => $this->acc('4100'), 'cogs_account_id' => $this->acc('5100'),
        ])->assertSessionHasNoErrors();
        $item = Item::acrossCompanies()->where('company_id', $this->company->id)->where('code', 'BAG')->firstOrFail();
        $this->actingAs($this->owner)->post('/inventory/adjustments', [
            'adjustment_date' => now()->toDateString(), 'reason' => 'opening', 'offset_account_id' => $this->acc('3100'),
            'lines' => [['item_id' => $item->id, 'warehouse_id' => $this->mainGodown()->id, 'quantity' => 50, 'rate' => 100]],
        ])->assertSessionHasNoErrors();

        return $item;
    }
}
