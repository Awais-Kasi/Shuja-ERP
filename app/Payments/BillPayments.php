<?php

namespace App\Payments;

use App\Models\PaymentAllocation;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Support\Tenancy\TenantManager;

/**
 * Before a bill is cancelled, the money that paid it must be let go of:
 *
 *  - a Paisa Aaya / Paisa Diya made ONLY for this bill can be undone with it
 *    (e.g. the cash taken on a Nai Bikri that was a mistake) — when asked;
 *  - any other money stays on the party's Khata as an advance (it was really
 *    received / paid), and is no longer tied to this bill.
 *
 * Must run inside the caller's transaction, with the bill row locked.
 */
class BillPayments
{
    private const EPSILON = 1e-4;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly TenantManager $tenant,
    ) {}

    /**
     * @return array{freed: float, reversed: list<string>}
     */
    public function release(SalesInvoice|PurchaseBill $bill, bool $undoOwnPayments): array
    {
        $allocations = PaymentAllocation::query()
            ->where('allocatable_type', $bill->getMorphClass())
            ->where('allocatable_id', $bill->id)
            ->with('payment')
            ->get()
            ->filter(fn (PaymentAllocation $a) => $a->payment && $a->payment->status === 'posted')
            ->values();

        if ($allocations->isEmpty()) {
            return ['freed' => 0.0, 'reversed' => []];
        }

        $base = $this->tenant->get()?->base_currency;
        if ($bill->currency && $bill->currency !== $base) {
            $numbers = $allocations->map(fn ($a) => $a->payment->number)->unique()->implode(', ');
            throw new PaymentException("Is bill par {$bill->currency} mein paisa lag chuka hai ({$numbers}). Pehle woh entry wapas karein, phir bill cancel karein.");
        }

        $freed = 0.0;
        $reversed = [];
        foreach ($allocations as $alloc) {
            $payment = $alloc->payment;

            $onlyThisBill = ! PaymentAllocation::query()
                ->where('payment_id', $payment->id)
                ->where(fn ($q) => $q->where('allocatable_type', '!=', $bill->getMorphClass())
                    ->orWhere('allocatable_id', '!=', $bill->id))
                ->exists();

            if ($undoOwnPayments && $onlyThisBill) {
                // Undoes the cash / bank movement and lowers this bill's amount_paid.
                $this->payments->reverse($payment);
                $reversed[] = (string) $payment->number;

                continue;
            }

            $amount = round((float) $alloc->amount, 4);
            $alloc->delete();
            $fresh = $bill->newQuery()->whereKey($bill->id)->lockForUpdate()->first();
            $fresh->update(['amount_paid' => round(max(0, (float) $fresh->amount_paid - $amount), 4)]);
            $freed = round($freed + $amount, 4);
        }

        $bill->refresh();

        return ['freed' => $freed, 'reversed' => $reversed];
    }

    /** Payments of this bill that would be undone with it (shown on the cancel dialog). */
    public static function ownPayments(SalesInvoice|PurchaseBill $bill): array
    {
        $allocations = PaymentAllocation::query()
            ->where('allocatable_type', $bill->getMorphClass())
            ->where('allocatable_id', $bill->id)
            ->with('payment:id,number,amount,status')
            ->get()
            ->filter(fn (PaymentAllocation $a) => $a->payment && $a->payment->status === 'posted');

        return $allocations->map(fn (PaymentAllocation $a) => [
            'id' => $a->payment->id,
            'number' => $a->payment->number,
            'amount' => round((float) $a->amount, 2),
            'only_this_bill' => ! PaymentAllocation::query()
                ->where('payment_id', $a->payment_id)
                ->where(fn ($q) => $q->where('allocatable_type', '!=', $bill->getMorphClass())
                    ->orWhere('allocatable_id', '!=', $bill->id))
                ->exists(),
        ])->values()->all();
    }
}
