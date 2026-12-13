<?php

namespace App\Payments;

use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Collection;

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
        $byPayment = $this->allocationsByPayment($bill);

        // Bill-less return credit parked on this bill goes back to the pool
        // (AdvanceApplier spreads it over the party's other bills afterwards).
        if ((float) $bill->return_credit > 0) {
            $bill->update(['return_credit' => 0]);
        }

        if ($byPayment->isEmpty()) {
            return ['freed' => 0.0, 'reversed' => []];
        }

        $base = $this->tenant->get()?->base_currency;
        if ($bill->currency && $bill->currency !== $base) {
            $numbers = $byPayment->map(fn ($g) => $g['payment']->number)->implode(', ');
            throw new PaymentException("Is bill par {$bill->currency} mein paisa lag chuka hai ({$numbers}). Pehle woh entry wapas karein, phir bill cancel karein.");
        }

        $freed = 0.0;
        $reversed = [];
        foreach ($byPayment as $group) {
            $payment = $group['payment'];

            if ($undoOwnPayments && self::isOwnPayment($payment, $bill, $group)) {
                // Undoes the cash / bank movement and lowers this bill's amount_paid.
                $this->payments->reverse($payment);
                $reversed[] = (string) $payment->number;

                continue;
            }

            foreach ($group['rows'] as $row) {
                $row->delete();
            }
            $fresh = $bill->newQuery()->whereKey($bill->id)->lockForUpdate()->first();
            $fresh->update(['amount_paid' => round(max(0, (float) $fresh->amount_paid - $group['amount']), 4)]);
            $freed = round($freed + $group['amount'], 4);
        }

        $bill->refresh();

        return ['freed' => $freed, 'reversed' => $reversed];
    }

    /**
     * Payments on this bill (one row per payment), for the cancel dialog. Only
     * an "own" payment may be undone together with the bill.
     *
     * @return list<array{id: int, number: ?string, amount: float, only_this_bill: bool}>
     */
    public static function ownPayments(SalesInvoice|PurchaseBill $bill): array
    {
        return self::allocationsByPayment($bill)->map(fn (array $g) => [
            'id' => $g['payment']->id,
            'number' => $g['payment']->number,
            'amount' => round($g['amount'], 2),
            'only_this_bill' => self::isOwnPayment($g['payment'], $bill, $g),
        ])->values()->all();
    }

    /**
     * A payment belongs to this bill only when ALL of it went to this bill,
     * nowhere else, when it was made — e.g. the cash taken on a Nai Bikri. An
     * older advance applied here later (AdvanceApplier, via_advance), or one
     * that also paid other bills or still has money left over, was really paid
     * for something else: undoing it would wipe out money the party did hand
     * over.
     *
     * @param  array{payment: Payment, rows: Collection<int, PaymentAllocation>, amount: float}  $group
     */
    private static function isOwnPayment(Payment $payment, SalesInvoice|PurchaseBill $bill, array $group): bool
    {
        if (abs((float) $payment->amount - $group['amount']) > self::EPSILON) {
            return false;
        }
        if ($group['rows']->contains(fn (PaymentAllocation $a) => (bool) $a->via_advance)) {
            return false;
        }

        return ! PaymentAllocation::query()
            ->where('payment_id', $payment->id)
            ->where(fn ($q) => $q->where('allocatable_type', '!=', $bill->getMorphClass())
                ->orWhere('allocatable_id', '!=', $bill->id))
            ->exists();
    }

    /**
     * Posted payments on this bill, with their allocation rows and total here.
     *
     * @return Collection<int, array{payment: Payment, rows: Collection<int, PaymentAllocation>, amount: float}>
     */
    private static function allocationsByPayment(SalesInvoice|PurchaseBill $bill): Collection
    {
        return PaymentAllocation::query()
            ->where('allocatable_type', $bill->getMorphClass())
            ->where('allocatable_id', $bill->id)
            ->with('payment')
            ->orderBy('id')
            ->get()
            ->filter(fn (PaymentAllocation $a) => $a->payment && $a->payment->status === 'posted')
            ->groupBy('payment_id')
            ->map(fn (Collection $rows) => [
                'payment' => $rows->first()->payment,
                'rows' => $rows,
                'amount' => round((float) $rows->sum(fn ($r) => (float) $r->amount), 4),
            ])
            ->values();
    }
}
