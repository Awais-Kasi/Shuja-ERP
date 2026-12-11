<?php

namespace Tests\Feature;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\PurchaseBill;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PaymentHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'PYH', 'code' => 'PYH', 'base_currency' => 'PKR']);
        app(TenantManager::class)->set($this->company);

        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);

        Account::create(['company_id' => $this->company->id, 'code' => '1102', 'name' => 'Bank', 'type' => 'asset', 'control_type' => 'bank']);
        Account::create(['company_id' => $this->company->id, 'code' => '1110', 'name' => 'AR', 'type' => 'asset', 'control_type' => 'ar']);

        app(TenantManager::class)->forget();
    }

    /** @param array<int, string> $abilities */
    private function userWith(array $abilities): User
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'R', 'slug' => 'r-'.uniqid()]);
        foreach ($abilities as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'Payments'])->id);
        }
        $user = User::factory()->create(['default_company_id' => $this->company->id, 'email_verified_at' => now()]);
        $user->companies()->attach($this->company->id, ['role_id' => $role->id, 'is_default' => true]);

        return $user;
    }

    public function test_receipts_require_permission(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))->get('/sales/receipts')->assertForbidden();
        $this->actingAs($this->userWith(['sales.receipt.manage']))->get('/sales/receipts')->assertOk();
    }

    public function test_payments_require_permission(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))->get('/purchase/payments')->assertForbidden();
        $this->actingAs($this->userWith(['purchase.payment.manage']))->get('/purchase/payments')->assertOk();
    }

    public function test_recording_a_receipt_posts_a_payment(): void
    {
        app(TenantManager::class)->set($this->company);
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C1', 'name' => 'Cust', 'receivable_account_id' => Account::where('code', '1110')->value('id')]);
        $wh = Warehouse::create(['company_id' => $this->company->id, 'code' => 'FG', 'name' => 'FG', 'type' => 'warehouse']);
        $inv = SalesInvoice::create(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'warehouse_id' => $wh->id, 'number' => 'INV-1', 'invoice_date' => now()->toDateString(), 'status' => 'posted', 'subtotal' => 5000, 'tax_amount' => 0, 'total' => 5000, 'amount_paid' => 0, 'cogs_total' => 0]);
        app(TenantManager::class)->forget();

        $payload = [
            'party_id' => $customer->id, 'account_id' => Account::where('code', '1102')->value('id'),
            'payment_date' => now()->toDateString(), 'amount' => 5000,
            'allocations' => [['id' => $inv->id, 'amount' => 5000]],
        ];

        $this->actingAs($this->userWith(['sales.receipt.manage']))->post('/sales/receipts', $payload)->assertRedirect();
        $this->assertSame(1, Payment::count());
        $this->assertSame('posted', Payment::first()->status);
    }

    public function test_amount_must_be_positive(): void
    {
        app(TenantManager::class)->set($this->company);
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C2', 'name' => 'Cust', 'receivable_account_id' => Account::where('code', '1110')->value('id')]);
        app(TenantManager::class)->forget();

        $payload = ['party_id' => $customer->id, 'account_id' => Account::where('code', '1102')->value('id'), 'payment_date' => now()->toDateString(), 'amount' => 0];
        $this->actingAs($this->userWith(['sales.receipt.manage']))->post('/sales/receipts', $payload)->assertSessionHasErrors('amount');
        $this->assertSame(0, Payment::count());
    }

    private function customerWithWarehouse(string $code, ?string $phone = null): array
    {
        app(TenantManager::class)->set($this->company);
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => $code, 'name' => 'Cust '.$code, 'phone' => $phone, 'receivable_account_id' => Account::where('code', '1110')->value('id')]);
        $wh = Warehouse::firstOrCreate(['company_id' => $this->company->id, 'code' => 'FG'], ['name' => 'FG', 'type' => 'warehouse']);

        return [$customer, $wh];
    }

    private function invoice(Customer $customer, Warehouse $wh, string $number, float $total, int $daysAgo, ?string $currency = null): SalesInvoice
    {
        return SalesInvoice::create(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'warehouse_id' => $wh->id, 'number' => $number,
            'invoice_date' => now()->subDays($daysAgo)->toDateString(), 'status' => 'posted', 'currency' => $currency, 'fx_rate' => $currency ? 280 : 1,
            'subtotal' => $total, 'tax_amount' => 0, 'total' => $total, 'amount_paid' => 0, 'cogs_total' => 0]);
    }

    private function supplierWithAp(string $code): Supplier
    {
        app(TenantManager::class)->set($this->company);
        $ap = Account::firstOrCreate(['company_id' => $this->company->id, 'code' => '2110'], ['name' => 'AP', 'type' => 'liability', 'control_type' => 'ap']);

        return Supplier::create(['company_id' => $this->company->id, 'code' => $code, 'name' => 'Supp '.$code, 'phone' => '0300-7654321', 'payable_account_id' => $ap->id]);
    }

    private function bill(Supplier $supplier, string $number, float $total, int $daysAgo): PurchaseBill
    {
        return PurchaseBill::create(['company_id' => $this->company->id, 'supplier_id' => $supplier->id, 'number' => $number,
            'bill_date' => now()->subDays($daysAgo)->toDateString(), 'status' => 'posted', 'subtotal' => $total, 'tax_amount' => 0, 'total' => $total, 'amount_paid' => 0]);
    }

    private function receiptPayload(Customer $customer, float $amount, array $extra = []): array
    {
        return ['party_id' => $customer->id, 'account_id' => Account::where('code', '1102')->value('id'),
            'payment_date' => now()->toDateString(), 'amount' => $amount, ...$extra];
    }

    public function test_the_form_shows_the_khata_balance_not_only_the_open_bills(): void
    {
        [$customer, $wh] = $this->customerWithWarehouse('K1');
        $this->invoice($customer, $wh, 'INV-K1', 5000, 0);

        app(TenantManager::class)->set($this->company);
        $ar = (int) Account::where('code', '1110')->value('id');
        $sales = Account::create(['company_id' => $this->company->id, 'code' => '4100', 'name' => 'Sales', 'type' => 'income'])->id;
        $party = fn (array $side) => new LedgerLine(...[...$side, 'accountId' => $ar, 'partyType' => $customer->getMorphClass(), 'partyId' => $customer->id]);
        $engine = app(PostingEngine::class);
        $engine->post(new LedgerEntry(entryDate: now()->toDateString(), type: 'sales_invoice',
            lines: [$party(['debit' => 5000]), LedgerLine::credit($sales, 5000)]));
        // A 2,000 return lowers the Khata but never touches the bill's own balance.
        $engine->post(new LedgerEntry(entryDate: now()->toDateString(), type: 'sales_return',
            lines: [LedgerLine::debit($sales, 2000), $party(['credit' => 2000])]));
        app(TenantManager::class)->forget();

        $this->actingAs($this->userWith(['sales.receipt.manage']))
            ->get('/sales/receipts/create?party='.$customer->id)
            ->assertInertia(fn (Assert $page) => $page
                ->component('payments/create')
                ->where('partyBalances.'.$customer->id, fn ($v) => abs((float) $v - 3000) < 0.01)
                ->where('openDocuments.0.outstanding', fn ($v) => abs((float) $v - 5000) < 0.01));
    }

    public function test_auto_allocate_settles_the_oldest_invoices_first(): void
    {
        [$customer, $wh] = $this->customerWithWarehouse('C3');
        [$other] = $this->customerWithWarehouse('C4');
        $usd = $this->invoice($customer, $wh, 'INV-USD', 1000, 30, 'USD');   // oldest, but another currency
        $a = $this->invoice($customer, $wh, 'INV-A', 3000, 20);
        $b = $this->invoice($customer, $wh, 'INV-B', 5000, 5);
        $b2 = $this->invoice($customer, $wh, 'INV-B2', 4000, 5);              // same day as B, created later
        $c = $this->invoice($customer, $wh, 'INV-C', 2000, 0);
        $theirs = $this->invoice($other, $wh, 'INV-X', 9000, 40);           // another customer's bill
        app(TenantManager::class)->forget();

        $this->actingAs($this->userWith(['sales.receipt.manage']))
            ->post('/sales/receipts', $this->receiptPayload($customer, 6000, ['auto_allocate' => true]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Paisa aaya — darj ho gaya.');

        $payment = Payment::with('allocations')->sole();
        $this->assertSame('posted', $payment->status);
        $this->assertEqualsWithDelta(3000.0, (float) $a->refresh()->amount_paid, 0.001);
        $this->assertSame('paid', $a->settlementStatus());
        $this->assertEqualsWithDelta(3000.0, (float) $b->refresh()->amount_paid, 0.001);
        $this->assertSame('partial', $b->settlementStatus());
        $this->assertEqualsWithDelta(0.0, (float) $b2->refresh()->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $c->refresh()->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $usd->refresh()->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $theirs->refresh()->amount_paid, 0.001);
        $this->assertCount(2, $payment->allocations);
        $this->assertEqualsWithDelta(0.0, $payment->unappliedAmount(), 0.001);
    }

    public function test_auto_allocate_keeps_the_remainder_as_an_advance(): void
    {
        [$customer, $wh] = $this->customerWithWarehouse('C5');
        $a = $this->invoice($customer, $wh, 'INV-A5', 3000, 10);
        $b = $this->invoice($customer, $wh, 'INV-B5', 2000, 1);
        app(TenantManager::class)->forget();

        $this->actingAs($this->userWith(['sales.receipt.manage']))
            ->post('/sales/receipts', $this->receiptPayload($customer, 8000, ['auto_allocate' => true]))
            ->assertRedirect();

        $payment = Payment::with('allocations')->sole();
        $this->assertSame('paid', $a->refresh()->settlementStatus());
        $this->assertSame('paid', $b->refresh()->settlementStatus());
        $this->assertEqualsWithDelta(3000.0, $payment->unappliedAmount(), 0.001); // advance (peshgi)
        $this->assertEqualsWithDelta(8000.0, (float) $payment->amount, 0.001);
        $this->assertSame('Gahak se paisa aaya '.$payment->number, $payment->journal->memo);
    }

    public function test_supplier_payment_auto_allocates_the_oldest_bills_first(): void
    {
        $supplier = $this->supplierWithAp('S1');
        $old = $this->bill($supplier, 'BILL-OLD', 4000, 10);
        $new = $this->bill($supplier, 'BILL-NEW', 6000, 2);
        app(TenantManager::class)->forget();

        $this->actingAs($this->userWith(['purchase.payment.manage']))
            ->post('/purchase/payments', [
                'party_id' => $supplier->id, 'account_id' => Account::where('code', '1102')->value('id'),
                'payment_date' => now()->toDateString(), 'amount' => 7000, 'auto_allocate' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Paisa diya — darj ho gaya.');

        $payment = Payment::sole();
        $this->assertSame('pay', $payment->direction);
        $this->assertSame('paid', $old->refresh()->settlementStatus());
        $this->assertEqualsWithDelta(3000.0, (float) $new->refresh()->amount_paid, 0.001);
        $this->assertSame('partial', $new->settlementStatus());
        $this->assertEqualsWithDelta(0.0, $payment->load('allocations')->unappliedAmount(), 0.001);
    }

    public function test_manual_allocation_is_unchanged_and_wins_over_auto_allocate(): void
    {
        [$customer, $wh] = $this->customerWithWarehouse('C6');
        $old = $this->invoice($customer, $wh, 'INV-O6', 3000, 10);
        $new = $this->invoice($customer, $wh, 'INV-N6', 2000, 1);
        app(TenantManager::class)->forget();
        $user = $this->userWith(['sales.receipt.manage']);

        // The user picked the newest bill by hand: only that bill is settled.
        $this->actingAs($user)->post('/sales/receipts', $this->receiptPayload($customer, 2000, [
            'auto_allocate' => true, 'allocations' => [['id' => $new->id, 'amount' => 2000]],
        ]))->assertRedirect();
        $this->assertSame('paid', $new->refresh()->settlementStatus());
        $this->assertSame('unpaid', $old->refresh()->settlementStatus());

        // No flag and no allocations = today's behaviour: the whole amount sits on account.
        $this->actingAs($user)->post('/sales/receipts', $this->receiptPayload($customer, 1000))->assertRedirect();
        $onAccount = Payment::with('allocations')->latest('id')->first();
        $this->assertCount(0, $onAccount->allocations);
        $this->assertEqualsWithDelta(1000.0, $onAccount->unappliedAmount(), 0.001);
        $this->assertSame('unpaid', $old->refresh()->settlementStatus());
    }

    public function test_receipt_route_cannot_reverse_or_show_a_supplier_payment(): void
    {
        $supplier = $this->supplierWithAp('S2');
        app(TenantManager::class)->forget();
        $both = $this->userWith(['sales.receipt.manage', 'purchase.payment.manage']);

        $this->actingAs($both)->post('/purchase/payments', [
            'party_id' => $supplier->id, 'account_id' => Account::where('code', '1102')->value('id'),
            'payment_date' => now()->toDateString(), 'amount' => 500,
        ])->assertRedirect();
        $payment = Payment::sole();

        $this->actingAs($this->userWith(['sales.receipt.manage']))
            ->post("/sales/receipts/{$payment->id}/reverse")->assertNotFound();
        $this->actingAs($both)->post("/sales/receipts/{$payment->id}/reverse")->assertNotFound();
        $this->actingAs($both)->get("/sales/receipts/{$payment->id}")->assertNotFound();
        $this->assertSame('posted', $payment->refresh()->status);

        // Its own route still reverses it.
        $this->actingAs($both)->post("/purchase/payments/{$payment->id}/reverse")
            ->assertRedirect()
            ->assertSessionHas('success', 'Entry wapas ho gayi.');
        $this->assertSame('reversed', $payment->refresh()->status);
    }

    public function test_reversing_a_receipt_reopens_its_bills_with_an_urdu_message(): void
    {
        [$customer, $wh] = $this->customerWithWarehouse('C7', '0300-1234567');
        $inv = $this->invoice($customer, $wh, 'INV-7', 4000, 3);
        app(TenantManager::class)->forget();
        $user = $this->userWith(['sales.receipt.manage']);

        $this->actingAs($user)->post('/sales/receipts', $this->receiptPayload($customer, 4000, ['auto_allocate' => true]))->assertRedirect();
        $payment = Payment::sole();
        $this->assertSame('paid', $inv->refresh()->settlementStatus());

        $this->actingAs($user)->get("/sales/receipts/{$payment->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('payments/show')
                ->where('payment.party_name', 'Cust C7')
                ->where('payment.party_phone', '0300-1234567')
                ->where('payment.allocations.0.document', 'INV-7')
                ->where('payment.allocations.0.document_id', $inv->id),
            );

        $this->actingAs($user)->post("/sales/receipts/{$payment->id}/reverse")
            ->assertRedirect()
            ->assertSessionHas('success', 'Entry wapas ho gayi — bills dobara khul gaye.');
        $this->assertSame('unpaid', $inv->refresh()->settlementStatus());
    }

    public function test_receipts_list_is_paginated_and_names_the_settled_bills(): void
    {
        [$customer, $wh] = $this->customerWithWarehouse('C8');
        $inv = $this->invoice($customer, $wh, 'INV-8', 100, 1);
        app(TenantManager::class)->forget();
        $user = $this->userWith(['sales.receipt.manage']);

        $this->actingAs($user)->post('/sales/receipts', $this->receiptPayload($customer, 100, ['auto_allocate' => true]))->assertRedirect();

        $this->actingAs($user)->get('/sales/receipts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('payments/index')
                ->where('payments.current_page', 1)
                ->where('payments.data.0.documents', ['INV-8'])
                ->where('payments.data.0.account', 'Bank'),
            );
    }
}
