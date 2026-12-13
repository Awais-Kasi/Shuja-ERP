<?php

namespace App\Purchasing;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\NumberSequence;
use App\Models\PurchaseBill;
use App\Payments\AdvanceApplier;
use App\Payments\BillPayments;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a supplier bill. Item lines clear the GRNI accrual, charge lines hit
 * their expense account, input tax is recognised, and Accounts Payable is
 * credited against the supplier's subledger.
 *
 *   Dr Goods Received Not Invoiced (goods subtotal)
 *   Dr <charge accounts>            (freight, etc.)
 *   Dr Input Tax Receivable         (tax)
 *       Cr Accounts Payable         (total, party = supplier)
 */
class PurchaseBillService
{
    public function __construct(
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
        private readonly AdvanceApplier $advances,
        private readonly BillPayments $billPayments,
        private readonly GoodsReceiptService $receipts,
    ) {}

    public function post(PurchaseBill $bill): PurchaseBill
    {
        if ($bill->isPosted()) {
            throw new PurchasingException('Yeh bill pehle hi pakka ho chuka hai.');
        }

        $bill->load('lines', 'supplier');
        if ($bill->lines->isEmpty()) {
            throw new PurchasingException('Kam az kam ek cheez daalein.');
        }

        $payable = $bill->supplier->payable_account_id
            ? Account::find($bill->supplier->payable_account_id)
            : Account::where('control_type', 'ap')->first();
        if (! $payable) {
            throw new PurchasingException('Supplier ke udhaar ka khata (Accounts Payable) nahi mila — admin se rabta karein.');
        }

        return DB::transaction(function () use ($bill, $payable) {
            // Foreign-currency bills carry AP, input tax and expense charges at the bill's
            // fx_rate (base per unit). The GRNI accrual was booked in base at receipt time,
            // so its clearing line stays in base — any residual is a purchase/FX variance,
            // consistent with how base-currency price differences already settle in GRNI.
            $baseCurrency = $this->tenant->get()->base_currency;
            $currency = $bill->currency ?: $baseCurrency;
            $rate = $currency === $baseCurrency ? 1.0 : ((float) $bill->fx_rate ?: 1.0);

            $grniAmount = 0.0;
            $charges = [];

            foreach ($bill->lines as $line) {
                $amount = round((float) $line->amount, 4);
                if ($line->item_id) {
                    $grniAmount = round($grniAmount + $amount, 4);
                } elseif ($line->account_id) {
                    $charges[$line->account_id] = round(($charges[$line->account_id] ?? 0) + $amount, 4);
                } else {
                    throw new PurchasingException('Har line mein maal ya khata chunein.');
                }
            }

            $subtotal = round($grniAmount + array_sum($charges), 4);
            $tax = round((float) $bill->tax_amount, 4);
            $total = round($subtotal + $tax, 4);

            $lines = [];
            if ($grniAmount > 0.005) {
                $grni = Account::where('control_type', 'grni')->first();
                if (! $grni) {
                    throw new PurchasingException('Maal-aamad ka khata (GRNI) nahi mila — admin se rabta karein.');
                }
                // Clear the base accrual: convert the goods portion at the bill rate.
                $lines[] = LedgerLine::debit($grni->id, round($grniAmount * $rate, 4), 'Clear goods received');
            }
            foreach ($charges as $accountId => $amount) {
                if ($amount > 0.005) {
                    $lines[] = new LedgerLine((int) $accountId, debit: $amount, description: 'Purchase charge', currency: $currency, fxRate: $rate);
                }
            }
            if ($tax > 0.005) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'asset')->first();
                if (! $taxAccount) {
                    throw new PurchasingException('Input tax ka khata nahi mila — admin se rabta karein.');
                }
                $lines[] = new LedgerLine($taxAccount->id, debit: $tax, description: 'Input tax', currency: $currency, fxRate: $rate);
            }

            $number = $this->allocateNumber();

            // Shown as the "Tafseel" on the supplier's Khata, so name our bill and their parchi.
            $lines[] = new LedgerLine(
                accountId: $payable->id,
                credit: $total,
                description: $bill->supplier_invoice_no
                    ? "Khareed bill {$number} (parchi {$bill->supplier_invoice_no})"
                    : "Khareed bill {$number}",
                currency: $currency,
                fxRate: $rate,
                partyType: $bill->supplier->getMorphClass(),
                partyId: $bill->supplier->id,
            );

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $bill->bill_date->toDateString(),
                lines: $lines,
                type: 'purchase_bill',
                reference: $number,
                memo: $bill->memo ?: "Khareed bill {$number}",
                source: $bill,
            ));

            $bill->update([
                'number' => $number,
                'status' => 'posted',
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'total' => $total,
                'journal_id' => $journal->id,
                'posted_at' => now(),
            ]);

            if ($bill->goods_receipt_id) {
                $bill->goodsReceipt()->update(['billed' => true]);
            }

            // Money already paid to this supplier in advance pays this bill.
            $this->advances->settleSupplier($bill->supplier);

            return $bill->refresh();
        });
    }

    /**
     * "Galti? Bill cancel karein" — the opposite (ulta) voucher undoes the bill:
     * the supplier's udhaar, the input tax and the charges. The goods stay in the
     * godown (their maal-aamad can be billed again) unless $cancelReceipt is set,
     * which cancels that maal-aamad too and takes the goods back out — together
     * that undoes a whole mistaken Nai Khareed.
     *
     * Money already paid against the bill stays with the supplier as an advance,
     * or — with $undoOwnPayments — a Paisa Diya made only for this bill is undone.
     *
     * @return array{freed: float, reversed: list<string>, receipt: ?string}
     */
    public function cancel(PurchaseBill $bill, bool $undoOwnPayments = false, bool $cancelReceipt = false): array
    {
        return DB::transaction(function () use ($bill, $undoOwnPayments, $cancelReceipt) {
            $locked = PurchaseBill::whereKey($bill->id)->lockForUpdate()->first();
            if (! $locked || $locked->isCancelled()) {
                throw new PurchasingException('Yeh bill pehle hi cancel ho chuka hai.');
            }
            if (! $locked->isPosted() || ! $locked->journal_id) {
                throw new PurchasingException('Sirf pakka bill cancel ho sakta hai.');
            }
            $returnNo = $locked->returns()->where('status', 'posted')->value('number');
            if ($returnNo) {
                throw new PurchasingException("Is bill ki wapsi {$returnNo} pehle cancel karein, phir bill cancel hoga.");
            }

            $money = $this->billPayments->release($locked, $undoOwnPayments);

            $today = now()->toDateString();
            $reversal = $this->posting->reverse($locked->journal()->firstOrFail(), $today);
            $locked->update(['status' => 'cancelled', 'cancel_journal_id' => $reversal->id, 'cancelled_at' => now()]);

            $receiptNo = null;
            if ($locked->goods_receipt_id) {
                $grn = $locked->goodsReceipt()->first();
                if ($grn) {
                    $grn->update(['billed' => false]);
                    if ($cancelReceipt && $grn->isPosted()) {
                        $this->receipts->cancel($grn);
                        $receiptNo = $grn->number;
                    }
                }
            }

            // Money freed from this bill pays the supplier's other open bills.
            $this->advances->settleSupplier($locked->supplier()->firstOrFail());

            $bill->refresh();

            return $money + ['receipt' => $receiptNo];
        });
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'purchase_bill'],
            ['prefix' => 'BILL-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('purchase_bill');
    }
}
