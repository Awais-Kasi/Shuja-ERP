<?php

namespace Tests\Feature;

use App\Companies\CompanyProvisioner;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * v1.13: a Nai Kharcha can be changed ("Badlein") — the old one is undone on
 * its own day and the corrected one posted in its place — and "Wapas" is easy
 * to reach (after saving, from Aaj ka Hisaab and from the voucher screen).
 */
class ExpenseEditTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        // Mid-month, so "earlier this month" and "last month" both exist in the year.
        $this->travelTo(Carbon::create(2026, 12, 17, 10));

        $this->seed(PermissionSeeder::class);
        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->company = app(CompanyProvisioner::class)->provision([
            'name' => 'Makran Industries', 'code' => 'MAK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7,
        ], $this->owner);
        $this->owner->refresh();
    }

    public function test_saving_a_kharcha_opens_saare_kharchay_with_badlein_and_wapas(): void
    {
        $this->kharcha(['amount' => 1500])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Badlein'));

        // An older kharcha opens the list on its own month.
        $this->kharcha(['expense_date' => '2026-11-20'])
            ->assertRedirect(route('expense.index', ['from' => '2026-11-01', 'to' => '2026-12-17']));
    }

    public function test_the_badlein_form_comes_filled_with_the_kharcha(): void
    {
        $bank = $this->newBank('HBL');
        $this->kharcha(['category' => 'bijli', 'amount' => 4200, 'account_id' => $bank, 'expense_date' => '2026-12-05', 'paid_to' => 'WAPDA', 'note' => 'Nov ka bill']);
        $journal = $this->lastExpense();

        $this->actingAs($this->owner)->get("/expenses/{$journal->id}/edit")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('expense/create')
                ->where('editing.id', $journal->id)
                ->where('editing.number', $journal->number)
                ->where('editing.category', 'bijli')
                ->where('editing.amount', 4200)
                ->where('editing.account_id', $bank)
                ->where('editing.expense_date', '2026-12-05')
                ->where('editing.paid_to', 'WAPDA')
                ->where('editing.note', 'Nov ka bill'));

        // Without a paid-to name the note still comes back whole.
        $this->kharcha(['category' => 'deegar', 'note' => 'Chai — mehmaan']);
        $this->actingAs($this->owner)->get('/expenses/'.$this->lastExpense()->id.'/edit')
            ->assertInertia(fn ($page) => $page
                ->where('editing.category', 'deegar')
                ->where('editing.paid_to', '')
                ->where('editing.note', 'Chai — mehmaan'));
    }

    public function test_badlein_undoes_the_old_kharcha_on_its_day_and_posts_the_corrected_one(): void
    {
        $cash = $this->acc('1101');
        $bank = $this->newBank('Meezan');
        $this->kharcha(['category' => 'kiraya', 'amount' => 5000, 'expense_date' => '2026-12-05', 'paid_to' => 'Malik']);
        $old = $this->lastExpense();

        $this->actingAs($this->owner)->put("/expenses/{$old->id}", [
            'category' => 'transport', 'amount' => 3200, 'account_id' => $bank,
            'expense_date' => '2026-12-06', 'paid_to' => 'Rickshaw', 'note' => 'Maal lana',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, $old->number));

        // The old one is undone on its own day — that day comes out clean.
        $reversal = Journal::acrossCompanies()->where('reverses_id', $old->id)->firstOrFail();
        $this->assertSame('2026-12-05', $reversal->entry_date->toDateString());

        // The corrected one stands in its place and points back at it.
        $new = $this->lastExpense();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('2026-12-06', $new->entry_date->toDateString());
        $this->assertSame($old->getMorphClass(), $new->source_type);
        $this->assertSame($old->id, (int) $new->source_id);
        $this->assertSame('Rickshaw', $new->reference);
        $this->assertStringContainsString('Maal lana', (string) $new->memo);

        $this->assertSame(0.0, $this->balance($cash));
        $this->assertSame(0.0, $this->balance($this->acc('6200')));
        $this->assertSame(-3200.0, $this->balance($bank));
        $this->assertSame(3200.0, $this->balance($this->acc('6400')));

        // Saare Kharchay: the total counts only the corrected one; each row says what happened.
        $props = $this->actingAs($this->owner)->get('/expenses')->viewData('page')['props'];
        $this->assertSame(3200.0, (float) $props['total']);
        $rows = collect($props['rows']['data'])->keyBy('id');
        $this->assertSame($new->number, $rows[$old->id]['replaced_by']);
        $this->assertNotNull($rows[$old->id]['reversed_by']);
        $this->assertSame($old->number, $rows[$new->id]['replaces']);
        $this->assertNull($rows[$new->id]['reversed_by']);

        // The day book of the old day no longer shows any kharcha.
        $day = $this->actingAs($this->owner)->get('/day-book?date=2026-12-05')->viewData('page')['props']['summary'];
        $this->assertSame(0.0, (float) $day['expenses']);
        $this->assertSame(0.0, (float) $day['cash_out']);
    }

    public function test_a_corrected_kharcha_can_be_changed_again_and_undone(): void
    {
        $this->kharcha(['amount' => 1000]);
        $first = $this->lastExpense();
        $this->actingAs($this->owner)->put("/expenses/{$first->id}", $this->payload(['amount' => 1100]))->assertSessionHasNoErrors();
        $second = $this->lastExpense();
        $this->actingAs($this->owner)->put("/expenses/{$second->id}", $this->payload(['amount' => 1200]))->assertSessionHasNoErrors();
        $third = $this->lastExpense();

        $this->assertSame(-1200.0, $this->balance($this->acc('1101')));
        $this->actingAs($this->owner)->post("/expenses/{$third->id}/reverse")->assertSessionHas('success');
        $this->assertSame(0.0, $this->balance($this->acc('1101')));

        // From the voucher screen too (a corrected kharcha points at the old one).
        $this->kharcha(['amount' => 700]);
        $a = $this->lastExpense();
        $this->actingAs($this->owner)->put("/expenses/{$a->id}", $this->payload(['amount' => 750]))->assertSessionHasNoErrors();
        $b = $this->lastExpense();
        $this->actingAs($this->owner)->get("/accounting/journals/{$b->id}")
            ->assertInertia(fn ($page) => $page->where('can_reverse', true)->where('edit_url', "/expenses/{$b->id}/edit"));
        $this->actingAs($this->owner)->post("/accounting/journals/{$b->id}/reverse")->assertSessionHas('success');
        $this->assertSame(0.0, $this->balance($this->acc('1101')));
    }

    public function test_saving_badlein_without_a_change_posts_nothing(): void
    {
        $this->kharcha(['amount' => 900, 'paid_to' => 'Ali', 'note' => 'Petrol']);
        $journal = $this->lastExpense();
        $count = Journal::acrossCompanies()->count();

        $this->actingAs($this->owner)->put("/expenses/{$journal->id}", $this->payload(['amount' => '900.00', 'paid_to' => 'Ali', 'note' => 'Petrol']))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Kuch tabdeel nahi'));
        $this->assertSame($count, Journal::acrossCompanies()->count());
    }

    public function test_only_a_standing_kharcha_can_be_changed(): void
    {
        $manual = $this->fundAndGet();
        $this->kharcha();
        $journal = $this->lastExpense();
        $this->actingAs($this->owner)->post("/expenses/{$journal->id}/reverse")->assertSessionHas('success');
        $reversal = Journal::acrossCompanies()->where('reverses_id', $journal->id)->firstOrFail();
        $count = Journal::acrossCompanies()->count();

        // Already undone.
        $this->actingAs($this->owner)->get("/expenses/{$journal->id}/edit")
            ->assertRedirect(route('expense.index'))->assertSessionHas('error', fn ($m) => str_contains($m, 'pehle hi wapas'));
        $this->actingAs($this->owner)->put("/expenses/{$journal->id}", $this->payload(['amount' => 50]))
            ->assertSessionHas('error');

        // The ulta voucher itself, and a voucher that is not a kharcha.
        foreach ([$reversal, $manual] as $other) {
            $this->actingAs($this->owner)->get("/expenses/{$other->id}/edit")->assertSessionHas('error');
            $this->actingAs($this->owner)->put("/expenses/{$other->id}", $this->payload(['amount' => 50]))->assertSessionHas('error');
        }
        $this->assertSame($count, Journal::acrossCompanies()->count());
    }

    public function test_badlein_is_all_or_nothing(): void
    {
        $this->kharcha(['amount' => 2500, 'expense_date' => '2026-12-05']);
        $old = $this->lastExpense();

        // Lock November: the corrected date cannot be posted, so the old one must stay.
        AccountingPeriod::acrossCompanies()->where('company_id', $this->company->id)
            ->whereDate('starts_on', '2026-11-01')->update(['status' => 'locked']);
        $count = Journal::acrossCompanies()->count();

        $this->actingAs($this->owner)->put("/expenses/{$old->id}", $this->payload(['amount' => 2600, 'expense_date' => '2026-11-15']))
            ->assertSessionHasErrors('posting');
        $this->assertSame($count, Journal::acrossCompanies()->count());
        $this->assertFalse(Journal::acrossCompanies()->where('reverses_id', $old->id)->exists());
        $this->assertSame(-2500.0, $this->balance($this->acc('1101')));
    }

    public function test_wapas_is_dated_on_the_kharcha_day_unless_that_month_is_locked(): void
    {
        $this->kharcha(['expense_date' => '2026-12-03']);
        $open = $this->lastExpense();
        $this->actingAs($this->owner)->post("/expenses/{$open->id}/reverse")->assertSessionHas('success');
        $this->assertSame('2026-12-03', Journal::acrossCompanies()->where('reverses_id', $open->id)->firstOrFail()->entry_date->toDateString());

        // November is band (locked): the ulta voucher goes on today instead.
        $this->kharcha(['expense_date' => '2026-11-20']);
        $old = $this->lastExpense();
        AccountingPeriod::acrossCompanies()->where('company_id', $this->company->id)
            ->whereDate('starts_on', '2026-11-01')->update(['status' => 'locked']);
        $this->actingAs($this->owner)->post("/expenses/{$old->id}/reverse")->assertSessionHas('success');
        $this->assertSame('2026-12-17', Journal::acrossCompanies()->where('reverses_id', $old->id)->firstOrFail()->entry_date->toDateString());
    }

    public function test_aaj_ka_hisaab_and_the_voucher_screen_lead_to_badlein(): void
    {
        $this->kharcha(['amount' => 800]);
        $journal = $this->lastExpense();
        $today = '2026-12-17';

        $vouchers = collect($this->actingAs($this->owner)->get('/day-book')->viewData('page')['props']['vouchers'])->keyBy('id');
        $this->assertSame("/expenses?from={$today}&to={$today}", $vouchers[$journal->id]['url']);

        $this->actingAs($this->owner)->get("/accounting/journals/{$journal->id}")
            ->assertInertia(fn ($page) => $page
                ->where('edit_url', "/expenses/{$journal->id}/edit")
                // Not a bill / raseed: no "Asal bill kholein" button.
                ->where('source_url', null));

        // The ulta voucher opens the same list.
        $this->actingAs($this->owner)->post("/expenses/{$journal->id}/reverse");
        $reversal = Journal::acrossCompanies()->where('reverses_id', $journal->id)->firstOrFail();
        $vouchers = collect($this->actingAs($this->owner)->get('/day-book')->viewData('page')['props']['vouchers'])->keyBy('id');
        $this->assertSame("/expenses?from={$today}&to={$today}", $vouchers[$reversal->id]['url']);
        $this->actingAs($this->owner)->get("/accounting/journals/{$journal->id}")
            ->assertInertia(fn ($page) => $page->where('edit_url', null));
    }

    public function test_badlein_needs_the_kharcha_permission_and_stays_inside_the_business(): void
    {
        $this->kharcha();
        $journal = $this->lastExpense();

        $viewer = $this->userWith(['accounting.report.view', 'accounting.journal.view']);
        $this->actingAs($viewer)->get("/expenses/{$journal->id}/edit")->assertForbidden();
        $this->actingAs($viewer)->put("/expenses/{$journal->id}", $this->payload())->assertForbidden();
        $this->actingAs($viewer)->get("/accounting/journals/{$journal->id}")
            ->assertInertia(fn ($page) => $page->where('edit_url', null));
        $vouchers = collect($this->actingAs($viewer)->get('/day-book')->viewData('page')['props']['vouchers'])->keyBy('id');
        $this->assertNull($vouchers[$journal->id]['url']);

        // Another business's owner cannot open or change it.
        $stranger = User::factory()->create(['email_verified_at' => now()]);
        app(CompanyProvisioner::class)->provision([
            'name' => 'Doosra', 'code' => 'DOS', 'base_currency' => 'PKR', 'fiscal_start_month' => 7,
        ], $stranger);
        $stranger->refresh();
        $this->actingAs($stranger)->get("/expenses/{$journal->id}/edit")->assertNotFound();
        $this->actingAs($stranger)->put("/expenses/{$journal->id}", $this->payload())->assertNotFound();
        $this->assertFalse(Journal::acrossCompanies()->where('reverses_id', $journal->id)->exists());
    }

    // ------------------------------------------------------------- helpers

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'category' => 'transport', 'amount' => 1000, 'account_id' => $this->acc('1101'),
            'expense_date' => '2026-12-17', 'paid_to' => null, 'note' => null,
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function kharcha(array $overrides = [])
    {
        return $this->actingAs($this->owner)->post('/expense', $this->payload($overrides))->assertSessionHasNoErrors();
    }

    private function lastExpense(): Journal
    {
        return Journal::acrossCompanies()->where('company_id', $this->company->id)
            ->where('type', 'expense')->orderByDesc('id')->firstOrFail();
    }

    private function fundAndGet(): Journal
    {
        $this->actingAs($this->owner)->post('/accounting/journals', [
            'entry_date' => '2026-12-17', 'memo' => 'Shuruaati paisa',
            'lines' => [
                ['account_id' => $this->acc('1101'), 'debit' => 1000],
                ['account_id' => $this->acc('3100'), 'credit' => 1000],
            ],
        ])->assertSessionHasNoErrors();

        return Journal::acrossCompanies()->where('type', 'manual')->firstOrFail();
    }

    private function acc(string $code): int
    {
        return (int) Account::acrossCompanies()->where('company_id', $this->company->id)->where('code', $code)->value('id');
    }

    private function newBank(string $name): int
    {
        $this->actingAs($this->owner)->postJson('/bank-accounts/quick', ['kind' => 'bank', 'name' => $name])->assertSuccessful();

        return (int) Account::acrossCompanies()->where('company_id', $this->company->id)->where('name', $name)->value('id');
    }

    private function balance(int $accountId): float
    {
        return round((float) DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')->where('l.account_id', $accountId)
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    /** @param  list<string>  $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'T'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }
}
