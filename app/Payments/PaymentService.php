<?php

namespace App\Payments;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\Customer;
use App\Models\NumberSequence;
use App\Models\Payment;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Records customer receipts and supplier payments, settling posted invoices/bills.
 *
 * A receipt posts Dr Cash/Bank / Cr Accounts Receivable (party = customer); a payment
 * posts Dr Accounts Payable / Cr Cash/Bank (party = supplier). Allocations mark which
 * documents the money settles; any unallocated remainder sits on the party's control
 * account as an advance. Fully reversible.
 *
 * Messages are plain Roman-Urdu: they reach the owner as-is in the red error box.
 */
class PaymentService
{
    private const EPSILON = 1e-4;

    /** Foreign Exchange Gain/(Loss) — absorbs realised FX when a foreign balance settles. */
    private const FX_ACCOUNT_CODE = '4400';

    public function __construct(
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    /**
     * Post a draft payment. With $autoAllocate and no allocations of its own, the
     * amount is spread over the party's open documents oldest first (date, then id),
     * only those in the payment's currency; whatever is left stays as an advance.
     */
    public function post(Payment $payment, bool $autoAllocate = false): Payment
    {
        if ($payment->status !== 'draft') {
            throw new PaymentException('Yeh entry pehle hi pakki ho chuki hai.');
        }

        $payment->load('allocations.allocatable', 'party', 'account');

        $receipt = $payment->isReceipt();
        $amount = round((float) $payment->amount, 4);
        if ($amount <= self::EPSILON) {
            throw new PaymentException('Raqam zero se zyada honi chahiye.');
        }

        // The payment may be tendered in a foreign currency at payment-day fx_rate.
        $baseCurrency = $this->tenant->get()->base_currency;
        $currency = $payment->currency ?: $baseCurrency;
        $payRate = $currency === $baseCurrency ? 1.0 : ((float) $payment->fx_rate ?: 1.0);

        $cash = $payment->account;
        if (! $cash || ! $cash->isPostable() || ! in_array($cash->control_type, ['cash', 'bank'], true)) {
            throw new PaymentException('Cash ya Bank chunein — paisa kahan aaya ya kahan se gaya.');
        }

        $party = $payment->party;
        $expectedParty = $receipt ? Customer::class : Supplier::class;
        if (! $party || $party->getMorphClass() !== (new $expectedParty)->getMorphClass()) {
            throw new PaymentException($receipt ? 'Gahak chunein — kis se paisa aaya.' : 'Supplier chunein — kis ko paisa diya.');
        }

        $control = $this->controlAccount($payment, $party);

        $docClass = $receipt ? SalesInvoice::class : PurchaseBill::class;
        $allocTotal = 0.0;
        foreach ($payment->allocations as $alloc) {
            $doc = $alloc->allocatable;
            if (! $doc || $doc->getMorphClass() !== (new $docClass)->getMorphClass()) {
                throw new PaymentException($receipt
                    ? 'Gahak ka paisa sirf us ke bikri bill mein lag sakta hai — bill dobara chunein.'
                    : 'Supplier ka paisa sirf us ke khareed bill mein lag sakta hai — bill dobara chunein.');
            }
            if ((int) $doc->{$receipt ? 'customer_id' : 'supplier_id'} !== (int) $payment->party_id) {
                throw new PaymentException($receipt
                    ? "Bill {$doc->number} kisi aur gahak ka hai — sirf isi gahak ke bill chunein."
                    : "Bill {$doc->number} kisi aur supplier ka hai — sirf isi supplier ke bill chunein.");
            }
            if ($doc->isCancelled()) {
                throw new PaymentException("Bill {$doc->number} cancel ho chuka hai — is mein paisa nahi lag sakta.");
            }
            if (! $doc->isPosted()) {
                throw new PaymentException("Bill {$doc->number} abhi pakka nahi — paisa sirf pakke bill mein lag sakta hai.");
            }
            $a = round((float) $alloc->amount, 4);
            if ($a <= self::EPSILON) {
                throw new PaymentException('Har bill mein raqam zero se zyada honi chahiye.');
            }
            $allocTotal = round($allocTotal + $a, 4);
        }
        if ($allocTotal - $amount > self::EPSILON) {
            throw new PaymentException('Billon mein raqam se zyada baant di: billon mein '.number_format($allocTotal, 2)
                .' hai jabke raqam '.number_format($amount, 2).' hai. Billon wali raqam kam karein.');
        }

        return DB::transaction(function () use ($payment, $receipt, $amount, $cash, $control, $party, $currency, $payRate, $baseCurrency, $autoAllocate) {
            if ($autoAllocate && $payment->allocations->isEmpty()) {
                $this->allocateOldestFirst($payment, $receipt, $amount, $currency, $baseCurrency);
            }

            $number = $this->allocateNumber($receipt);

            // Relieve each settled document at ITS original booking rate so the subledger
            // clears in both foreign and base; the cash always moves at the payment rate.
            // Whatever base gap that opens between the two is realised foreign exchange.
            $controlLegs = [];
            $allocForeign = 0.0;
            foreach ($payment->allocations as $alloc) {
                // Lock and re-check each document so two payments cannot over-settle it.
                $doc = $alloc->allocatable->newQuery()->whereKey($alloc->allocatable_id)->lockForUpdate()->first();
                $a = round((float) $alloc->amount, 4);
                $docCurrency = $doc->currency ?: $baseCurrency;
                if ($docCurrency !== $currency) {
                    throw new PaymentException("Bill {$doc->number} {$docCurrency} mein hai — is ka paisa bhi {$docCurrency} mein hi likhein.");
                }
                // Capped at what is really owed (net of goods returned) — the same
                // "Baqi" the form shows, so a returned amount is never settled twice.
                $due = $doc->balanceDue();
                if ($a - $due > self::EPSILON && $a - $due < 0.005 + self::EPSILON) {
                    // The screen shows rupees to 2 decimals but a bill can carry 4
                    // (12.5 kg × 333.33): "Poora" sends the rounded-up figure. Settle
                    // exactly what is owed; the fraction stays an advance.
                    $a = $due;
                    $alloc->update(['amount' => $a]);
                }
                if ($a - $due > self::EPSILON) {
                    throw new PaymentException("Bill {$doc->number} par sirf ".number_format($due, 2)
                        .' baqi hai, aap '.number_format($a, 2).' laga rahe hain. Is bill ki raqam kam karein.');
                }
                if ($a <= self::EPSILON) {
                    $alloc->delete();

                    continue;
                }
                $doc->update(['amount_paid' => round((float) $doc->amount_paid + $a, 4)]);
                $docRate = $currency === $baseCurrency ? 1.0 : ((float) $doc->fx_rate ?: 1.0);
                $controlLegs[] = ['amount' => $a, 'rate' => $docRate];
                $allocForeign = round($allocForeign + $a, 4);
            }

            // Any unapplied remainder is a fresh advance, carried at the payment rate.
            $advance = round($amount - $allocForeign, 4);
            if ($advance > self::EPSILON) {
                $controlLegs[] = ['amount' => $advance, 'rate' => $payRate];
            }

            // This text is the "Tafseel" the owner reads on the Khata.
            $detail = ($receipt ? 'Paisa aaya ' : 'Paisa diya ').$number;
            $cashLine = new LedgerLine(
                accountId: $cash->id,
                debit: $receipt ? $amount : 0,
                credit: $receipt ? 0 : $amount,
                description: $detail,
                currency: $currency,
                fxRate: $payRate,
            );
            $controlLines = [];
            foreach ($controlLegs as $leg) {
                $controlLines[] = new LedgerLine(
                    accountId: $control->id,
                    debit: $receipt ? 0 : $leg['amount'],
                    credit: $receipt ? $leg['amount'] : 0,
                    description: $detail,
                    currency: $currency,
                    fxRate: $leg['rate'],
                    partyType: $party->getMorphClass(),
                    partyId: $party->id,
                );
            }
            $lines = $receipt
                ? array_merge([$cashLine], $controlLines)
                : array_merge($controlLines, [$cashLine]);

            // Square debits to credits in base — the plug is the realised FX gain/loss.
            $debitBase = 0.0;
            $creditBase = 0.0;
            foreach ($lines as $l) {
                $r = (float) $l->fxRate ?: 1.0;
                $debitBase = round($debitBase + round((float) $l->debit * $r, 4), 4);
                $creditBase = round($creditBase + round((float) $l->credit * $r, 4), 4);
            }
            $imbalance = round($debitBase - $creditBase, 4);
            if (abs($imbalance) > self::EPSILON) {
                $fx = Account::where('code', self::FX_ACCOUNT_CODE)->first();
                if (! $fx || ! $fx->isPostable()) {
                    throw new PaymentException('Currency ke farq ka khata ('.self::FX_ACCOUNT_CODE.') nahi mila — admin se rabta karein.');
                }
                $lines[] = $imbalance > 0
                    ? LedgerLine::credit($fx->id, $imbalance, 'Currency ke farq ka nafa (FX gain)')
                    : LedgerLine::debit($fx->id, -$imbalance, 'Currency ke farq ka nuksan (FX loss)');
            }

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $payment->payment_date->toDateString(),
                lines: $lines,
                type: $receipt ? 'receipt' : 'payment',
                reference: $payment->reference ?: $number,
                memo: $payment->memo ?: ($receipt ? "Gahak se paisa aaya {$number}" : "Supplier ko paisa diya {$number}"),
                source: $payment,
            ));

            $payment->update([
                'number' => $number,
                'status' => 'posted',
                'journal_id' => $journal->id,
                'posted_at' => now(),
            ]);

            return $payment;
        });
    }

    public function reverse(Payment $payment): Payment
    {
        if ($payment->isReversed()) {
            throw new PaymentException('Yeh entry pehle hi wapas ho chuki hai.');
        }
        if ($payment->status !== 'posted') {
            throw new PaymentException('Sirf pakki entry wapas ho sakti hai.');
        }

        $payment->load('allocations.allocatable', 'journal');

        return DB::transaction(function () use ($payment) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'posted') {
                throw new PaymentException('Yeh entry ab wapas nahi ho sakti — shayad pehle hi wapas ho chuki hai. Safha dobara kholein.');
            }

            foreach ($payment->allocations as $alloc) {
                $doc = $alloc->allocatable->newQuery()->whereKey($alloc->allocatable_id)->lockForUpdate()->first();
                if ($doc) {
                    $doc->update(['amount_paid' => round(max(0, (float) $doc->amount_paid - (float) $alloc->amount), 4)]);
                }
            }

            $reversal = $this->posting->reverse($payment->journal, now()->toDateString());

            $payment->update([
                'status' => 'reversed',
                'reversal_journal_id' => $reversal->id,
                'reversed_at' => now(),
            ]);

            return $payment;
        });
    }

    /**
     * Spread the payment over the party's open documents, oldest first (date, then
     * id) — the server side of the form's "Purane bill pehle chukayein". Only
     * documents in the payment's currency qualify (each one clears at its own
     * booking rate); the rows are locked so a parallel payment cannot over-settle
     * them, and whatever is left over stays on the party's account as an advance.
     */
    private function allocateOldestFirst(Payment $payment, bool $receipt, float $amount, string $currency, string $baseCurrency): void
    {
        $docs = ($receipt ? SalesInvoice::query() : PurchaseBill::query())
            ->where('company_id', $payment->company_id)
            ->where($receipt ? 'customer_id' : 'supplier_id', $payment->party_id)
            ->where('status', 'posted')
            ->whereColumn('amount_paid', '<', 'total')
            ->orderBy($receipt ? 'invoice_date' : 'bill_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $left = $amount;
        foreach ($docs as $doc) {
            if ($left <= self::EPSILON) {
                break;
            }
            if (($doc->currency ?: $baseCurrency) !== $currency) {
                continue;
            }
            // Net of returns: goods already taken back are not owed again.
            $take = round(min($left, $doc->balanceDue()), 4);
            if ($take <= self::EPSILON) {
                continue;
            }
            $payment->allocations()->create([
                'company_id' => $payment->company_id,
                'allocatable_type' => $doc->getMorphClass(),
                'allocatable_id' => $doc->id,
                'amount' => $take,
            ]);
            $left = round($left - $take, 4);
        }

        $payment->load('allocations.allocatable');
    }

    private function controlAccount(Payment $payment, $party): Account
    {
        if ($payment->isReceipt()) {
            $account = $party->receivable_account_id ? Account::find($party->receivable_account_id) : Account::where('control_type', 'ar')->first();
            if (! $account) {
                throw new PaymentException('Gahakon ke lena ka khata (Receivable) nahi mila — admin se rabta karein.');
            }
        } else {
            $account = $party->payable_account_id ? Account::find($party->payable_account_id) : Account::where('control_type', 'ap')->first();
            if (! $account) {
                throw new PaymentException('Suppliers ke dena ka khata (Payable) nahi mila — admin se rabta karein.');
            }
        }

        return $account;
    }

    private function allocateNumber(bool $receipt): string
    {
        $key = $receipt ? 'receipt' : 'payment';
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => $key],
            ['prefix' => $receipt ? 'RCV-' : 'PAY-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next($key);
    }
}
