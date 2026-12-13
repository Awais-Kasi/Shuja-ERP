<?php

namespace App\Reports;

use App\Models\Account;
use App\Models\ConsignmentSettlement;
use App\Models\PurchaseBill;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Sales-tax (GST/VAT) return for a period: output tax on sales less input tax on
 * purchases, with supporting output and input registers. Credit notes reduce output
 * tax and debit notes reduce input tax. A ledger cross-check ties the register totals
 * to the tax control accounts.
 */
class TaxReports
{
    public function __construct(private readonly TenantManager $tenant) {}

    public function salesTax(string $from, string $to): array
    {
        // Everything is in the base currency (a foreign bill at its own booking
        // rate), so the registers tie to the ledger. A bill stays in the month it
        // was made even if it is cancelled later; the cancel is its own minus row
        // in the month it happened (same for a return that is cancelled).
        $base = $this->tenant->get()?->base_currency;
        $toBase = fn (?string $currency, $rate, float $amount): float => $currency && $currency !== $base
            ? round($amount * ((float) $rate ?: 1.0), 4)
            : $amount;
        $inRange = fn ($q, string $column) => $q->whereDate($column, '>=', $from)->whereDate($column, '<=', $to);

        // Output register — sales invoices (positive) and credit notes (negative).
        $output = [];
        foreach (SalesInvoice::whereIn('status', ['posted', 'cancelled'])->where('tax_amount', '>', 0)
            ->where(fn ($q) => $inRange($q, 'invoice_date'))
            ->with('customer:id,code,name')->orderBy('invoice_date')->get() as $i) {
            $output[] = ['type' => 'Invoice', 'number' => $i->number, 'date' => $i->invoice_date->toDateString(), 'party' => $i->customer?->name,
                'taxable' => $toBase($i->currency, $i->fx_rate, (float) $i->subtotal), 'tax' => $toBase($i->currency, $i->fx_rate, (float) $i->tax_amount)];
        }
        foreach (SalesInvoice::where('status', 'cancelled')->where('tax_amount', '>', 0)
            ->whereHas('cancelJournal', fn ($q) => $inRange($q, 'entry_date'))
            ->with(['customer:id,code,name', 'cancelJournal:id,entry_date'])->get() as $i) {
            $output[] = ['type' => 'Invoice cancelled', 'number' => $i->number, 'date' => $i->cancelJournal->entry_date->toDateString(), 'party' => $i->customer?->name,
                'taxable' => -$toBase($i->currency, $i->fx_rate, (float) $i->subtotal), 'tax' => -$toBase($i->currency, $i->fx_rate, (float) $i->tax_amount)];
        }
        // Consignment settlements recognise sales (and output tax) outside the invoice flow.
        foreach (ConsignmentSettlement::where('status', 'posted')->where('tax_amount', '>', 0)
            ->whereDate('settlement_date', '>=', $from)->whereDate('settlement_date', '<=', $to)
            ->with('agentCustomer:id,code,name')->orderBy('settlement_date')->get() as $s) {
            $output[] = ['type' => 'Consignment', 'number' => $s->number, 'date' => $s->settlement_date->toDateString(), 'party' => $s->agentCustomer?->name, 'taxable' => (float) $s->subtotal, 'tax' => (float) $s->tax_amount];
        }
        // A sales return is booked at its bill's currency and rate.
        foreach (SalesReturn::whereIn('status', ['posted', 'reversed'])->where('tax_amount', '>', 0)
            ->where(fn ($q) => $inRange($q, 'return_date'))
            ->with(['customer:id,code,name', 'invoice:id,currency,fx_rate'])->orderBy('return_date')->get() as $r) {
            $output[] = ['type' => 'Credit note', 'number' => $r->number, 'date' => $r->return_date->toDateString(), 'party' => $r->customer?->name,
                'taxable' => -$toBase($r->invoice?->currency, $r->invoice?->fx_rate, (float) $r->subtotal), 'tax' => -$toBase($r->invoice?->currency, $r->invoice?->fx_rate, (float) $r->tax_amount)];
        }
        foreach (SalesReturn::where('status', 'reversed')->where('tax_amount', '>', 0)
            ->whereHas('reversalJournal', fn ($q) => $inRange($q, 'entry_date'))
            ->with(['customer:id,code,name', 'invoice:id,currency,fx_rate', 'reversalJournal:id,entry_date'])->get() as $r) {
            $output[] = ['type' => 'Credit note cancelled', 'number' => $r->number, 'date' => $r->reversalJournal->entry_date->toDateString(), 'party' => $r->customer?->name,
                'taxable' => $toBase($r->invoice?->currency, $r->invoice?->fx_rate, (float) $r->subtotal), 'tax' => $toBase($r->invoice?->currency, $r->invoice?->fx_rate, (float) $r->tax_amount)];
        }
        usort($output, fn ($a, $b) => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);

        // Input register — purchase bills (positive) and debit notes (negative).
        $input = [];
        foreach (PurchaseBill::whereIn('status', ['posted', 'cancelled'])->where('tax_amount', '>', 0)
            ->where(fn ($q) => $inRange($q, 'bill_date'))
            ->with('supplier:id,code,name')->orderBy('bill_date')->get() as $b) {
            $input[] = ['type' => 'Bill', 'number' => $b->number, 'date' => $b->bill_date->toDateString(), 'party' => $b->supplier?->name,
                'taxable' => $toBase($b->currency, $b->fx_rate, (float) $b->subtotal), 'tax' => $toBase($b->currency, $b->fx_rate, (float) $b->tax_amount)];
        }
        foreach (PurchaseBill::where('status', 'cancelled')->where('tax_amount', '>', 0)
            ->whereHas('cancelJournal', fn ($q) => $inRange($q, 'entry_date'))
            ->with(['supplier:id,code,name', 'cancelJournal:id,entry_date'])->get() as $b) {
            $input[] = ['type' => 'Bill cancelled', 'number' => $b->number, 'date' => $b->cancelJournal->entry_date->toDateString(), 'party' => $b->supplier?->name,
                'taxable' => -$toBase($b->currency, $b->fx_rate, (float) $b->subtotal), 'tax' => -$toBase($b->currency, $b->fx_rate, (float) $b->tax_amount)];
        }
        // A purchase return's input tax is booked in the base currency.
        foreach (PurchaseReturn::whereIn('status', ['posted', 'reversed'])->where('tax_amount', '>', 0)
            ->where(fn ($q) => $inRange($q, 'return_date'))
            ->with('supplier:id,code,name')->orderBy('return_date')->get() as $r) {
            $input[] = ['type' => 'Debit note', 'number' => $r->number, 'date' => $r->return_date->toDateString(), 'party' => $r->supplier?->name, 'taxable' => -(float) $r->subtotal, 'tax' => -(float) $r->tax_amount];
        }
        foreach (PurchaseReturn::where('status', 'reversed')->where('tax_amount', '>', 0)
            ->whereHas('reversalJournal', fn ($q) => $inRange($q, 'entry_date'))
            ->with(['supplier:id,code,name', 'reversalJournal:id,entry_date'])->get() as $r) {
            $input[] = ['type' => 'Debit note cancelled', 'number' => $r->number, 'date' => $r->reversalJournal->entry_date->toDateString(), 'party' => $r->supplier?->name, 'taxable' => (float) $r->subtotal, 'tax' => (float) $r->tax_amount];
        }
        usort($input, fn ($a, $b) => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);

        $outputTax = round(array_sum(array_column($output, 'tax')), 2);
        $inputTax = round(array_sum(array_column($input, 'tax')), 2);
        $taxableSales = round(array_sum(array_column($output, 'taxable')), 2);
        $taxablePurchases = round(array_sum(array_column($input, 'taxable')), 2);

        return [
            'from' => $from, 'to' => $to,
            'summary' => [
                'taxable_sales' => $taxableSales, 'output_tax' => $outputTax,
                'taxable_purchases' => $taxablePurchases, 'input_tax' => $inputTax,
                'net_payable' => round($outputTax - $inputTax, 2),
                'ledger_output_tax' => $this->ledgerMovement('liability', $from, $to, true),
                'ledger_input_tax' => $this->ledgerMovement('asset', $from, $to, false),
            ],
            'output' => $output,
            'input' => $input,
        ];
    }

    /**
     * Net movement on a tax control account over the period: credit-positive for the
     * output (liability) account, debit-positive for the input (asset) account.
     */
    private function ledgerMovement(string $accountType, string $from, string $to, bool $creditPositive): float
    {
        $accountIds = Account::where('control_type', 'tax')->where('type', $accountType)->pluck('id')->all();
        if (! $accountIds) {
            return 0.0;
        }

        $sum = (float) DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.company_id', $this->tenant->id())->where('j.status', 'posted')
            ->whereIn('l.account_id', $accountIds)
            ->whereDate('j.entry_date', '>=', $from)->whereDate('j.entry_date', '<=', $to)
            ->sum(DB::raw($creditPositive ? 'l.base_credit - l.base_debit' : 'l.base_debit - l.base_credit'));

        return round($sum, 2);
    }
}
