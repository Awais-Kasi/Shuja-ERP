<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use App\Models\StockLedgerEntry;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InventoryHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Item $item;

    private Warehouse $warehouse;

    private Account $inventory;

    private Account $offset;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Inv Http', 'code' => 'IH', 'base_currency' => 'PKR']);

        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);

        $this->inventory = Account::create(['company_id' => $this->company->id, 'code' => '1120', 'name' => 'Inventory', 'type' => 'asset']);
        $this->offset = Account::create(['company_id' => $this->company->id, 'code' => '3100', 'name' => 'Capital', 'type' => 'equity']);
        $uom = Uom::create(['company_id' => $this->company->id, 'code' => 'PCS', 'name' => 'Pieces']);
        $this->warehouse = Warehouse::create(['company_id' => $this->company->id, 'code' => 'W1', 'name' => 'WH']);
        $this->item = Item::create(['company_id' => $this->company->id, 'code' => 'IT', 'name' => 'Item', 'uom_id' => $uom->id, 'inventory_account_id' => $this->inventory->id]);
    }

    /** @param array<int, string> $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Role', 'slug' => 'role-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'Inventory'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    public function test_a_permitted_user_can_post_an_adjustment_and_stock_moves(): void
    {
        $user = $this->userWith(['inventory.adjustment.create']);

        $response = $this->actingAs($user)->post('/inventory/adjustments', [
            'adjustment_date' => Carbon::now()->toDateString(),
            'reason' => 'opening',
            'offset_account_id' => $this->offset->id,
            'lines' => [
                ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 100, 'rate' => 10],
            ],
        ]);

        $balance = StockBalance::where('item_id', $this->item->id)->first();
        $this->assertNotNull($balance);
        $this->assertEquals('100.0000', $balance->quantity);
        $this->assertEquals('1000.0000', $balance->value);

        // and a balanced journal was posted
        $journal = Journal::where('type', 'stock_adjustment')->first();
        $this->assertNotNull($journal);
        $this->assertSame('Stock durusti ADJ-00001', $journal->memo);
        $response->assertRedirect()->assertSessionHas('success', 'Stock durusti ADJ-00001 pakki ho gayi.');
        // The stock-ledger row now carries the voucher no. too.
        $this->assertSame('ADJ-00001', StockLedgerEntry::where('item_id', $this->item->id)->value('voucher_no'));
    }

    public function test_a_user_without_the_ability_cannot_post(): void
    {
        $user = $this->userWith(['inventory.stock.view']); // can view, not adjust

        $this->actingAs($user)->post('/inventory/adjustments', [
            'adjustment_date' => Carbon::now()->toDateString(),
            'reason' => 'opening',
            'offset_account_id' => $this->offset->id,
            'lines' => [
                ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 100, 'rate' => 10],
            ],
        ])->assertForbidden();

        $this->assertSame(0, StockBalance::count());
    }

    public function test_taking_out_more_than_in_stock_shows_urdu_error_and_leaves_no_draft(): void
    {
        $this->actingAs($this->userWith(['inventory.adjustment.create']))
            ->from('/inventory/adjustments/create')
            ->post('/inventory/adjustments', [
                'adjustment_date' => Carbon::now()->toDateString(),
                'reason' => 'damage',
                'offset_account_id' => $this->offset->id,
                'lines' => [
                    ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => -5],
                ],
            ])
            ->assertRedirect('/inventory/adjustments/create')
            ->assertSessionHasErrors(['posting' => 'Item ka stock kam hai: WH mein sirf 0 hai, aap 5 nikal rahe hain.']);

        // The draft rolled back with the failed post — nothing half-done is left.
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, StockLedgerEntry::count());
    }

    public function test_a_godown_of_another_business_is_rejected(): void
    {
        $other = Company::create(['name' => 'Other', 'code' => 'OT', 'base_currency' => 'PKR']);
        $foreign = Warehouse::create(['company_id' => $other->id, 'code' => 'X1', 'name' => 'Other WH']);

        $this->actingAs($this->userWith(['inventory.adjustment.create']))
            ->post('/inventory/adjustments', [
                'adjustment_date' => Carbon::now()->toDateString(),
                'reason' => 'opening',
                'offset_account_id' => $this->offset->id,
                'lines' => [
                    ['item_id' => $this->item->id, 'warehouse_id' => $foreign->id, 'quantity' => 1, 'rate' => 10],
                ],
            ])
            ->assertSessionHasErrors(['lines.0.warehouse_id' => 'Chuna gaya "Godown" theek nahi hai.']);

        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, StockBalance::count());
    }

    public function test_a_zero_quantity_gets_a_plain_urdu_message(): void
    {
        $this->actingAs($this->userWith(['inventory.adjustment.create']))
            ->post('/inventory/adjustments', [
                'adjustment_date' => Carbon::now()->toDateString(),
                'reason' => 'count',
                'offset_account_id' => $this->offset->id,
                'lines' => [
                    ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 0],
                ],
            ])
            ->assertSessionHasErrors(['lines.0.quantity' => 'Tadaad zero nahi ho sakti — barhana ho to plus (+), ghatana ho to minus (−) likhein.']);

        $this->assertSame(0, StockAdjustment::count());
    }
}
