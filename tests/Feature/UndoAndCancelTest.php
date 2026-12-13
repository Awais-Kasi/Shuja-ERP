<?php

namespace Tests\Feature;

use App\Inventory\InventoryService;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\Item;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\PurchaseBill;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\WageEntry;
use App\Models\WagePayment;
use App\Models\WageWorker;
use App\Models\Warehouse;
use App\Sales\SalesReturnService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Galti? Cancel / Wapas karein" everywhere: bills, maal-aamad, stock durusti,
 * Dihari, Kharcha and Tankhwa — plus advances that pay the next bill, and the
 * same-month Tankhwa warning.
 */
class UndoAndCancelTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Item $item;

    private Warehouse $warehouse;

    private Customer $customer;

    private Supplier $supplier;

    /** @var array<string, int> code => id */
    private array $acc = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'UC', 'code' => 'UC', 'base_currency' => 'PKR']);
        app(TenantManager::class)->set($this->company);

        $fy = FiscalYear::create(['company_id' => $this->company->id, 'name' => 'FY', 'starts_on' => Carbon::now()->startOfYear(), 'ends_on' => Carbon::now()->endOfYear(), 'status' => 'open']);
        AccountingPeriod::create(['company_id' => $this->company->id, 'fiscal_year_id' => $fy->id, 'name' => 'P', 'starts_on' => Carbon::now()->startOfMonth(), 'ends_on' => Carbon::now()->endOfMonth(), 'status' => 'open']);

        foreach ([
            ['1101', 'Cash', 'asset', 'cash'], ['1110', 'AR', 'asset', 'ar'], ['1123', 'Inventory', 'asset', null],
            ['2110', 'AP', 'liability', 'ap'], ['2115', 'GRNI', 'liability', 'grni'], ['2140', 'Wages Payable', 'liability', 'wages_payable'],
            ['4100', 'Sales', 'income', null], ['5100', 'COGS', 'expense', null], ['5500', 'Inventory Variance', 'expense', null],
            ['6100', 'Salaries', 'expense', null], ['6200', 'Rent', 'expense', null],
        ] as [$code, $name, $type, $control]) {
            $this->acc[$code] = Account::create(['company_id' => $this->company->id, 'code' => $code, 'name' => $name, 'type' => $type, 'control_type' => $control])->id;
        }

        $uom = Uom::create(['company_id' => $this->company->id, 'code' => 'KG', 'name' => 'Kg']);
        $this->warehouse = Warehouse::create(['company_id' => $this->company->id, 'code' => 'MAIN', 'name' => 'Main Godown']);
        $this->item = Item::create([
            'company_id' => $this->company->id, 'code' => 'BAG', 'name' => 'Shopping Bag', 'uom_id' => $uom->id, 'tracks_inventory' => true,
            'inventory_account_id' => $this->acc['1123'], 'income_account_id' => $this->acc['4100'], 'cogs_account_id' => $this->acc['5100'],
        ]);
        $this->customer = Customer::create(['company_id' => $this->company->id, 'code' => 'C1', 'name' => 'Akram']);
        $this->supplier = Supplier::create(['company_id' => $this->company->id, 'code' => 'S1', 'name' => 'Poly Traders']);

        // Opening stock: 50 @ 100 (no voucher — tests compare movements from here).
        app(InventoryService::class)->receive($this->item, $this->warehouse, 50, 100);
        app(TenantManager::class)->forget();
    }

    /** @param array<int, string> $abilities */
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

    /** Net ledger balance (debit − credit, base) of an account, optionally for one party. */
    private function gl(string $code, ?object $party = null): float
    {
        return round((float) DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'posted')
            ->where('l.account_id', $this->acc[$code])
            ->when($party, fn ($q) => $q->where('l.party_type', $party->getMorphClass())->where('l.party_id', $party->id))
            ->sum(DB::raw('l.base_debit - l.base_credit')), 2);
    }

    private function stockQty(): float
    {
        return (float) StockBalance::where('item_id', $this->item->id)->where('warehouse_id', $this->warehouse->id)->value('quantity');
    }

    private function stockValue(): float
    {
        return round((float) StockBalance::where('item_id', $this->item->id)->where('warehouse_id', $this->warehouse->id)->value('value'), 2);
    }

    private function quickSale(User $user, float $qty, float $rate, ?float $received = null): SalesInvoice
    {
        $this->actingAs($user)->post('/sales/quick', array_filter([
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => $qty, 'rate' => $rate]],
            'amount_received' => $received,
            'account_id' => $received !== null ? $this->acc['1101'] : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();

        return SalesInvoice::orderByDesc('id')->firstOrFail();
    }

    private function quickPurchase(User $user, float $qty, float $rate, ?float $paid = null): PurchaseBill
    {
        $this->actingAs($user)->post('/purchase/quick', array_filter([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => Carbon::now()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'quantity' => $qty, 'rate' => $rate]],
            'amount_paid' => $paid,
            'account_id' => $paid !== null ? $this->acc['1101'] : null,
        ], fn ($v) => $v !== null))->assertSessionHasNoErrors();

        return PurchaseBill::orderByDesc('id')->firstOrFail();
    }

    // ---------------------------------------------------------------- Sales bills

    public function test_cancelling_a_mistaken_cash_sale_puts_the_goods_back_and_undoes_its_cash(): void
    {
        $user = $this->userWith(['sales.invoice.post']);
        $invoice = $this->quickSale($user, 5, 300, 1500);
        $this->assertSame(45.0, $this->stockQty());
        $this->assertSame(1500.0, $this->gl('1101'));

        $this->actingAs($user)->post("/sales/invoices/{$invoice->id}/cancel", ['undo_receipts' => true])
            ->assertRedirect("/sales/invoices/{$invoice->id}")
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'cancel ho gaya') && str_contains($m, 'RCV-00001'));

        $invoice->refresh();
        $this->assertSame('cancelled', $invoice->status);
        $this->assertNotNull($invoice->cancel_journal_id);
        $this->assertSame(0.0, $invoice->balanceDue());
        $this->assertSame(50.0, $this->stockQty());
        $this->assertSame(5000.0, $this->stockValue(), 'Goods come back at the cost they left at.');
        $this->assertSame('reversed', Payment::first()->status);
        foreach (['1101', '1110', '4100', '5100'] as $code) {
            $this->assertSame(0.0, $this->gl($code), "{$code} nets to zero");
        }
        $this->assertSame(0.0, $this->gl('1123'), 'Inventory GL is back where it was.');

        $this->actingAs($user)->post("/sales/invoices/{$invoice->id}/cancel")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'pehle hi cancel'));
    }

    public function test_money_on_a_cancelled_bill_stays_as_an_advance_that_pays_the_next_bill(): void
    {
        $user = $this->userWith(['sales.invoice.post']);
        $first = $this->quickSale($user, 5, 300, 1500);

        $this->actingAs($user)->post("/sales/invoices/{$first->id}/cancel")
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'advance'));

        $this->assertSame('posted', Payment::first()->status, 'The cash really came in — it stays.');
        $this->assertSame(0.0, (float) $first->fresh()->amount_paid);
        $this->assertSame(-1500.0, $this->gl('1110', $this->customer), 'Gahak has Rs 1,500 advance on his Khata.');

        // The next bill (on credit) is paid by that advance straight away.
        $second = $this->quickSale($user, 4, 300);
        $this->assertSame(1200.0, (float) $second->amount_paid);
        $this->assertSame(0.0, $second->balanceDue());
        $this->assertSame(-300.0, $this->gl('1110', $this->customer));
    }

    public function test_an_advance_taken_before_the_bill_pays_it_and_a_quick_sale_never_overpays(): void
    {
        $user = $this->userWith(['sales.invoice.post', 'sales.receipt.manage']);
        $this->actingAs($user)->post('/sales/receipts', [
            'party_id' => $this->customer->id, 'account_id' => $this->acc['1101'],
            'payment_date' => Carbon::now()->toDateString(), 'amount' => 1000, 'auto_allocate' => true,
        ])->assertSessionHasNoErrors();

        // Rs 1,500 sale, Rs 1,500 cash: the old 1,000 advance pays first, so the
        // new cash ties only 500 to this bill and the rest stays as advance.
        $invoice = $this->quickSale($user, 5, 300, 1500);
        $this->assertSame(1500.0, (float) $invoice->fresh()->amount_paid);
        $this->assertSame(0.0, $invoice->fresh()->balanceDue());
        $this->assertSame(-1000.0, $this->gl('1110', $this->customer));
    }

    public function test_a_bill_with_goods_returned_must_have_the_return_cancelled_first(): void
    {
        $user = $this->userWith(['sales.invoice.post']);
        $invoice = $this->quickSale($user, 5, 300);

        $tenant = app(TenantManager::class);
        $tenant->set($this->company);
        $return = SalesReturn::create(['company_id' => $this->company->id, 'customer_id' => $this->customer->id, 'sales_invoice_id' => $invoice->id, 'warehouse_id' => $this->warehouse->id, 'return_date' => Carbon::now()->toDateString(), 'status' => 'draft']);
        $return->lines()->create(['company_id' => $this->company->id, 'sales_invoice_line_id' => $invoice->lines()->first()->id, 'item_id' => $this->item->id, 'quantity' => 1, 'rate' => 300, 'amount' => 300]);
        app(SalesReturnService::class)->post($return);
        $tenant->forget();

        $this->actingAs($user)->post("/sales/invoices/{$invoice->id}/cancel")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'wapsi CRN-00001 pehle cancel'));
        $this->assertSame('posted', $invoice->fresh()->status);
    }

    // ------------------------------------------------------------- Purchase side

    public function test_cancelling_a_whole_quick_purchase_takes_the_goods_back_out_and_undoes_the_payment(): void
    {
        $user = $this->userWith(['purchase.bill.post']);
        $bill = $this->quickPurchase($user, 10, 120, 1200);
        $this->assertSame(60.0, $this->stockQty());

        $this->actingAs($user)->post("/purchase/bills/{$bill->id}/cancel", ['cancel_receipt' => true, 'undo_payments' => true])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'GRN-00001') && str_contains($m, 'PAY-00001'));

        $this->assertSame('cancelled', $bill->fresh()->status);
        $this->assertSame('cancelled', GoodsReceipt::first()->status);
        $this->assertSame('reversed', Payment::first()->status);
        $this->assertSame(50.0, $this->stockQty());
        $this->assertSame(5000.0, $this->stockValue());
        foreach (['1101', '2110', '2115', '1123', '5500'] as $code) {
            $this->assertSame(0.0, $this->gl($code), "{$code} nets to zero");
        }
    }

    public function test_a_billed_receipt_needs_its_bill_cancelled_and_sold_goods_cannot_be_sent_back(): void
    {
        $user = $this->userWith(['purchase.bill.post', 'purchase.grn.create', 'sales.invoice.post']);
        $bill = $this->quickPurchase($user, 10, 120);
        $grn = GoodsReceipt::firstOrFail();

        $this->actingAs($user)->post("/purchase/receipts/{$grn->id}/cancel")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'BILL-00001'));

        // Bill only: the goods stay and the receipt can be billed again.
        $this->actingAs($user)->post("/purchase/bills/{$bill->id}/cancel")->assertSessionHas('success');
        $this->assertFalse((bool) $grn->fresh()->billed);
        $this->assertSame('posted', $grn->fresh()->status);
        $this->assertSame(60.0, $this->stockQty());
        $this->assertSame(0.0, $this->gl('2110', $this->supplier));
        $this->assertSame(-1200.0, $this->gl('2115'), 'GRNI accrual is open again until re-billed.');

        // Sell 55 of the 60 — the 10 received can no longer all go back.
        $this->quickSale($user, 55, 300);
        $this->actingAs($user)->post("/purchase/receipts/{$grn->id}/cancel")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'stock kam hai'));
        $this->assertSame('posted', $grn->fresh()->status);
    }

    // ----------------------------------------------------------- Stock durusti

    public function test_cancelling_a_stock_durusti_moves_every_line_back_and_keeps_the_ledger_equal_to_stock(): void
    {
        $user = $this->userWith(['inventory.adjustment.create', 'inventory.stock.view']);
        $this->actingAs($user)->post('/inventory/adjustments', [
            'adjustment_date' => Carbon::now()->toDateString(), 'reason' => 'count', 'offset_account_id' => $this->acc['5500'],
            'lines' => [
                ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 10, 'rate' => 100],
                ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => -4],
            ],
        ])->assertSessionHasNoErrors();
        $adjustment = StockAdjustment::firstOrFail();
        $this->assertSame(56.0, $this->stockQty());

        $this->actingAs($user)->post("/inventory/adjustments/{$adjustment->id}/cancel")
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'cancel ho gayi'));

        $this->assertSame('cancelled', $adjustment->fresh()->status);
        $this->assertSame(50.0, $this->stockQty());
        $this->assertSame(5000.0, $this->stockValue());
        $this->assertSame(0.0, $this->gl('1123'));
        $this->assertSame(0.0, $this->gl('5500'));

        $this->actingAs($user)->post("/inventory/adjustments/{$adjustment->id}/cancel")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'pehle hi cancel'));
    }

    // ------------------------------------------------------------------ Dihari

    public function test_dihari_work_and_payments_can_be_undone_and_leave_the_wallet_right(): void
    {
        $user = $this->userWith(['hr.payroll.run', 'hr.payroll.pay']);
        $worker = WageWorker::create(['company_id' => $this->company->id, 'code' => 'W1', 'name' => 'Rashid', 'rate_per_kg' => 5]);

        $this->actingAs($user)->post("/hr/wages/{$worker->id}/work", ['entry_date' => Carbon::now()->toDateString(), 'quantity' => 100, 'rate' => 5])->assertSessionHasNoErrors();
        $this->actingAs($user)->post("/hr/wages/{$worker->id}/pay", ['payment_date' => Carbon::now()->toDateString(), 'amount' => 300, 'account_id' => $this->acc['1101']])->assertSessionHasNoErrors();
        $this->assertSame(200.0, $worker->walletBalance());

        $payment = WagePayment::firstOrFail();
        $this->actingAs($user)->post("/hr/wages/{$worker->id}/pay/{$payment->id}/reverse")->assertSessionHas('success');
        $this->assertSame(500.0, $worker->walletBalance());
        $this->assertSame(0.0, $this->gl('1101'), 'The cash is back.');

        $entry = WageEntry::firstOrFail();
        $this->actingAs($user)->post("/hr/wages/{$worker->id}/work/{$entry->id}/reverse")->assertSessionHas('success');
        $this->assertSame(0.0, $worker->walletBalance());
        $this->assertSame(0.0, $this->gl('2140', $worker));
        $this->assertSame(0.0, $this->gl('6100'));

        $this->actingAs($user)->post("/hr/wages/{$worker->id}/work/{$entry->id}/reverse")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'pehle hi wapas'));

        $this->actingAs($user)->get("/hr/wages/{$worker->id}")->assertInertia(fn ($page) => $page
            ->where('balance', 0)
            ->where('rows.0.reversed_by', fn ($v) => $v !== null)
            ->where('rows.1.reversed_by', fn ($v) => $v !== null));
        $this->actingAs($user)->get('/hr/wages')->assertInertia(fn ($page) => $page->where('workers.0.balance', 0));
    }

    public function test_a_wage_row_of_another_worker_cannot_be_undone_through_this_worker(): void
    {
        $user = $this->userWith(['hr.payroll.run']);
        $a = WageWorker::create(['company_id' => $this->company->id, 'code' => 'W1', 'name' => 'A']);
        $b = WageWorker::create(['company_id' => $this->company->id, 'code' => 'W2', 'name' => 'B']);
        $this->actingAs($user)->post("/hr/wages/{$a->id}/work", ['entry_date' => Carbon::now()->toDateString(), 'quantity' => 10, 'rate' => 5]);
        $entry = WageEntry::firstOrFail();

        $this->actingAs($user)->post("/hr/wages/{$b->id}/work/{$entry->id}/reverse")->assertNotFound();
        $this->assertNull($entry->fresh()->reversed_at);
    }

    // ----------------------------------------------------------------- Kharcha

    public function test_saare_kharchay_lists_expenses_and_an_expense_can_be_undone(): void
    {
        $user = $this->userWith(['purchase.payment.manage']);
        $this->actingAs($user)->post('/expense', [
            'category' => 'kiraya', 'amount' => 2000, 'account_id' => $this->acc['1101'],
            'expense_date' => Carbon::now()->toDateString(), 'paid_to' => 'Malik sahab',
        ])->assertSessionHasNoErrors();

        $this->actingAs($user)->get('/expenses')->assertInertia(fn ($page) => $page
            ->component('expense/index')
            ->where('total', 2000)
            ->where('rows.data.0.category', 'Kiraya (Rent)')
            ->where('rows.data.0.detail', 'Malik sahab')
            ->where('rows.data.0.reversed_by', null));

        $journal = Journal::where('type', 'expense')->firstOrFail();
        $this->actingAs($user)->post("/expenses/{$journal->id}/reverse")->assertSessionHas('success');
        $this->assertSame(0.0, $this->gl('1101'));
        $this->assertSame(0.0, $this->gl('6200'));

        $this->actingAs($user)->get('/expenses')->assertInertia(fn ($page) => $page
            ->where('total', 0)
            ->where('rows.data.0.reversed_by', fn ($v) => $v !== null));

        $this->actingAs($user)->post("/expenses/{$journal->id}/reverse")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'pehle hi wapas'));
    }

    public function test_the_kharcha_undo_only_touches_kharcha_vouchers(): void
    {
        $user = $this->userWith(['sales.invoice.post', 'purchase.payment.manage']);
        $invoice = $this->quickSale($user, 1, 300);

        $this->actingAs($user)->post("/expenses/{$invoice->journal_id}/reverse")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'yahan se wapas nahi'));
        $this->assertSame('posted', $invoice->fresh()->status);
    }

    // ----------------------------------------------------------------- Tankhwa

    public function test_tankhwa_warns_before_paying_a_month_twice_and_a_payment_can_be_undone(): void
    {
        $user = $this->userWith(['hr.payroll.pay']);
        $employee = Employee::create(['company_id' => $this->company->id, 'code' => 'EMP-001', 'name' => 'Ali', 'employment_type' => 'salaried', 'payment_method' => 'cash', 'basic_salary' => 20000]);
        $month = Carbon::now()->format('Y-m');
        $label = Carbon::now()->format('F Y');
        $pay = fn (array $extra = []) => $this->actingAs($user)->post('/hr/tankhwa', [
            'employee_id' => $employee->id, 'amount' => 20000, 'account_id' => $this->acc['1101'],
            'pay_date' => Carbon::now()->toDateString(), 'month' => $month,
        ] + $extra);

        $pay()->assertSessionHasNoErrors();
        $first = Journal::where('type', 'tankhwa')->firstOrFail();
        $this->assertSame("Tankhwa — Ali — {$label}", $first->memo);
        $this->assertSame($employee->getMorphClass(), $first->source_type, 'New entries point at the mulazim.');

        $pay()->assertSessionHasErrors('duplicate');
        $warning = session('errors')->first('duplicate');
        $this->assertStringContainsString("Ali ko {$label} ki tankhwa pehle hi", $warning);
        $this->assertStringContainsString($first->number, $warning);
        $this->assertSame(1, Journal::where('type', 'tankhwa')->count());

        $pay(['confirm_duplicate' => true])->assertSessionHasNoErrors();
        $this->assertSame(2, Journal::where('type', 'tankhwa')->count());

        $this->actingAs($user)->get('/hr/tankhwa/list')->assertInertia(fn ($page) => $page
            ->component('tankhwa/index')
            ->where('total', 40000)
            ->where('rows.data.0.employee', 'Ali')
            ->where('rows.data.0.month', $label));

        // Undo both: the month is free again, no warning.
        foreach (Journal::where('type', 'tankhwa')->get() as $j) {
            $this->actingAs($user)->post("/hr/tankhwa/{$j->id}/reverse")->assertSessionHas('success');
        }
        $this->assertSame(0.0, $this->gl('1101'));
        $pay()->assertSessionHasNoErrors();
    }

    public function test_a_tankhwa_pointing_at_its_mulazim_can_still_be_undone_from_the_voucher_screen(): void
    {
        $user = $this->userWith(['hr.payroll.pay', 'accounting.journal.post', 'accounting.journal.view']);
        $employee = Employee::create(['company_id' => $this->company->id, 'code' => 'EMP-001', 'name' => 'Ali', 'employment_type' => 'salaried', 'payment_method' => 'cash', 'basic_salary' => 20000]);
        $this->actingAs($user)->post('/hr/tankhwa', ['employee_id' => $employee->id, 'amount' => 5000, 'account_id' => $this->acc['1101'], 'pay_date' => Carbon::now()->toDateString()]);
        $journal = Journal::where('type', 'tankhwa')->firstOrFail();

        $this->actingAs($user)->post("/accounting/journals/{$journal->id}/reverse")->assertSessionHas('success');
        $this->assertSame(0.0, $this->gl('1101'));
    }

    // ------------------------------------------------------------- Mulazim edit

    public function test_a_mulazims_details_can_be_changed_and_the_next_code_is_suggested(): void
    {
        $user = $this->userWith(['hr.employee.view', 'hr.employee.manage']);
        $employee = Employee::create(['company_id' => $this->company->id, 'code' => 'EMP-007', 'name' => 'Ali', 'employment_type' => 'salaried', 'payment_method' => 'cash', 'basic_salary' => 20000]);

        $this->actingAs($user)->get('/hr/employees')->assertInertia(fn ($page) => $page
            ->where('nextCode', 'EMP-008')
            ->where('employees.0.edit.basic_salary', '20000'));

        $this->actingAs($user)->put("/hr/employees/{$employee->id}", [
            'code' => 'EMP-007', 'name' => 'Ali Raza', 'employment_type' => 'salaried', 'payment_method' => 'bank',
            'basic_salary' => 25000, 'phone' => '03001234567', 'is_active' => true,
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'Ali Raza'));

        $employee->refresh();
        $this->assertSame('Ali Raza', $employee->name);
        $this->assertEqualsWithDelta(25000, (float) $employee->basic_salary, 0.01);
        $this->assertSame('03001234567', $employee->phone);
    }

    // ----------------------------------------------------------------- PWA

    public function test_the_app_manifest_is_public(): void
    {
        $this->get('/manifest.webmanifest')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('start_url', '/dashboard')
            ->assertJsonPath('display', 'standalone');
    }
}
