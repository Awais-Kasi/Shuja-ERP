<?php

namespace App\Consignment;

use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\ConsignmentTrip;
use App\Models\ConsignmentTripSale;
use App\Models\ConsignmentTripStep;
use App\Models\Customer;
use App\Models\NumberSequence;
use App\Models\StockBalance;
use App\Models\StockLedgerEntry;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Runs a Consignment Trip end-to-end: a batch of goods travelling under a truck
 * number, picking up costs at every leg, then sold.
 *
 * Accounting = LANDED COSTING. Every leg's cost is capitalised onto the goods via
 * InventoryService::addLandedCost (Dr Inventory / Cr cash|bank|payable), so the
 * stock value grows as the batch moves. The journey steps are identical whether
 * the goods were PURCHASED (the trip books the receipt: Dr Inventory / Cr Payable)
 * or MANUFACTURED (already in stock from a work order, so the trip only adds leg
 * costs; their cost is the godown's actual average at posting). On settlement the
 * goods are relieved at the TRIP's own per-unit cost (total_cost / quantity) — not
 * the godown's pooled average, which would mix in other stock of the same maal —
 * and sold:
 *     Dr Receivable/Bank   (sale)      Cr Sales Revenue (sale)
 *     Dr COGS (landed cost)            Cr Inventory     (landed cost)
 * Batch Profit/Loss = Sale - landed cost.
 */
class ConsignmentTripService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    /**
     * Create a draft trip with its journey steps. No GL or stock movement yet.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ConsignmentTrip
    {
        $quantity = round((float) $data['quantity'], 4);
        $packages = (int) ($data['packages'] ?? 0);
        $goodsRate = round((float) ($data['goods_rate'] ?? 0), 4);
        $goodsCost = round($quantity * $goodsRate, 4);

        return DB::transaction(function () use ($data, $quantity, $packages, $goodsRate, $goodsCost) {
            $trip = ConsignmentTrip::create([
                'number' => $this->allocateNumber(),
                'vehicle_no' => $data['vehicle_no'] ?? null,
                'source' => $data['source'] ?? 'purchase',
                'item_id' => $data['item_id'],
                'warehouse_id' => $data['warehouse_id'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'origin' => $data['origin'] ?? null,
                'destination' => $data['destination'] ?? null,
                'quantity' => $quantity,
                'packages' => $packages,
                'goods_rate' => $goodsRate,
                'goods_cost' => $goodsCost,
                'goods_credit_account_id' => $data['goods_credit_account_id'] ?? null,
                'sale_account_id' => $data['sale_account_id'] ?? null,
                'status' => 'draft',
                'trip_date' => $data['trip_date'],
                'memo' => $data['memo'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $logistics = 0.0;
            foreach (array_values($data['steps'] ?? []) as $i => $step) {
                $basis = $step['basis'] ?? 'flat';
                $rate = round((float) ($step['rate'] ?? 0), 4);
                $amount = ConsignmentTripStep::computeAmount($basis, $rate, $quantity, $packages);
                $trip->steps()->create([
                    'company_id' => $trip->company_id,
                    'sequence' => $i + 1,
                    'type' => $step['type'] ?? 'other',
                    'label' => $step['label'] ?? null,
                    'location' => $step['location'] ?? null,
                    'vehicle_no' => $step['vehicle_no'] ?? $trip->vehicle_no,
                    'basis' => $basis,
                    'rate' => $rate,
                    'amount' => $amount,
                    'credit_account_id' => $step['credit_account_id'] ?? null,
                    'status' => 'pending',
                ]);
                $logistics = round($logistics + $amount, 4);
            }

            $trip->update([
                'logistics_cost' => $logistics,
                'total_cost' => round($goodsCost + $logistics, 4),
            ]);

            return $trip->load('steps');
        });
    }

    /**
     * Capitalise the goods (if purchased) and every leg cost onto stock. This is
     * the landed-costing step: after it, the batch sits in inventory at its full
     * journey cost, ready to sell.
     */
    public function post(ConsignmentTrip $trip): ConsignmentTrip
    {
        if (! $trip->isDraft()) {
            throw new ConsignmentException('Sirf kacha (draft) trip pakka ho sakta hai.');
        }

        $trip->load('steps', 'item', 'warehouse', 'supplier');
        $item = $trip->item;
        $warehouse = $trip->warehouse;

        if (! $item || ! $warehouse) {
            throw new ConsignmentException('Trip ka maal aur godown theek chunein.');
        }
        if ((float) $trip->quantity <= 0) {
            throw new ConsignmentException('Trip ki tadaad zero se zyada honi chahiye.');
        }

        return DB::transaction(function () use ($trip, $item, $warehouse) {
            $locked = ConsignmentTrip::whereKey($trip->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'draft') {
                throw new ConsignmentException('Yeh trip ab kacha (draft) nahi raha.');
            }

            $date = $trip->trip_date->toDateString();
            $invAccount = AccountResolver::accountFor($item, $warehouse);
            $lines = [];
            $qty = round((float) $trip->quantity, 4);

            // Step 1 — how the goods enter stock. Purchased goods are received here
            // (Dr Inventory / Cr Payable|Cash). Manufactured goods are already in
            // stock from their work order, so nothing is received — the journey
            // steps below are identical either way.
            $goodsCost = round((float) $trip->goods_cost, 4);
            if ($trip->source === 'manufacture') {
                // The batch must really be in the godown, and its cost is what that stock
                // actually cost to make (the godown's average) — not a typed-in guess — so
                // the trip's profit is real.
                $balance = StockBalance::where('item_id', $item->id)->where('warehouse_id', $warehouse->id)->first();
                $onHand = (float) ($balance->quantity ?? 0);
                if ($onHand < $qty - 1e-6) {
                    throw new ConsignmentException(sprintf('%s mein %s ka sirf %s stock hai, trip %s ka hai — pehle maal banayein ya tadaad kam karein.',
                        $warehouse->name, $item->name, self::plainQty($onHand), self::plainQty($qty)));
                }
                $avgRate = $onHand > 0 ? round((float) $balance->value / $onHand, 4) : 0.0;
                $goodsCost = round($qty * $avgRate, 4);
                $trip->update(['goods_rate' => $avgRate, 'goods_cost' => $goodsCost]);
            }
            if ($trip->source === 'purchase' && $goodsCost > 1e-9) {
                $creditId = $trip->goods_credit_account_id ?: $this->accountByControl('ap');
                if (! $creditId) {
                    throw new ConsignmentException('Maal ki khareed kis khate se hui — khata chunein.');
                }
                // A payable always belongs to a supplier, so it shows in his khata and can be paid.
                $isPayable = Account::whereKey($creditId)->value('control_type') === 'ap';
                if ($isPayable && ! $trip->supplier) {
                    throw new ConsignmentException('Supplier chunein — maal udhaar par liya hai to udhaar kis ka hai?');
                }

                $this->inventory->receive($item, $warehouse, $qty, (float) $trip->goods_rate, [
                    'posting_date' => $date, 'source' => $trip, 'voucher_no' => $trip->number,
                    'entry_type' => 'receipt', 'remarks' => 'Trip ka maal',
                ]);
                $lines[] = LedgerLine::debit($invAccount, $goodsCost, 'Goods purchased');
                $lines[] = new LedgerLine(
                    accountId: (int) $creditId,
                    credit: $goodsCost,
                    description: 'Goods purchased',
                    partyType: $isPayable ? $trip->supplier->getMorphClass() : null,
                    partyId: $isPayable ? $trip->supplier_id : null,
                );
            }

            // Steps 2..n — each leg's cost is capitalised onto the goods.
            foreach ($trip->steps as $step) {
                $amount = round((float) $step->amount, 4);
                if ($amount <= 1e-9) {
                    continue;
                }
                $this->inventory->addLandedCost($item, $warehouse, $amount, [
                    'posting_date' => $date, 'source' => $trip, 'voucher_no' => $trip->number,
                    'remarks' => $step->label ?: ucfirst($step->type),
                ]);
                $label = $step->label ?: ucfirst(str_replace('_', ' ', $step->type));
                $lines[] = LedgerLine::debit($invAccount, $amount, $label);

                $creditId = $step->credit_account_id ?: $this->accountByControl('cash');
                if (! $creditId) {
                    throw new ConsignmentException("\"{$label}\" ka kharcha kis khate se diya — khata chunein.");
                }
                if (in_array(Account::whereKey($creditId)->value('control_type'), ['ar', 'ap'], true)) {
                    throw new ConsignmentException("\"{$label}\" ka kharcha Gahak / Supplier ke udhaar wale khate se nahi likh sakte — Cash, Bank ya koi aur khata chunein.");
                }
                $lines[] = LedgerLine::credit((int) $creditId, $amount, $label);
                $step->update(['status' => 'done']);
            }

            $journalId = null;
            if (count($lines) >= 2) {
                $journal = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $lines,
                    type: 'consignment_trip',
                    reference: $trip->number,
                    memo: $trip->memo ?: "Trip {$trip->number}",
                    source: $trip,
                ));
                $this->inventory->stampJournal($trip, $journal->id);
                $journalId = $journal->id;
            }

            $logistics = round((float) $trip->steps->sum('amount'), 4);
            $trip->update([
                'status' => 'posted',
                'journal_id' => $journalId,
                'logistics_cost' => $logistics,
                'total_cost' => round($goodsCost + $logistics, 4),
                'posted_at' => now(),
            ]);

            return $trip->fresh('steps');
        });
    }

    /**
     * Sell the batch and record Profit/Loss. The goods are issued at their landed
     * weighted-average cost, so COGS already carries every leg's cost.
     *
     * @param  array<string, mixed>  $data  sale_amount, customer_id?, sale_account_id?, settlement_date?
     */
    /**
     * Settle (sell) the trip across one or more customers. Each line is
     * {customer_id, quantity, amount}: the goods are relieved at landed WAC per
     * line and the sale value is booked as a receivable stamped to that customer,
     * so every buyer's khata is maintained from this one sale. Batch
     * Profit/Loss = total sale - total landed cost relieved.
     *
     * @param  array<string, mixed>  $data  lines[], settlement_date?
     */
    public function settle(ConsignmentTrip $trip, array $data): ConsignmentTrip
    {
        if (! $trip->isPosted()) {
            throw new ConsignmentException('Sirf pakka trip hi becha ja sakta hai.');
        }

        $saleLines = array_values($data['lines'] ?? []);
        if (empty($saleLines)) {
            throw new ConsignmentException('Kam az kam ek gahak likhein jise maal becha.');
        }

        $trip->load('item', 'warehouse');
        $item = $trip->item;
        $warehouse = $trip->warehouse;

        $totalQty = round(array_sum(array_map(fn ($l) => (float) $l['quantity'], $saleLines)), 4);
        if ($totalQty <= 0) {
            throw new ConsignmentException('Bechne wali tadaad zero se zyada honi chahiye.');
        }
        if ($totalQty > (float) $trip->quantity + 1e-6) {
            throw new ConsignmentException(sprintf('Aap %s bech rahe hain lekin trip mein sirf %s hai.',
                self::plainQty($totalQty), self::plainQty((float) $trip->quantity)));
        }

        $revenueAccount = $item->income_account_id ?: $this->accountByCode('4100');
        $cogsAccount = $item->cogs_account_id ?: $this->accountByCode('5100');
        $arAccount = $this->accountByControl('ar');
        if (! $revenueAccount || ! $cogsAccount) {
            throw new ConsignmentException("{$item->name} ka bikri ya laagat (COGS) khata set nahi — admin se rabta karein.");
        }
        if (! $arAccount) {
            throw new ConsignmentException('Udhaar (Accounts Receivable) ka khata nahi mila — admin se rabta karein.');
        }

        return DB::transaction(function () use ($trip, $item, $warehouse, $saleLines, $data, $revenueAccount, $cogsAccount, $arAccount) {
            $locked = ConsignmentTrip::whereKey($trip->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'posted') {
                throw new ConsignmentException('Yeh trip ab bechne ke liye baqi nahi.');
            }

            $date = $data['settlement_date'] ?? now()->toDateString();
            $invAccount = AccountResolver::accountFor($item, $warehouse);

            // The batch carries its OWN cost (goods + its legs). The godown may hold other
            // stock of the same maal at a different cost, so each sale is relieved at the
            // trip's per-unit cost; any pooled difference goes back onto the other stock.
            $tripQty = (float) $trip->quantity;
            $tripCost = round((float) $trip->total_cost, 4);
            $soldQty = 0.0;
            $soldCost = 0.0;

            $ledger = [];
            $saleRows = [];
            $issuedIds = [];
            $totalSale = 0.0;
            $totalCost = 0.0;

            foreach ($saleLines as $line) {
                $qty = round((float) $line['quantity'], 4);
                $amount = round((float) $line['amount'], 4);
                if ($qty <= 0) {
                    continue;
                }
                $customer = Customer::find($line['customer_id']);
                if (! $customer) {
                    throw new ConsignmentException('Har line par sahi gahak chunein.');
                }

                $soldQty = round($soldQty + $qty, 4);
                $target = abs($soldQty - $tripQty) < 1e-6
                    ? round($tripCost - $soldCost, 4)   // the last units take the rounding remainder
                    : round($tripCost * $qty / $tripQty, 4);
                $out = $this->inventory->issueAtCost($item, $warehouse, $qty, max($target, 0.0), [
                    'posting_date' => $date, 'source' => $trip, 'voucher_no' => $trip->number,
                    'entry_type' => 'issue', 'remarks' => "Trip ka maal {$customer->name} ko becha",
                ]);
                $cost = round((float) $out['value'], 4);
                $soldCost = round($soldCost + $cost, 4);
                foreach ($out['entries'] as $entry) {
                    $issuedIds[] = $entry->id;
                }

                // Receivable stamped to this customer -> shows in their khata.
                if ($amount > 1e-9) {
                    $ledger[] = new LedgerLine(
                        accountId: (int) $arAccount,
                        debit: $amount,
                        description: "Trip {$trip->number} sale",
                        partyType: $customer->getMorphClass(),
                        partyId: $customer->id,
                    );
                }

                $saleRows[] = [
                    'company_id' => $trip->company_id,
                    'customer_id' => $customer->id,
                    'quantity' => $qty,
                    'amount' => $amount,
                    'cost' => $cost,
                    'profit' => round($amount - $cost, 4),
                ];

                $totalSale = round($totalSale + $amount, 4);
                $totalCost = round($totalCost + $cost, 4);
            }

            if (empty($saleRows)) {
                throw new ConsignmentException('Kam az kam ek gahak aur us ki tadaad likhein.');
            }

            // Revenue and COGS aggregated (one line each keeps the journal tidy).
            if ($totalSale > 1e-9) {
                $ledger[] = LedgerLine::credit((int) $revenueAccount, $totalSale, "Trip {$trip->number} sales");
            }
            if ($totalCost > 1e-9) {
                $ledger[] = LedgerLine::debit((int) $cogsAccount, $totalCost, 'Cost of goods sold');
                $ledger[] = LedgerLine::credit($invAccount, $totalCost, 'Inventory relieved');
            }

            // Free maal given away at no cost moves stock without a journal.
            $journalId = null;
            if (count($ledger) >= 2) {
                $journalId = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $ledger,
                    type: 'consignment_trip_sale',
                    reference: $trip->number,
                    memo: "Trip {$trip->number} ki bikri",
                    source: $trip,
                ))->id;

                // Stamp the issue entries with the settlement journal (earlier
                // receipt/landed-cost entries keep their posting journal).
                StockLedgerEntry::whereIn('id', $issuedIds)->update(['journal_id' => $journalId]);
            }

            foreach ($saleRows as $row) {
                ConsignmentTripSale::create(array_merge($row, ['consignment_trip_id' => $trip->id]));
            }

            $trip->update([
                'status' => 'settled',
                'customer_id' => count($saleRows) === 1 ? $saleRows[0]['customer_id'] : null,
                'sale_account_id' => $arAccount,
                'sale_amount' => $totalSale,
                'cogs_total' => $totalCost,
                'profit' => round($totalSale - $totalCost, 4),
                'settlement_journal_id' => $journalId,
                'settled_at' => now(),
            ]);

            return $trip->fresh('steps', 'sales');
        });
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'consignment_trip'],
            ['prefix' => 'TRIP-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('consignment_trip');
    }

    private function accountByControl(string $control): ?int
    {
        return Account::where('control_type', $control)->value('id');
    }

    private function accountByCode(string $code): ?int
    {
        return Account::where('code', $code)->value('id');
    }

    /** A quantity without trailing zeros, for messages (12.5000 -> 12.5). */
    private static function plainQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
    }
}
