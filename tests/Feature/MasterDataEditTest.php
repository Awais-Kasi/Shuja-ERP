<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WageWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Badlein": a misspelled name, a wrong phone or a changed rate can be fixed on
 * Gahak, Supplier, Maal and Dihari mazdoor — inside the user's own company only,
 * never touching the record's code.
 */
class MasterDataEditTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR']);
        $this->other = Company::create(['name' => 'Doosri', 'code' => 'DO', 'base_currency' => 'PKR']);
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

    private function partyPayload(array $overrides = []): array
    {
        return [
            'code' => 'HACKED', 'name' => 'Ali Traders (Lahore)', 'phone' => '0300-1112223',
            'address' => 'Shah Alam Market', 'payment_terms_days' => 15, 'is_active' => false, ...$overrides,
        ];
    }

    public function test_a_customer_can_be_corrected_but_keeps_its_code(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C-0001', 'name' => 'Ali Tradrs']);

        $this->actingAs($this->userWith(['sales.customer.manage']))
            ->put("/sales/customers/{$customer->id}", $this->partyPayload())
            ->assertRedirect()
            ->assertSessionHas('success', 'Gahak Ali Traders (Lahore) ki maloomat save ho gayi.');

        $customer->refresh();
        $this->assertSame('C-0001', $customer->code);
        $this->assertSame('Ali Traders (Lahore)', $customer->name);
        $this->assertSame('0300-1112223', $customer->phone);
        $this->assertSame(15, (int) $customer->payment_terms_days);
        $this->assertFalse((bool) $customer->is_active);
    }

    public function test_the_cash_walk_in_customer_cannot_be_switched_off(): void
    {
        $cash = Customer::create(['company_id' => $this->company->id, 'code' => 'CASH', 'name' => 'Cash Walk-in (Phutkar)']);

        $this->actingAs($this->userWith(['sales.customer.manage']))
            ->put("/sales/customers/{$cash->id}", $this->partyPayload(['name' => 'Cash Walk-in']))
            ->assertSessionHasErrors('is_active');

        $this->assertTrue((bool) $cash->refresh()->is_active);
        $this->assertSame('Cash Walk-in (Phutkar)', $cash->name);
    }

    public function test_a_supplier_can_be_corrected(): void
    {
        $supplier = Supplier::create(['company_id' => $this->company->id, 'code' => 'S-0001', 'name' => 'Polymr House']);

        $this->actingAs($this->userWith(['purchase.supplier.manage']))
            ->put("/purchase/suppliers/{$supplier->id}", $this->partyPayload(['name' => 'Polymer House', 'payment_terms_days' => null, 'is_active' => true]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Supplier Polymer House ki maloomat save ho gayi.');

        $supplier->refresh();
        $this->assertSame('S-0001', $supplier->code);
        $this->assertSame('Polymer House', $supplier->name);
        $this->assertSame(0, (int) $supplier->payment_terms_days);
        $this->assertTrue((bool) $supplier->is_active);
    }

    public function test_an_item_name_and_rates_can_change_but_not_its_type_or_code(): void
    {
        $item = Item::create(['company_id' => $this->company->id, 'code' => 'BAG-01', 'name' => 'Shoper', 'type' => 'finished_good',
            'tracks_inventory' => true, 'sale_price' => 100, 'standard_cost' => 60, 'reorder_level' => 0]);

        $this->actingAs($this->userWith(['inventory.item.manage', 'inventory.item.view']))
            ->put("/inventory/items/{$item->id}", [
                'code' => 'HACKED', 'type' => 'service', 'tracks_inventory' => false,
                'name' => 'Shopper Bag (Bara)', 'sale_price' => 120, 'standard_cost' => 70, 'reorder_level' => 50, 'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Maal Shopper Bag (Bara) ki maloomat save ho gayi.');

        $item->refresh();
        $this->assertSame('BAG-01', $item->code);
        $this->assertSame('finished_good', $item->type);
        $this->assertTrue((bool) $item->tracks_inventory);
        $this->assertSame('Shopper Bag (Bara)', $item->name);
        $this->assertEqualsWithDelta(120, (float) $item->sale_price, 0.001);
        $this->assertEqualsWithDelta(70, (float) $item->standard_cost, 0.001);
        $this->assertEqualsWithDelta(50, (float) $item->reorder_level, 0.001);
    }

    public function test_a_dihari_worker_can_be_corrected(): void
    {
        $worker = WageWorker::create(['company_id' => $this->company->id, 'code' => 'W-01', 'name' => 'Aslam', 'rate_per_kg' => 5]);

        $this->actingAs($this->userWith(['hr.payroll.run']))
            ->put("/hr/wages/{$worker->id}", ['code' => 'HACKED', 'name' => 'Muhammad Aslam', 'phone' => '0311-0000000', 'cnic' => null, 'rate_per_kg' => 6.5, 'is_active' => true])
            ->assertRedirect()
            ->assertSessionHas('success', 'Mazdoor Muhammad Aslam ki maloomat save ho gayi.');

        $worker->refresh();
        $this->assertSame('W-01', $worker->code);
        $this->assertSame('Muhammad Aslam', $worker->name);
        $this->assertEqualsWithDelta(6.5, (float) $worker->rate_per_kg, 0.0001);
    }

    public function test_records_of_another_company_cannot_be_edited(): void
    {
        $theirs = Customer::create(['company_id' => $this->other->id, 'code' => 'C-9', 'name' => 'Unka Gahak']);
        $theirItem = Item::create(['company_id' => $this->other->id, 'code' => 'X', 'name' => 'Unka Maal', 'type' => 'stock']);
        $theirWorker = WageWorker::create(['company_id' => $this->other->id, 'code' => 'W-9', 'name' => 'Unka Mazdoor']);
        $user = $this->userWith(['sales.customer.manage', 'inventory.item.manage', 'hr.payroll.run']);

        $this->actingAs($user)->put("/sales/customers/{$theirs->id}", $this->partyPayload())->assertNotFound();
        $this->actingAs($user)->put("/inventory/items/{$theirItem->id}", ['name' => 'X', 'is_active' => true])->assertNotFound();
        $this->actingAs($user)->put("/hr/wages/{$theirWorker->id}", ['name' => 'X', 'is_active' => true])->assertNotFound();

        $this->assertSame('Unka Gahak', $theirs->refresh()->name);
        $this->assertSame('Unka Maal', $theirItem->refresh()->name);
        $this->assertSame('Unka Mazdoor', $theirWorker->refresh()->name);
    }

    public function test_editing_needs_the_manage_permission(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C-1', 'name' => 'Gahak']);
        $item = Item::create(['company_id' => $this->company->id, 'code' => 'I-1', 'name' => 'Maal', 'type' => 'stock']);
        $viewer = $this->userWith(['inventory.item.view']);

        $this->actingAs($viewer)->put("/sales/customers/{$customer->id}", $this->partyPayload())->assertForbidden();
        $this->actingAs($viewer)->put("/inventory/items/{$item->id}", ['name' => 'X', 'is_active' => true])->assertForbidden();

        $this->assertSame('Gahak', $customer->refresh()->name);
        $this->assertSame('Maal', $item->refresh()->name);
    }

    public function test_list_pages_send_what_the_edit_dialog_needs(): void
    {
        Customer::create(['company_id' => $this->company->id, 'code' => 'C-1', 'name' => 'Gahak', 'address' => 'Bazaar', 'email' => 'g@example.com']);
        Item::create(['company_id' => $this->company->id, 'code' => 'I-1', 'name' => 'Maal', 'type' => 'stock', 'reorder_level' => 25]);
        $user = $this->userWith(['sales.customer.manage', 'inventory.item.view', 'inventory.item.manage']);

        $this->actingAs($user)->get('/sales/customers')->assertInertia(fn ($page) => $page
            ->where('customers.0.address', 'Bazaar')
            ->where('customers.0.email', 'g@example.com')
            ->where('customers.0.is_active', true));

        $this->actingAs($user)->get('/inventory/items')->assertInertia(fn ($page) => $page
            ->where('items.0.reorder_level', fn ($v) => abs((float) $v - 25) < 0.001));
    }
}
