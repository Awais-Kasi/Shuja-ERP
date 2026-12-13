<?php

namespace Tests\Feature\Audit;

use App\Companies\CompanyProvisioner;
use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * QA audit — Sales and money coming in.
 * STATUS (v1.11.0): every bug in this file is FIXED — the tests now guard against
 * regressions and must stay green. Each asserts the correct behaviour; its
 * docblock still describes what used to go wrong.
 *
 * The bugs fixed in the sales fix pass (2, 3, 5, 8-11, 13, 14) moved to
 * tests/Feature/SalesAuditFixesTest.php; what is left here belongs to the
 * money-core fixes (receipts, cancel undo, aging, posting-date guard).
 */
class SalesAuditTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    private User $owner;

    private User $otherOwner;

    private Warehouse $warehouse;

    private Item $item;

    private Item $item2;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->seed(PermissionSeeder::class);

        // Two real companies, provisioned exactly like Admin > Naya Kaarobar does.
        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->company = app(CompanyProvisioner::class)->provision(
            ['name' => 'Makran', 'code' => 'MK', 'base_currency' => 'PKR', 'fiscal_start_month' => 7], $this->owner);
        $this->otherOwner = User::factory()->create(['email_verified_at' => now()]);
        $this->other = app(CompanyProvisioner::class)->provision(
            ['name' => 'Other', 'code' => 'OT', 'base_currency' => 'PKR', 'fiscal_start_month' => 7], $this->otherOwner);
        $this->owner->refresh();
        $this->otherOwner->refresh();

        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $this->warehouse = Warehouse::create(['code' => 'MAIN', 'name' => 'Main Godown']);
        $this->item = $this->makeItem('BAG', 'Shopping Bag', 300);
        $this->item2 = $this->makeItem('ROLL', 'Poly Roll', 500);
        $this->customer = Customer::create(['code' => 'C1', 'name' => 'Akram', 'phone' => '0300-1234567']);
        app(InventoryService::class)->receive($this->item, $this->warehouse, 100, 100);
        app(InventoryService::class)->receive($this->item2, $this->warehouse, 100, 200);
        $tenant->forget();
    }

    private function makeItem(string $code, string $name, float $price, string $type = 'finished_good'): Item
    {
        $id = fn (string $c) => Account::where('code', $c)->value('id');

        // Same flags + accounts the Maal screen (ItemController + items.tsx) gives.
        return Item::create([
            'code' => $code, 'name' => $name, 'type' => $type,
            'tracks_inventory' => $type !== 'service', 'is_purchasable' => true, 'is_sellable' => true,
            'inventory_account_id' => $type === 'service' ? null : $id('1123'),
            'income_account_id' => $id('4100'), 'cogs_account_id' => $id('5100'),
            'sale_price' => $price,
        ]);
    }

    private function acc(string $code, ?Company $company = null): int
    {
        return (int) Account::acrossCompanies()->where('company_id', ($company ?? $this->company)->id)->where('code', $code)->value('id');
    }

    /** Net (debit − credit, base) of an account in company A, optionally for one party. */
    private function gl(string $code, ?object $party = null): float
    {
        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')
            ->where('l.account_id', $this->acc($code))
            ->when($party, fn ($q) => $q->where('l.party_type', $party->getMorphClass())->where('l.party_id', $party->id))
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    private function today(): string
    {
        return Carbon::now()->toDateString();
    }

    private function quickSale(array $lines, ?float $received = null, ?Customer $customer = null, ?string $date = null): SalesInvoice
    {
        $this->actingAs($this->owner)->post('/sales/quick', array_filter([
            'customer_id' => ($customer ?? $this->customer)->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $date ?? $this->today(),
            'lines' => $lines,
            'amount_received' => $received,
            'account_id' => $received !== null ? $this->acc('1101') : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();

        return SalesInvoice::acrossCompanies()->orderByDesc('id')->firstOrFail();
    }

    private function receipt(float $amount, array $extra = []): void
    {
        $this->actingAs($this->owner)->post('/sales/receipts', array_merge([
            'party_id' => $this->customer->id, 'account_id' => $this->acc('1101'),
            'payment_date' => $this->today(), 'amount' => $amount, 'auto_allocate' => true,
        ], $extra))->assertSessionHasNoErrors();
    }

    private function props($response): array
    {
        return $response->viewData('page')['props'];
    }

    // =====================================================================
    // BUG: cancel's default-ticked "Raseed ... bhi wapas karein" reverses an
    // unrelated, older advance receipt (for MORE than the bill).
    // =====================================================================
    public function test_bug_cancel_default_undo_wipes_an_older_advance_receipt(): void
    {
        // A month-old style advance: Rs 5,000 paid before any bill exists.
        $this->receipt(5000);
        $this->assertSame(5000.0, $this->gl('1101'));

        // A Rs 1,500 credit sale — AdvanceApplier ties 1,500 of that advance to it.
        $invoice = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]]);
        $this->assertSame(0.0, $invoice->fresh()->balanceDue());

        // The bill page offers that 5,000 receipt as "only this bill" — the dialog
        // ticks "Raseed RCV-00001 bhi wapas karein" by default.
        $page = $this->props($this->actingAs($this->owner)->get("/sales/invoices/{$invoice->id}"));
        $this->assertFalse($page['invoice']['payments'][0]['only_this_bill'],
            'A receipt made before the bill (and larger than it) must not be offered as "this bill\'s own" receipt.');

        // Owner presses Cancel with the default choice.
        $this->actingAs($this->owner)->post("/sales/invoices/{$invoice->id}/cancel", ['undo_receipts' => true]);

        // Correct: the bill is undone; the genuine Rs 5,000 advance stays.
        $this->assertSame('posted', Payment::acrossCompanies()->first()->status, 'The real Rs 5,000 advance receipt must not be reversed.');
        $this->assertSame(5000.0, $this->gl('1101'), 'Cash in hand must still hold the advance.');
    }

    // =====================================================================
    // BUG: Bill "Baqi" / aged receivables drift from the Khata after a credit
    // that is not a receipt (return on a paid bill) — the gahak owes nothing
    // but a bill stays open forever and shows as overdue.
    // =====================================================================
    public function test_bug_open_bill_and_aging_disagree_with_khata_after_return_credit(): void
    {
        // Bill 1: 5 × 300 = 1,500 paid in cash. 1 piece comes back → Rs 300 credit.
        $first = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]], 1500);
        $this->actingAs($this->owner)->post('/sales/returns', [
            'customer_id' => $this->customer->id, 'sales_invoice_id' => $first->id,
            'warehouse_id' => $this->warehouse->id, 'return_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'sales_invoice_line_id' => $first->lines()->first()->id, 'quantity' => 1, 'rate' => 300]],
        ])->assertSessionHasNoErrors();

        // Bill 2 on credit: 1,500. Khata = 1,200. Gahak pays "Poora baqi" = 1,200.
        $second = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]]);
        $form = $this->props($this->actingAs($this->owner)->get('/sales/receipts/create'));
        $khata = (float) ((array) $form['partyBalances'])[$this->customer->id];
        $this->assertSame(1200.0, $khata);
        $this->receipt($khata);

        $this->assertSame(0.0, $this->gl('1110', $this->customer), 'Khata: nothing owed.');
        $this->assertSame(0.0, round($second->fresh()->balanceDue(), 2), 'But bill 2 still shows Baqi.');

        $aging = $this->props($this->actingAs($this->owner)->get('/reports/aged-receivables'))['report'];
        $this->assertSame(0.0, (float) $aging['totals']['total'], 'Aged receivables shows money due from a gahak whose Khata is zero.');
    }

    // =====================================================================
    // BUG: Nai Bikri "Poora" on a bill whose total has more than 2 decimals
    // (KG / fractional quantities) — the cash is NOT recorded.
    // =====================================================================
    public function test_bug_quick_sale_full_payment_fails_when_total_has_sub_paisa(): void
    {
        // 0.125 kg × 333 = 41.625. The "Poora" button fills total.toFixed(2) = "41.63".
        $this->actingAs($this->owner)->post('/sales/quick', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $this->today(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => 0.125, 'rate' => 333]],
            'amount_received' => 41.63, 'account_id' => $this->acc('1101'),
        ])->assertSessionMissing('error'); // today: "...sirf 41.63 baqi hai, aap 41.63 laga rahe hain"

        $invoice = SalesInvoice::acrossCompanies()->firstOrFail();
        $this->assertSame(41.63, $this->gl('1101'), 'The cash taken must be in Cash in Hand.');
        $this->assertSame(0, Payment::acrossCompanies()->where('status', 'draft')->count(), 'No half-made draft receipt may be left behind.');
        $this->assertLessThan(0.0001, $invoice->fresh()->balanceDue());
    }

    // =====================================================================
    // BUG: aged receivables "as of" a past date uses TODAY's payments, so a bill
    // that was open on that date vanishes once it is paid later.
    // =====================================================================
    public function test_bug_aged_receivables_as_of_past_date_ignores_payment_dates(): void
    {
        $tenDaysAgo = Carbon::now()->subDays(10)->toDateString();
        $fiveDaysAgo = Carbon::now()->subDays(5)->toDateString();
        $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]], null, null, $tenDaysAgo);
        $this->receipt(1500); // paid today

        $aging = $this->props($this->actingAs($this->owner)->get('/reports/aged-receivables?as_of='.$fiveDaysAgo))['report'];
        $this->assertSame(1500.0, (float) $aging['totals']['total'], 'On that date the gahak owed 1,500 (the Khata as of that date says so).');
    }

    // =====================================================================
    // BUG: when one Paisa Aaya is tied to the bill twice (a typed part + the
    // auto-applied advance), the cancel dialog lists it twice and Cancel with
    // the default "Raseed ... bhi wapas karein" fails: "pehle hi wapas ho chuki".
    // =====================================================================
    public function test_bug_cancel_fails_when_one_receipt_has_two_allocations_on_the_bill(): void
    {
        // Bill B: 1,500 on credit.
        $b = $this->quickSale([['item_id' => $this->item->id, 'quantity' => 5, 'rate' => 300]]);
        // Gahak pays 1,500; the owner types 500 against bill B, the rest stays advance.
        $this->receipt(1500, ['auto_allocate' => false, 'allocations' => [['id' => $b->id, 'amount' => 500]]]);
        // Next bill C — AdvanceApplier puts the 1,000 advance on the oldest open bill (B).
        $this->quickSale([['item_id' => $this->item->id, 'quantity' => 2, 'rate' => 300]]);
        $this->assertSame(1500.0, (float) $b->fresh()->amount_paid);

        $page = $this->props($this->actingAs($this->owner)->get("/sales/invoices/{$b->id}"));
        // Today: [{RCV-00001, 500}, {RCV-00001, 1000}] → "Raseed RCV-00001, RCV-00001 bhi wapas karein".
        $this->assertCount(1, collect($page['invoice']['payments'])->pluck('id')->unique());
        $this->assertCount(1, $page['invoice']['payments'], 'One receipt should be listed once.');

        $this->actingAs($this->owner)->post("/sales/invoices/{$b->id}/cancel", ['undo_receipts' => true])
            ->assertSessionMissing('error'); // today: "Yeh entry pehle hi wapas ho chuki hai."
        $this->assertSame('cancelled', $b->fresh()->status);
    }

    // =====================================================================
    // BUG (low): a year typo on Nai Bikri (2027 for 2026) is accepted — the
    // next fiscal year is opened by itself and the sale is posted a year ahead.
    // =====================================================================
    public function test_bug_quick_sale_accepts_a_date_a_year_ahead(): void
    {
        $nextYear = Carbon::now()->addYear()->toDateString();

        $this->actingAs($this->owner)->post('/sales/quick', [
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'invoice_date' => $nextYear,
            'lines' => [['item_id' => $this->item->id, 'quantity' => 1, 'rate' => 300]],
        ])->assertSessionHasErrors(); // the PostingEngine guard reports it under 'posting'

        $this->assertSame(0, SalesInvoice::acrossCompanies()->where('status', 'posted')->count());
    }
}
