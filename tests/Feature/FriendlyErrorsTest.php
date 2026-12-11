<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The client reads Roman-Urdu best: dead-end English screens ("Page Expired",
 * "Not Found", "These credentials do not match our records") are replaced with
 * plain messages that say what to do next.
 */
class FriendlyErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_missing_page_explains_itself_in_urdu(): void
    {
        $this->get('/yeh-page-hai-hi-nahi')
            ->assertNotFound()
            ->assertSee('Yeh page nahi mila')
            ->assertSee('Ghar (Home) jayein');
    }

    public function test_a_screen_without_permission_explains_itself_in_urdu(): void
    {
        $company = Company::create(['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Khali', 'slug' => 'khali']);
        $user = User::factory()->create(['default_company_id' => $company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => true]);

        $this->actingAs($user)->get('/sales/invoices')
            ->assertForbidden()
            ->assertSee('Is screen ki ijazat nahi');
    }

    public function test_an_expired_form_goes_back_with_a_message_instead_of_page_expired(): void
    {
        // CSRF checks are skipped under test, so raise the same exception directly.
        Route::middleware('web')->delete('/__expired-form', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $response = $this->from('/sales/invoices')->delete('/__expired-form');

        $response->assertStatus(303)->assertRedirect('/sales/invoices');
        $response->assertSessionHas('error', fn ($m) => str_contains($m, 'dobara save karein'));
    }

    public function test_an_expired_json_request_still_gets_a_json_419(): void
    {
        Route::middleware('web')->post('/__expired-json', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->postJson('/__expired-json')->assertStatus(419);
    }

    public function test_a_wrong_password_is_reported_in_urdu(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->post('/login', ['email' => $user->email, 'password' => 'bilkul-ghalat'])
            ->assertSessionHasErrors(['email' => 'Email ya password ghalat hai. Dhyan se dobara likhein.']);
        $this->assertGuest();
    }
}
