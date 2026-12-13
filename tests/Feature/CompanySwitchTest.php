<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Switching kaarobar: a switched-off company is refused with a clear message
 * (never "badal gaya" followed by a silent fallback), and a login whose only
 * kaarobar is switched off is told so on sign-out.
 */
class CompanySwitchTest extends TestCase
{
    use RefreshDatabase;

    private function memberOf(User $user, Company $company, bool $default): void
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'dashboard.view'], ['label' => 'd', 'group' => 'X'])->id);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => $default]);
    }

    public function test_switching_to_a_switched_off_company_is_refused(): void
    {
        $a = Company::create(['name' => 'Alpha', 'code' => 'A', 'base_currency' => 'PKR']);
        $b = Company::create(['name' => 'Beta', 'code' => 'B', 'base_currency' => 'PKR', 'is_active' => false]);
        $user = User::factory()->create(['default_company_id' => $a->id, 'email_verified_at' => now()]);
        $this->memberOf($user, $a, true);
        $this->memberOf($user, $b, false);

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->from('/dashboard')
            ->post('/companies/switch', ['company_id' => $b->id])
            ->assertRedirect('/dashboard')
            ->assertSessionHas('error')
            ->assertSessionMissing('success');
        $this->assertSame($a->id, (int) session('current_company_id'));

        // Switched back on, the same switch works.
        $b->update(['is_active' => true]);
        $this->actingAs($user)->from('/dashboard')
            ->post('/companies/switch', ['company_id' => $b->id])
            ->assertSessionHas('success');
        $this->assertSame($b->id, (int) session('current_company_id'));
    }

    public function test_a_login_whose_only_company_is_switched_off_is_told_so(): void
    {
        $a = Company::create(['name' => 'Alpha', 'code' => 'A', 'base_currency' => 'PKR', 'is_active' => false]);
        $user = User::factory()->create(['default_company_id' => $a->id, 'email_verified_at' => now()]);
        $this->memberOf($user, $a, true);

        $this->actingAs($user)->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'band'));
        $this->assertGuest();
    }
}
