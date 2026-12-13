<?php

namespace App\Payments;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PurchaseBill;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps every open bill's "Baqi" in step with the party's Khata. The ledger is
 * always right on its own (no voucher is posted here); this only records WHICH
 * bill each rupee of credit paid, so bill lists, aging and WhatsApp texts agree
 * with the Khata. Three kinds of credit flow to the oldest open bill first:
 *
 *  1. money that paid a bill which goods were later returned against — the
 *     return already took that much off the bill, so the money is freed;
 *  2. goods returned WITHOUT naming a bill (kept per bill in return_credit);
 *  3. money paid in advance (a Paisa Aaya / Diya not yet tied to a bill).
 *
 * The way a shopkeeper thinks: "us ka advance pada tha, naye bill mein kat gaya".
 * Run it after anything that changes a party's bills, payments or returns.
 *
 * Only base-currency money and bills are matched — a foreign-currency pair
 * would need a currency-difference (FX) entry, which stays a manual job.
 */
class AdvanceApplier
{
    private const EPSILON = 1e-4;

    public function __construct(private readonly TenantManager $tenant) {}

    /** Re-balance a customer's open sales bills. Returns the amount newly applied. */
    public function settleCustomer(Customer $customer): float
    {
        return $this->settle('receive', $customer);
    }

    /** Re-balance a supplier's open purchase bills. */
    public function settleSupplier(Supplier $supplier): float
    {
        return $this->settle('pay', $supplier);
    }

    private function settle(string $direction, Customer|Supplier $party): float
    {
        $receipt = $direction === 'receive';

        return DB::transaction(function () use ($direction, $party, $receipt) {
            $base = $this->tenant->get()?->base_currency
                ?? DB::table('companies')->where('id', $party->company_id)->value('base_currency');
            $inBase = fn ($q) => $q->whereNull('currency')->orWhere('currency', $base);

            /** @var Collection<int, SalesInvoice|PurchaseBill> $docs */
            $docs = ($receipt ? SalesInvoice::query() : PurchaseBill::query())
                ->withoutGlobalScopes()
                ->where('company_id', $party->company_id)
                ->where($receipt ? 'customer_id' : 'supplier_id', $party->getKey())
                ->where('status', 'posted')
                ->where($inBase)
                ->orderBy($receipt ? 'invoice_date' : 'bill_date')->orderBy('id')
                ->lockForUpdate()
                ->get();

            // 1. A bill that now holds more credit than it can take (goods came
            //    back after it was paid): return credit goes first, then money.
            foreach ($docs as $doc) {
                $room = max(0.0, round((float) $doc->total - $doc->returnedTotal(), 4));
                $excess = round((float) $doc->amount_paid + $doc->returnCredit() - $room, 4);
                if ($excess <= self::EPSILON) {
                    continue;
                }
                $fromCredit = min($excess, $doc->returnCredit());
                if ($fromCredit > self::EPSILON) {
                    $doc->update(['return_credit' => round($doc->returnCredit() - $fromCredit, 4)]);
                    $excess = round($excess - $fromCredit, 4);
                }
                if ($excess > self::EPSILON) {
                    $this->releaseMoney($doc, $excess);
                }
            }

            // 2. Goods returned without a bill: their credit, less what bills
            //    already took, is still to place (or, after such a return was
            //    reversed, to take back from the newest bills).
            $billless = round((float) ($receipt ? SalesReturn::query() : PurchaseReturn::query())
                ->withoutGlobalScopes()
                ->where('company_id', $party->company_id)
                ->where($receipt ? 'customer_id' : 'supplier_id', $party->getKey())
                ->whereNull($receipt ? 'sales_invoice_id' : 'purchase_bill_id')
                ->where('status', 'posted')
                ->sum('total'), 4);
            $placed = round((float) ($receipt ? SalesInvoice::query() : PurchaseBill::query())
                ->withoutGlobalScopes()
                ->where('company_id', $party->company_id)
                ->where($receipt ? 'customer_id' : 'supplier_id', $party->getKey())
                ->sum('return_credit'), 4);
            $pool = round($billless - $placed, 4);

            if ($pool < -self::EPSILON) {
                $takeBack = -$pool;
                foreach ($docs->reverse() as $doc) {
                    $take = min($takeBack, $doc->returnCredit());
                    if ($take > self::EPSILON) {
                        $doc->update(['return_credit' => round($doc->returnCredit() - $take, 4)]);
                        $takeBack = round($takeBack - $take, 4);
                    }
                    if ($takeBack <= self::EPSILON) {
                        break;
                    }
                }
                $pool = 0.0;
            }

            // 3. Money paid in advance (not yet tied to any bill).
            $payments = Payment::query()
                ->withoutGlobalScopes()
                ->where('company_id', $party->company_id)
                ->where('direction', $direction)
                ->where('party_type', $party->getMorphClass())
                ->where('party_id', $party->getKey())
                ->where('status', 'posted')
                ->where($inBase)
                ->orderBy('payment_date')->orderBy('id')
                ->lockForUpdate()
                ->get();
            $allocated = $payments->isEmpty() ? collect() : PaymentAllocation::query()
                ->withoutGlobalScopes()
                ->whereIn('payment_id', $payments->pluck('id'))
                ->groupBy('payment_id')
                ->selectRaw('payment_id, SUM(amount) as total')
                ->pluck('total', 'payment_id');

            $unused = [];
            foreach ($payments as $p) {
                $left = round((float) $p->amount - (float) ($allocated[$p->id] ?? 0), 4);
                if ($left > self::EPSILON) {
                    $unused[] = ['payment' => $p, 'left' => $left];
                }
            }

            // Place the credit on the oldest open bills: returns first, then money.
            $applied = 0.0;
            $i = 0;
            foreach ($docs as $doc) {
                $due = $doc->balanceDue();

                if ($due > self::EPSILON && $pool > self::EPSILON) {
                    $take = round(min($due, $pool), 4);
                    $doc->update(['return_credit' => round($doc->returnCredit() + $take, 4)]);
                    $pool = round($pool - $take, 4);
                    $due = round($due - $take, 4);
                }

                while ($due > self::EPSILON && $i < count($unused)) {
                    $take = round(min($due, $unused[$i]['left']), 4);
                    $this->allocate($unused[$i]['payment'], $doc, $take);
                    $applied = round($applied + $take, 4);
                    $due = round($due - $take, 4);
                    $unused[$i]['left'] = round($unused[$i]['left'] - $take, 4);
                    if ($unused[$i]['left'] <= self::EPSILON) {
                        $i++;
                    }
                }

                if ($pool <= self::EPSILON && $i >= count($unused)) {
                    break;
                }
            }

            return $applied;
        });
    }

    /** Tie $amount more of a payment to a bill (one row per payment and bill). */
    private function allocate(Payment $payment, SalesInvoice|PurchaseBill $doc, float $amount): void
    {
        $row = PaymentAllocation::query()
            ->withoutGlobalScopes()
            ->where('payment_id', $payment->id)
            ->where('allocatable_type', $doc->getMorphClass())
            ->where('allocatable_id', $doc->id)
            ->first();

        if ($row) {
            $row->update(['amount' => round((float) $row->amount + $amount, 4), 'via_advance' => true]);
        } else {
            PaymentAllocation::create([
                'company_id' => $doc->company_id,
                'payment_id' => $payment->id,
                'allocatable_type' => $doc->getMorphClass(),
                'allocatable_id' => $doc->id,
                'amount' => $amount,
                'via_advance' => true,
            ]);
        }

        $doc->update(['amount_paid' => round((float) $doc->amount_paid + $amount, 4)]);
    }

    /** Untie $amount of money from a bill, newest payment first; it becomes an advance again. */
    private function releaseMoney(SalesInvoice|PurchaseBill $doc, float $amount): void
    {
        $rows = PaymentAllocation::query()
            ->withoutGlobalScopes()
            ->where('allocatable_type', $doc->getMorphClass())
            ->where('allocatable_id', $doc->id)
            ->whereHas('payment', fn ($q) => $q->withoutGlobalScopes()->where('status', 'posted'))
            ->with(['payment' => fn ($q) => $q->withoutGlobalScopes()])
            ->get()
            ->sortByDesc(fn (PaymentAllocation $a) => [$a->payment->payment_date?->toDateString(), $a->payment_id])
            ->values();

        $left = $amount;
        foreach ($rows as $row) {
            $take = round(min($left, (float) $row->amount), 4);
            if ($take <= self::EPSILON) {
                continue;
            }
            $rest = round((float) $row->amount - $take, 4);
            $rest > self::EPSILON ? $row->update(['amount' => $rest]) : $row->delete();
            $left = round($left - $take, 4);
            if ($left <= self::EPSILON) {
                break;
            }
        }

        $freed = round($amount - max(0.0, $left), 4);
        $doc->update(['amount_paid' => round(max(0.0, (float) $doc->amount_paid - $freed), 4)]);
    }
}
