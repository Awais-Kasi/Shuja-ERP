<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Logins are created only by an admin and always belong to a company. These
 * guard against the two holes found on the live site: open self-registration,
 * and a company-less login using "Dhoondo" to list every company's records.
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function userIn(Company $company, array $abilities): User
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'X'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    public function test_public_registration_is_closed(): void
    {
        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'name' => 'Stranger',
            'email' => 'stranger@example.com',
            'password' => 'Secret-Pass-123!',
            'password_confirmation' => 'Secret-Pass-123!',
        ]);

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'stranger@example.com']);
    }

    public function test_a_login_without_a_company_is_signed_out_of_business_screens(): void
    {
        $company = Company::create(['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR']);
        Customer::create(['company_id' => $company->id, 'code' => 'C-1', 'name' => 'Alpha Traders']);

        $loner = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($loner)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($loner)->getJson('/search?q=alpha')
            ->assertForbidden()
            ->assertJsonMissing(['label' => 'Alpha Traders']);
    }

    public function test_a_login_removed_from_its_default_company_still_reaches_its_other_company(): void
    {
        // Owner of A creates company B; later an admin removes them from A. They
        // must land in B, not be signed out on every request.
        $a = Company::create(['name' => 'Alpha', 'code' => 'A', 'base_currency' => 'PKR']);
        $b = Company::create(['name' => 'Beta', 'code' => 'B', 'base_currency' => 'PKR']);
        $owner = $this->userIn($a, ['dashboard.view']);
        $roleB = Role::create(['company_id' => $b->id, 'name' => 'RB', 'slug' => 'rb']);
        $roleB->permissions()->attach(Permission::firstOrCreate(['name' => 'dashboard.view'], ['label' => 'd', 'group' => 'X'])->id);
        $owner->companies()->attach($b->id, ['role_id' => $roleB->id, 'is_default' => false]);

        $admin = $this->userIn($a, ['user.manage']);
        $this->actingAs($admin)->delete("/admin/users/{$owner->id}")->assertSessionHas('success');
        $this->assertSame($b->id, (int) $owner->refresh()->default_company_id, 'Default moves to a company they are still in.');

        // Even with a stale default (e.g. removed some other way), they get in to B.
        $owner->forceFill(['default_company_id' => $a->id])->save();
        $this->actingAs($owner)->get('/dashboard')->assertOk();
        $this->assertAuthenticatedAs($owner);
        $this->assertSame($b->id, session('current_company_id'));
    }

    public function test_a_stale_session_company_falls_back_to_the_users_default_company(): void
    {
        $a = Company::create(['name' => 'Alpha', 'code' => 'A', 'base_currency' => 'PKR']);
        $b = Company::create(['name' => 'Beta', 'code' => 'B', 'base_currency' => 'PKR']);
        $c = Company::create(['name' => 'Gamma', 'code' => 'G', 'base_currency' => 'PKR']);
        $user = $this->userIn($b, ['dashboard.view']);                 // default B
        $roleA = Role::create(['company_id' => $a->id, 'name' => 'RA', 'slug' => 'ra']);
        $roleA->permissions()->attach(Permission::firstOrCreate(['name' => 'dashboard.view'], ['label' => 'd', 'group' => 'X'])->id);
        $user->companies()->attach($a->id, ['role_id' => $roleA->id, 'is_default' => false]);

        // They had switched to C and were then removed from it.
        $this->actingAs($user)->withSession(['current_company_id' => $c->id])->get('/dashboard')->assertOk();
        $this->assertSame($b->id, session('current_company_id'), 'Back to their default company, not the lowest id.');
    }

    public function test_search_returns_only_own_company_and_permitted_kinds_in_urdu(): void
    {
        $mine = Company::create(['name' => 'Mine', 'code' => 'MI', 'base_currency' => 'PKR']);
        $other = Company::create(['name' => 'Other', 'code' => 'OT', 'base_currency' => 'PKR']);
        Customer::create(['company_id' => $mine->id, 'code' => 'C-1', 'name' => 'Alpha Traders']);
        Customer::create(['company_id' => $other->id, 'code' => 'C-9', 'name' => 'Alpha Secret Buyer']);
        Item::create(['company_id' => $mine->id, 'code' => 'I-1', 'name' => 'Alpha Bag']);

        // Can open customer khata, but not the item list.
        $user = $this->userIn($mine, ['sales.order.manage']);

        $results = $this->actingAs($user)->getJson('/search?q=alpha')->assertOk()->json('results');

        $this->assertSame(['Alpha Traders'], array_column($results, 'label'));
        $this->assertSame('Gahak', $results[0]['type']);
    }

    public function test_search_needs_two_letters(): void
    {
        $company = Company::create(['name' => 'Mine', 'code' => 'MI', 'base_currency' => 'PKR']);
        Customer::create(['company_id' => $company->id, 'code' => 'C-1', 'name' => 'A1 Traders']);
        $user = $this->userIn($company, ['sales.order.manage']);

        $this->actingAs($user)->getJson('/search?q=a')->assertOk()->assertExactJson(['results' => []]);
    }
}
