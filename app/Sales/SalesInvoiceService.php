<?php

namespace App\Sales;

use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\NumberSequence;
use App\Models\SalesInvoice;
use App\Models\SalesOrderLine;
use App\Models\StockLedgerEntry;
use App\Payments\AdvanceApplier;
use App\Payments\BillPayments;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a sales invoice. It relieves stock at cost through the valuation engine
 * (COGS) and books revenue, output tax and Accounts Receivable in one balanced
 * journal:
 *
 *   Dr Accounts Receivable  (total, party = customer)
 *       Cr Sales Revenue     (subtotal, per item income account)
 *       Cr Output Tax        (tax)
 *   Dr Cost of Goods Sold   (cost)
 *       Cr Inventory         (cost, per item inventory account)
 */
class SalesInvoiceService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
        private readonly AdvanceApplier $advances,
        private readonly BillPayments $billPayments,
    ) {}

    public function post(SalesInvoice $invoice): SalesInvoice
    {
        if ($invoice->isPosted()) {
            throw new SalesException('Yeh bill pehle hi pakka ho chuka hai.');
        }

        $invoice->load('lines.item', 'customer', 'warehouse');
        if ($invoice->lines->isEmpty()) {
            throw new SalesException('Kam az kam ek cheez daalein.');
        }

        $receivable = $invoice->customer->receivable_account_id
            ? Account::find($invoice->customer->receivable_account_id)
            : Account::where('control_type', 'ar')->first();
        if (! $receivable) {
            throw new SalesException('Gahak ke udhaar ka khata (Accounts Receivable) nahi mila — admin se rabta karein.');
        }

        return DB::transaction(function () use ($invoice, $receivable) {
            $date = $invoice->invoice_date->toDateString();
            $number = $this->allocateNumber();

            // The document may be transacted in a foreign currency. Revenue, output tax
            // and the AR balance are carried in that currency at fx_rate (base per unit);
            // stock cost, COGS and inventory always stay in the base ledger currency.
            $baseCurrency = $this->tenant->get()->base_currency;
            $currency = $invoice->currency ?: $baseCurrency;
            $rate = $currency === $baseCurrency ? 1.0 : ((float) $invoice->fx_rate ?: 1.0);

            $revenueByAccount = [];
            $cogsByAccount = [];
            $inventoryByAccount = [];
            $subtotal = 0.0;
            $cogsTotal = 0.0;

            foreach ($invoice->lines as $line) {
                $item = $line->item;
                if (! $item->inventory_account_id) {
                    throw new SalesException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                }

                // Relieve stock at valued cost.
                $sle = $this->inventory->issue($item, $invoice->warehouse, (float) $line->quantity, [
                    'posting_date' => $date,
                    'entry_type' => 'issue',
                    'source' => $invoice,
                    'voucher_no' => $number,
                    'remarks' => $line->description,
                ]);
                $cost = abs((float) $sle->value);
                $cogsTotal = round($cogsTotal + $cost, 4);
                // Snapshot the relieved cost on the line so a later credit note can reverse
                // COGS and re-stock at exactly the cost that left.
                $line->update(['cost' => round($cost, 4)]);

                $revenueAccount = $item->income_account_id ?: optional(Account::where('code', '4100')->first())->id;
                $cogsAccount = $item->cogs_account_id ?: optional(Account::where('code', '5100')->first())->id;
                if (! $revenueAccount || ! $cogsAccount) {
                    throw new SalesException("{$item->name} ke bikri / laagat ke khate set nahi (ya 4100/5100) — admin se rabta karein.");
                }

                $amount = round((float) $line->amount, 4);
                $subtotal = round($subtotal + $amount, 4);
                $revenueByAccount[$revenueAccount] = round(($revenueByAccount[$revenueAccount] ?? 0) + $amount, 4);
                $cogsByAccount[$cogsAccount] = round(($cogsByAccount[$cogsAccount] ?? 0) + $cost, 4);
                $inventoryByAccount[$item->inventory_account_id] = round(($inventoryByAccount[$item->inventory_account_id] ?? 0) + $cost, 4);

                if ($line->sales_order_line_id) {
                    SalesOrderLine::whereKey($line->sales_order_line_id)->increment('delivered_qty', (float) $line->quantity);
                }
            }

            $tax = round((float) $invoice->tax_amount, 4);
            $total = round($subtotal + $tax, 4);

            $lines = [];
            $lines[] = new LedgerLine(
                accountId: $receivable->id,
                debit: $total,
                description: "Bikri bill {$number}",
                currency: $currency,
                fxRate: $rate,
                partyType: $invoice->customer->getMorphClass(),
                partyId: $invoice->customer->id,
            );
            foreach ($revenueByAccount as $accountId => $amount) {
                if ($amount > 0.005) {
                    $lines[] = new LedgerLine((int) $accountId, credit: $amount, description: 'Sales revenue', currency: $currency, fxRate: $rate);
                }
            }
            if ($tax > 0.005) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'liability')->first();
                if (! $taxAccount) {
                    throw new SalesException('Sales tax ka khata nahi mila — admin se rabta karein.');
                }
                $lines[] = new LedgerLine($taxAccount->id, credit: $tax, description: 'Output tax', currency: $currency, fxRate: $rate);
            }
            foreach ($cogsByAccount as $accountId => $amount) {
                if ($amount > 0.005) {
                    $lines[] = LedgerLine::debit((int) $accountId, $amount, 'Cost of goods sold');
                }
            }
            foreach ($inventoryByAccount as $accountId => $amount) {
                if ($amount > 0.005) {
                    $lines[] = LedgerLine::credit((int) $accountId, $amount, 'Inventory relieved');
                }
            }

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $date,
                lines: $lines,
                type: 'sales_invoice',
                reference: $number,
                memo: $invoice->memo ?: "Bikri bill {$number}",
                source: $invoice,
            ));

            $this->inventory->stampJournal($invoice, $journal->id);

            $invoice->update([
                'number' => $number,
                'status' => 'posted',
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'total' => $total,
                'cogs_total' => $cogsTotal,
                'journal_id' => $journal->id,
                'posted_at' => now(),
            ]);

            $this->syncSalesOrderStatus($invoice);

            // Money the customer paid in advance pays this bill straight away.
            $this->advances->settleCustomer($invoice->customer);

            return $invoice->refresh();
        });
    }

    /**
     * "Galti? Bill cancel karein" — undoes a posted bill completely: the goods go
     * back into the godown at the cost they left at, and the opposite (ulta)
     * voucher cancels the sale, tax, laagat and the customer's udhaar. The bill
     * stays on record marked "Cancel".
     *
     * Money already taken against the bill either stays on the customer's Khata
     * as an advance, or — with $undoOwnReceipts — a Paisa Aaya made only for this
     * bill is undone too (e.g. the cash of a mistaken Nai Bikri).
     *
     * @return array{freed: float, reversed: list<string>}
     */
    public function cancel(SalesInvoice $invoice, bool $undoOwnReceipts = false): array
    {
        return DB::transaction(function () use ($invoice, $undoOwnReceipts) {
            $locked = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->first();
            if (! $locked || $locked->isCancelled()) {
                throw new SalesException('Yeh bill pehle hi cancel ho chuka hai.');
            }
            if (! $locked->isPosted() || ! $locked->journal_id) {
                throw new SalesException('Sirf pakka bill cancel ho sakta hai.');
            }
            $returnNo = $locked->returns()->where('status', 'posted')->value('number');
            if ($returnNo) {
                throw new SalesException("Is bill ki wapsi {$returnNo} pehle cancel karein, phir bill cancel hoga.");
            }

            $money = $this->billPayments->release($locked, $undoOwnReceipts);

            $locked->load('lines.item', 'warehouse', 'customer');
            $today = now()->toDateString();
            $sleIds = [];
            foreach ($locked->lines as $line) {
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }
                // Back into stock at exactly the cost the sale took out.
                $sleIds[] = $this->inventory->receive($line->item, $locked->warehouse, $qty, round((float) $line->cost / $qty, 6), [
                    'posting_date' => $today,
                    'entry_type' => 'receipt',
                    'source' => $locked,
                    'voucher_no' => $locked->number,
                    'remarks' => 'Bill cancel — maal wapas stock mein',
                ])->id;

                if ($line->sales_order_line_id) {
                    $orderLine = SalesOrderLine::whereKey($line->sales_order_line_id)->lockForUpdate()->first();
                    $orderLine?->update(['delivered_qty' => round(max(0, (float) $orderLine->delivered_qty - $qty), 4)]);
                }
            }

            $reversal = $this->posting->reverse($locked->journal()->firstOrFail(), $today);
            StockLedgerEntry::whereIn('id', $sleIds)->update(['journal_id' => $reversal->id]);

            $locked->update(['status' => 'cancelled', 'cancel_journal_id' => $reversal->id, 'cancelled_at' => now()]);
            $this->syncSalesOrderStatus($locked);

            // Money freed from this bill pays the customer's other open bills.
            $this->advances->settleCustomer($locked->customer);

            $invoice->refresh();

            return $money;
        });
    }

    private function syncSalesOrderStatus(SalesInvoice $invoice): void
    {
        if (! $invoice->sales_order_id) {
            return;
        }
        $order = $invoice->salesOrder()->with('lines')->first();
        if (! $order) {
            return;
        }
        $delivered = $order->lines->every(fn ($l) => (float) $l->delivered_qty >= (float) $l->quantity - 1e-9);
        $order->update(['status' => $delivered ? 'delivered' : 'confirmed']);
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'sales_invoice'],
            ['prefix' => 'INV-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('sales_invoice');
    }
}
