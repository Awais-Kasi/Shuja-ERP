<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Recurring\RecurringJournalService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AccountingHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private array $acc = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'HTTP Co', 'code' => 'H', 'base_currency' => 'PKR']);

        $fy = FiscalYear::create([
            'company_id' => $this->company->id,
            'name' => 'FY',
            'starts_on' => Carbon::now()->startOfYear(),
            'ends_on' => Carbon::now()->endOfYear(),
            'status' => 'open',
        ]);
        AccountingPeriod::create([
            'company_id' => $this->company->id,
            'fiscal_year_id' => $fy->id,
            'name' => Carbon::now()->format('M Y'),
            'starts_on' => Carbon::now()->startOfMonth(),
            'ends_on' => Carbon::now()->endOfMonth(),
            'status' => 'open',
        ]);

        $this->acc['cash'] = Account::create(['company_id' => $this->company->id, 'code' => '1101', 'name' => 'Cash', 'type' => 'asset']);
        $this->acc['capital'] = Account::create(['company_id' => $this->company->id, 'code' => '3100', 'name' => 'Capital', 'type' => 'equity']);
    }

    /** @param array<int, string> $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Role', 'slug' => 'role-'.uniqid()]);

        foreach ($abilities as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'Accounting']);
            $role->permissions()->attach($permission->id);
        }

        $user = User::factory()->create([
            'default_company_id' => $this->company->id,
            'email_verified_at' => now(),
        ]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    public function test_a_permitted_user_can_post_a_journal_over_http(): void
    {
        $user = $this->userWith(['accounting.journal.post']);

        $response = $this->actingAs($user)->post('/accounting/journals', [
            'entry_date' => Carbon::now()->toDateString(),
            'memo' => 'Test capital',
            'lines' => [
                ['account_id' => $this->acc['cash']->id, 'debit' => 100000, 'credit' => null],
                ['account_id' => $this->acc['capital']->id, 'debit' => null, 'credit' => 100000],
            ],
        ]);

        $journal = Journal::first();
        $this->assertNotNull($journal);
        $this->assertSame('posted', $journal->status);
        $response->assertRedirect(route('accounting.journals.show', $journal));
    }

    private function postedJournal(string $type = 'manual'): Journal
    {
        $user = $this->userWith(['accounting.journal.post', 'accounting.journal.view']);
        $this->actingAs($user)->post('/accounting/journals', [
            'entry_date' => Carbon::now()->toDateString(),
            'lines' => [
                ['account_id' => $this->acc['cash']->id, 'debit' => 500, 'credit' => null],
                ['account_id' => $this->acc['capital']->id, 'debit' => null, 'credit' => 500],
            ],
        ]);
        $journal = Journal::latest('id')->firstOrFail();
        if ($type !== 'manual') {
            $journal->update(['type' => $type]);
        }

        return $journal;
    }

    public function test_a_manual_voucher_can_be_undone_once_from_the_voucher_screen(): void
    {
        $journal = $this->postedJournal();
        $user = $this->userWith(['accounting.journal.post', 'accounting.journal.view']);

        $this->actingAs($user)->post("/accounting/journals/{$journal->id}/reverse")
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, Journal::where('reverses_id', $journal->id)->count());

        // A second click is refused with a plain message, not a second mirror.
        $this->actingAs($user)->post("/accounting/journals/{$journal->id}/reverse")
            ->assertSessionHas('error');
        $this->assertSame(1, Journal::where('reverses_id', $journal->id)->count());
    }

    public function test_a_voucher_posted_by_a_recurring_template_can_be_undone_here(): void
    {
        // The template keeps no per-voucher state and has no undo of its own, so
        // a mistaken or doubled recurring voucher is undone from the voucher screen.
        app(TenantManager::class)->set($this->company);
        $service = app(RecurringJournalService::class);
        $template = $service->create(
            ['name' => 'Kiraya', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => Carbon::now()->toDateString()],
            [['account_id' => $this->acc['cash']->id, 'debit' => 300], ['account_id' => $this->acc['capital']->id, 'credit' => 300]],
        );
        $journal = $service->generate($template, Carbon::now()->toDateString());
        app(TenantManager::class)->forget();
        $this->assertNotNull($journal->source_type);

        $user = $this->userWith(['accounting.journal.post', 'accounting.journal.view']);
        $this->actingAs($user)->get("/accounting/journals/{$journal->id}")
            ->assertInertia(fn ($page) => $page->where('can_reverse', true));
        $this->actingAs($user)->post("/accounting/journals/{$journal->id}/reverse")
            ->assertSessionHas('success');
        $this->assertSame(1, Journal::where('reverses_id', $journal->id)->count());
    }

    public function test_a_voucher_made_by_a_bill_cannot_be_undone_from_the_voucher_screen(): void
    {
        $journal = $this->postedJournal();
        $journal->update(['type' => 'sales_invoice', 'source_type' => 'App\\Models\\SalesInvoice', 'source_id' => 999]);
        $user = $this->userWith(['accounting.journal.post', 'accounting.journal.view']);

        $this->actingAs($user)->post("/accounting/journals/{$journal->id}/reverse")
            ->assertSessionHas('error');
        $this->assertSame(0, Journal::where('reverses_id', $journal->id)->count());

        $this->actingAs($user)->get("/accounting/journals/{$journal->id}")
            ->assertInertia(fn ($page) => $page->where('can_reverse', false));
    }

    public function test_a_dihari_voucher_cannot_be_undone_from_the_voucher_screen(): void
    {
        $journal = $this->postedJournal('wage_entry');
        $user = $this->userWith(['accounting.journal.post', 'accounting.journal.view']);

        $this->actingAs($user)->post("/accounting/journals/{$journal->id}/reverse")
            ->assertSessionHas('error');
        $this->assertSame(0, Journal::where('reverses_id', $journal->id)->count());
    }

    public function test_an_unbalanced_post_is_rejected_with_an_error(): void
    {
        $user = $this->userWith(['accounting.journal.post']);

        $response = $this->actingAs($user)->post('/accounting/journals', [
            'entry_date' => Carbon::now()->toDateString(),
            'lines' => [
                ['account_id' => $this->acc['cash']->id, 'debit' => 100000, 'credit' => null],
                ['account_id' => $this->acc['capital']->id, 'debit' => null, 'credit' => 90000],
            ],
        ]);

        $response->assertSessionHasErrors('posting');
        $this->assertSame(0, Journal::count());
    }

    public function test_a_user_without_the_ability_is_forbidden(): void
    {
        $user = $this->userWith(['accounting.journal.view']); // can view, cannot post

        $this->actingAs($user)->post('/accounting/journals', [
            'entry_date' => Carbon::now()->toDateString(),
            'lines' => [
                ['account_id' => $this->acc['cash']->id, 'debit' => 100000, 'credit' => null],
                ['account_id' => $this->acc['capital']->id, 'debit' => null, 'credit' => 100000],
            ],
        ])->assertForbidden();

        $this->assertSame(0, Journal::count());
    }
}
