<?php

namespace App\Payments;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Money a party paid in advance (a posted Paisa Aaya / Paisa Diya, or part of
 * one, not yet tied to any bill) is used against their open bills, oldest bill
 * first — the way a shopkeeper thinks: "us ka advance pada tha, naye bill mein
 * kat gaya".
 *
 * No voucher is posted: the advance already sits on the party's Khata, so the
 * ledger is right as it is. This only records WHICH bill the money paid, so a
 * bill's "Baqi" agrees with the Khata instead of showing the full amount.
 *
 * Only base-currency money and bills are matched — a foreign-currency pair
 * would need a currency-difference (FX) entry, which stays a manual job.
 */
class AdvanceApplier
{
    private const EPSILON = 1e-4;

    public function __construct(private readonly TenantManager $tenant) {}

    /** Apply a customer's unused receipts to their open sales bills. Returns the amount applied. */
    public function settleCustomer(Customer $customer): float
    {
        return $this->settle('receive', $customer);
    }

    /** Apply unused supplier payments to that supplier's open purchase bills. */
    public function settleSupplier(Supplier $supplier): float
    {
        return $this->settle('pay', $supplier);
    }

    private function settle(string $direction, Customer|Supplier $party): float
    {
        $base = $this->tenant->get()?->base_currency;
        $receipt = $direction === 'receive';

        return DB::transaction(function () use ($direction, $party, $base, $receipt) {
            $inBase = fn ($q) => $q->whereNull('currency')->orWhere('currency', $base);

            $payments = Payment::query()
                ->where('company_id', $party->company_id)
                ->where('direction', $direction)
                ->where('party_type', $party->getMorphClass())
                ->where('party_id', $party->getKey())
                ->where('status', 'posted')
                ->where($inBase)
                ->orderBy('payment_date')->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($payments->isEmpty()) {
                return 0.0;
            }

            $allocated = PaymentAllocation::query()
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
            if ($unused === []) {
                return 0.0;
            }

            $docs = ($receipt ? SalesInvoice::query() : PurchaseBill::query())
                ->where('company_id', $party->company_id)
                ->where($receipt ? 'customer_id' : 'supplier_id', $party->getKey())
                ->where('status', 'posted')
                ->where($inBase)
                ->whereColumn('amount_paid', '<', 'total')
                ->orderBy($receipt ? 'invoice_date' : 'bill_date')->orderBy('id')
                ->lockForUpdate()
                ->get();

            $applied = 0.0;
            $i = 0;
            foreach ($docs as $doc) {
                $due = $doc->balanceDue();
                while ($due > self::EPSILON && $i < count($unused)) {
                    $take = round(min($due, $unused[$i]['left']), 4);
                    PaymentAllocation::create([
                        'company_id' => $doc->company_id,
                        'payment_id' => $unused[$i]['payment']->id,
                        'allocatable_type' => $doc->getMorphClass(),
                        'allocatable_id' => $doc->id,
                        'amount' => $take,
                    ]);
                    $doc->update(['amount_paid' => round((float) $doc->amount_paid + $take, 4)]);
                    $applied = round($applied + $take, 4);
                    $due = round($due - $take, 4);
                    $unused[$i]['left'] = round($unused[$i]['left'] - $take, 4);
                    if ($unused[$i]['left'] <= self::EPSILON) {
                        $i++;
                    }
                }
                if ($i >= count($unused)) {
                    break;
                }
            }

            return $applied;
        });
    }
}
