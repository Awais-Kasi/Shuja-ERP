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
use App\Payments\PaymentService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportsHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'RPH', 'code' => 'RPH', 'base_currency' => 'PKR']);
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

    public function test_aging_reports_need_report_view(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))->get('/reports/aged-receivables')->assertForbidden();
        $this->actingAs($this->userWith(['accounting.report.view']))->get('/reports/aged-receivables')->assertOk();
        $this->actingAs($this->userWith(['accounting.report.view']))->get('/reports/aged-payables')->assertOk();
        $this->actingAs($this->userWith(['accounting.report.view']))->get('/reports/sales-tax')->assertOk();
    }

    public function test_inventory_reports_need_valuation_view(): void
    {
        $this->actingAs($this->userWith(['dashboard.view']))->get('/reports/inventory-valuation')->assertForbidden();
        $this->actingAs($this->userWith(['inventory.valuation.view']))->get('/reports/inventory-valuation')->assertOk();
        $this->actingAs($this->userWith(['inventory.valuation.view']))->get('/reports/stock-aging')->assertOk();
    }

    /** An open period plus the accounts a Khata needs; leaves the tenant set. */
    private function bootLedger(): void
    {
        app(TenantManager::class)->set($this->company);
        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);
        foreach ([['1102', 'Bank', 'asset', 'bank'], ['1110', 'AR', 'asset', 'ar'], ['2110', 'AP', 'liability', 'ap'], ['3100', 'Capital', 'equity', null], ['4100', 'Sales', 'income', null], ['5100', 'Purchases', 'expense', null]] as [$code, $name, $type, $control]) {
            Account::create(['company_id' => $this->company->id, 'code' => $code, 'name' => $name, 'type' => $type, 'control_type' => $control]);
        }
    }

    private function acct(string $code): int
    {
        return (int) Account::where('code', $code)->value('id');
    }

    private function pay(string $direction, Customer|Supplier $party, float $amount): Payment
    {
        $payment = Payment::create([
            'company_id' => $this->company->id, 'direction' => $direction,
            'party_type' => $party->getMorphClass(), 'party_id' => $party->id,
            'payment_date' => now()->toDateString(), 'account_id' => $this->acct('1102'), 'amount' => $amount, 'status' => 'draft',
        ]);

        return app(PaymentService::class)->post($payment, autoAllocate: true);
    }

    /** A sale bill, a receipt that settles it (plus an advance), a reversed receipt and an opening entry. */
    private function customerKhata(): array
    {
        $this->bootLedger();
        $customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C1', 'name' => 'Akram', 'phone' => '0300-1112223', 'receivable_account_id' => $this->acct('1110')]);
        $wh = Warehouse::create(['company_id' => $this->company->id, 'code' => 'FG', 'name' => 'FG', 'type' => 'warehouse']);
        $invoice = SalesInvoice::create(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'warehouse_id' => $wh->id, 'number' => 'INV-1',
            'invoice_date' => now()->toDateString(), 'status' => 'posted', 'subtotal' => 5000, 'tax_amount' => 0, 'total' => 5000, 'amount_paid' => 0, 'cogs_total' => 0]);
        app(PostingEngine::class)->post(new LedgerEntry(entryDate: now()->toDateString(), type: 'sales_invoice', source: $invoice, lines: [
            new LedgerLine($this->acct('1110'), debit: 5000, description: 'Bill INV-1', partyType: $customer->getMorphClass(), partyId: $customer->id),
            LedgerLine::credit($this->acct('4100'), 5000),
        ]));

        $receipt = $this->pay('receive', $customer, 6000);   // 5,000 settles INV-1, 1,000 advance — two legs
        $wrong = $this->pay('receive', $customer, 1000);
        app(PaymentService::class)->reverse($wrong);           // its mirror journal has no source of its own

        app(PostingEngine::class)->post(new LedgerEntry(entryDate: now()->toDateString(), type: 'manual', lines: [
            new LedgerLine($this->acct('1110'), debit: 700, description: 'Purana baqaya', partyType: $customer->getMorphClass(), partyId: $customer->id),
            LedgerLine::credit($this->acct('3100'), 700),
        ]));
        app(TenantManager::class)->forget();

        return [$customer, $invoice, $receipt, $wrong];
    }

    public function test_customer_khata_rows_open_their_bill_or_receipt(): void
    {
        [$customer, $invoice, $receipt, $wrong] = $this->customerKhata();

        $this->actingAs($this->userWith(['sales.order.manage', 'sales.invoice.post', 'sales.receipt.manage']))
            ->get("/sales/customer-ledger/{$customer->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/customer-statement')
                ->where('party.phone', '0300-1112223')
                ->has('rows', 5)
                ->where('rows.0.url', "/sales/invoices/{$invoice->id}")
                ->where('rows.0.type', 'sales_invoice')
                // The receipt's two receivable legs show as one row of 6,000.
                ->where('rows.1.url', "/sales/receipts/{$receipt->id}")
                ->where('rows.1.credit', 6000)
                ->where('rows.1.detail', 'Paisa aaya '.$receipt->number)
                ->where('rows.2.url', "/sales/receipts/{$wrong->id}")
                // The reversal opens the receipt it undid.
                ->where('rows.3.type', 'reversal')
                ->where('rows.3.url', "/sales/receipts/{$wrong->id}")
                ->where('rows.4.url', null)
                ->where('rows.4.balance', -300)
                ->where('closing', -300)
                ->where('totalDebit', 6700)
                ->where('totalCredit', 7000),
            );
    }

    public function test_khata_rows_stay_unlinked_when_the_user_cannot_open_the_document(): void
    {
        [$customer] = $this->customerKhata();

        $this->actingAs($this->userWith(['sales.order.manage']))
            ->get("/sales/customer-ledger/{$customer->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.url', null)
                ->where('rows.1.url', null)
                ->where('rows.0.journal_id', fn ($id) => $id > 0),
            );
    }

    public function test_supplier_khata_rows_open_their_bill_or_payment(): void
    {
        $this->bootLedger();
        $supplier = Supplier::create(['company_id' => $this->company->id, 'code' => 'S1', 'name' => 'Dana Wala', 'phone' => '0321-5556667', 'payable_account_id' => $this->acct('2110')]);
        $bill = PurchaseBill::create(['company_id' => $this->company->id, 'supplier_id' => $supplier->id, 'number' => 'BILL-1',
            'bill_date' => now()->toDateString(), 'status' => 'posted', 'subtotal' => 8000, 'tax_amount' => 0, 'total' => 8000, 'amount_paid' => 0]);
        app(PostingEngine::class)->post(new LedgerEntry(entryDate: now()->toDateString(), type: 'purchase_bill', source: $bill, lines: [
            LedgerLine::debit($this->acct('5100'), 8000),
            new LedgerLine($this->acct('2110'), credit: 8000, description: 'Bill BILL-1', partyType: $supplier->getMorphClass(), partyId: $supplier->id),
        ]));
        $payment = $this->pay('pay', $supplier, 3000);
        app(TenantManager::class)->forget();

        $this->actingAs($this->userWith(['purchase.order.manage', 'purchase.bill.post', 'purchase.payment.manage']))
            ->get("/purchase/supplier-ledger/{$supplier->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('purchase/supplier-statement')
                ->where('party.phone', '0321-5556667')
                ->where('rows.0.url', "/purchase/bills/{$bill->id}")
                ->where('rows.1.url', "/purchase/payments/{$payment->id}")
                ->where('rows.1.detail', 'Paisa diya '.$payment->number)
                ->where('closing', 5000),
            );

        $this->actingAs($this->userWith(['purchase.order.manage']))->get('/purchase/supplier-ledger')->assertOk();
    }

    public function test_khata_lists_and_udhaar_render(): void
    {
        $this->customerKhata();
        $user = $this->userWith(['sales.order.manage']);

        $this->actingAs($user)->get('/sales/customer-ledger')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('sales/customer-ledger')->where('total', -300));
        $this->actingAs($user)->get('/udhaar')->assertOk();
    }
}
