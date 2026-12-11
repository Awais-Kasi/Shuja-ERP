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

    private function companyUser(): User
    {
        $company = Company::create(['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Khali', 'slug' => 'khali']);
        $user = User::factory()->create(['default_company_id' => $company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    public function test_an_expired_form_goes_back_with_a_message_instead_of_page_expired(): void
    {
        // CSRF checks are skipped under test, so raise the same exception directly.
        Route::middleware('web')->delete('/__expired-form', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $response = $this->actingAs($this->companyUser())->from('/sales/invoices')->delete('/__expired-form');

        $response->assertStatus(303)->assertRedirect('/sales/invoices');
        $response->assertSessionHas('error', fn ($m) => str_contains($m, 'dobara save karein'));
    }

    public function test_an_expired_form_from_a_logged_out_session_says_so_on_the_login_page(): void
    {
        Route::middleware('web')->delete('/__expired-guest', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->from('/sales/invoices/create')->delete('/__expired-guest')
            ->assertStatus(303)->assertRedirect('/login');

        $this->get('/login')->assertInertia(fn ($page) => $page
            ->component('auth/login')
            ->where('status', fn ($m) => str_contains((string) $m, 'Login ka waqt khatam ho gaya tha')));
    }

    public function test_a_save_after_the_login_timed_out_explains_itself_on_the_login_page(): void
    {
        // The real-world case: no 419 (modern browsers pass the origin check), the
        // session is simply gone, so 'auth' turns the POST away.
        $this->from('/sales/quick')->post('/sales/quick', ['amount' => 500])
            ->assertRedirect('/login');

        $this->get('/login')->assertInertia(fn ($page) => $page
            ->where('status', fn ($m) => str_contains((string) $m, 'dobara karein')));

        // A plain visit while logged out keeps the normal, message-free redirect.
        $this->flushSession();
        $this->get('/dashboard')->assertRedirect('/login')->assertSessionMissing('status');
    }

    public function test_an_expired_json_request_still_gets_a_json_419(): void
    {
        Route::middleware('web')->post('/__expired-json', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->postJson('/__expired-json')->assertStatus(419);
    }

    public function test_a_forged_cross_site_post_never_becomes_the_after_login_address(): void
    {
        Route::middleware('web')->post('/__forged', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->withHeader('referer', 'https://evil.example/fake-login')->post('/__forged')
            ->assertStatus(303)->assertRedirect('/login');

        $this->assertNotSame('https://evil.example/fake-login', session('url.intended'));
        $this->assertStringNotContainsString('evil.example', (string) session('url.intended'));
    }

    public function test_logging_out_when_already_logged_out_shows_no_lost_entry_message(): void
    {
        $this->from('/dashboard')->post('/logout')->assertRedirect('/login');

        $this->get('/login')->assertInertia(fn ($page) => $page->where('status', null));
    }

    public function test_an_expired_forgot_password_form_goes_back_to_that_form(): void
    {
        Route::middleware('web')->post('/__expired-forgot', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->from('/forgot-password')->post('/__expired-forgot')
            ->assertStatus(303)->assertRedirect('/forgot-password')
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'dobara koshish karein'));
    }

    public function test_a_wrong_password_is_reported_in_urdu(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->post('/login', ['email' => $user->email, 'password' => 'bilkul-ghalat'])
            ->assertSessionHasErrors(['email' => 'Email ya password ghalat hai. Dhyan se dobara likhein.']);
        $this->assertGuest();
    }
}
