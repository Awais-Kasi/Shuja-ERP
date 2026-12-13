<?php

namespace App\Inventory;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\NumberSequence;
use App\Models\StockAdjustment;
use App\Models\StockLedgerEntry;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a stock adjustment: applies each line to the stock ledger and books a
 * single balanced journal — inventory accounts against the chosen offset
 * account (variance, opening equity, damage expense, …).
 */
class StockAdjustmentService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(StockAdjustment $adjustment): StockAdjustment
    {
        if ($adjustment->isPosted()) {
            throw new InventoryException('Yeh stock durusti pehle hi pakki ho chuki hai.');
        }

        $adjustment->load('lines.item', 'lines.warehouse');

        if ($adjustment->lines->isEmpty()) {
            throw new InventoryException('Kam az kam ek cheez daalein.');
        }
        if (! $adjustment->offset_account_id) {
            throw new InventoryException('Dusra khata chunein.');
        }

        return DB::transaction(function () use ($adjustment) {
            $date = $adjustment->adjustment_date->toDateString();
            // Number first, so every stock-ledger row carries the ADJ- voucher no.
            $number = $this->allocateNumber();
            $inventoryNet = [];   // account_id => net debit
            $offsetNet = 0.0;     // net debit on the offset account

            foreach ($adjustment->lines as $line) {
                $item = $line->item;
                $warehouse = $line->warehouse;
                $accountId = $item->inventory_account_id;

                if (! $accountId) {
                    throw new InventoryException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                }

                $meta = [
                    'posting_date' => $date,
                    'entry_type' => $adjustment->reason === 'opening' ? 'opening' : 'adjustment',
                    'source' => $adjustment,
                    'voucher_no' => $number,
                    'remarks' => $line->description,
                ];

                $qty = (float) $line->quantity;

                if ($qty > 0) {
                    $this->inventory->receive($item, $warehouse, $qty, (float) $line->rate, $meta);
                    $value = round($qty * (float) $line->rate, 4);
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) + $value, 4);
                    $offsetNet = round($offsetNet - $value, 4);
                } elseif ($qty < 0) {
                    $sle = $this->inventory->issue($item, $warehouse, abs($qty), $meta);
                    $value = abs((float) $sle->value);
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) - $value, 4);
                    $offsetNet = round($offsetNet + $value, 4);
                }
            }

            $lines = [];
            foreach ($inventoryNet as $accountId => $net) {
                if ($net > 0.005) {
                    $lines[] = LedgerLine::debit((int) $accountId, $net, "Stock durusti {$number}");
                } elseif ($net < -0.005) {
                    $lines[] = LedgerLine::credit((int) $accountId, -$net, "Stock durusti {$number}");
                }
            }
            if ($offsetNet > 0.005) {
                $lines[] = LedgerLine::debit($adjustment->offset_account_id, $offsetNet, "Stock durusti {$number}");
            } elseif ($offsetNet < -0.005) {
                $lines[] = LedgerLine::credit($adjustment->offset_account_id, -$offsetNet, "Stock durusti {$number}");
            }

            $journalId = null;
            if (count($lines) >= 2) {
                $journal = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $lines,
                    type: 'stock_adjustment',
                    reference: $number,
                    memo: $adjustment->memo ?: "Stock durusti {$number}",
                    source: $adjustment,
                ));
                $journalId = $journal->id;
                $this->inventory->stampJournal($adjustment, $journalId);
            }

            $adjustment->update([
                'number' => $number,
                'status' => 'posted',
                'journal_id' => $journalId,
                'posted_at' => now(),
            ]);

            return $adjustment;
        });
    }

    /**
     * "Galti? Cancel karein" on a stock durusti: every line moves the other way
     * (stock that was added goes out at its current cost, stock that was taken
     * out comes back at the cost it left at) and the same "dusra khata" takes the
     * opposite side, so stock and the ledger both return to where they were.
     */
    public function cancel(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            $locked = StockAdjustment::whereKey($adjustment->id)->lockForUpdate()->first();
            if (! $locked || $locked->isCancelled()) {
                throw new InventoryException('Yeh stock durusti pehle hi cancel ho chuki hai.');
            }
            if (! $locked->isPosted()) {
                throw new InventoryException('Sirf pakki stock durusti cancel ho sakti hai.');
            }

            $locked->load('lines.item', 'lines.warehouse');
            // The movements the durusti made, in line order (lines of 0 made none).
            $original = StockLedgerEntry::query()
                ->where('source_type', $locked->getMorphClass())
                ->where('source_id', $locked->id)
                ->orderBy('id')
                ->get()
                ->values();

            $today = now()->toDateString();
            $inventoryNet = [];
            $offsetNet = 0.0;
            $moved = 0;
            $newIds = [];
            foreach ($locked->lines as $line) {
                $qty = (float) $line->quantity;
                if (abs($qty) < 1e-9) {
                    continue;
                }
                $sle = $original->get($moved++);
                $meta = [
                    'posting_date' => $today,
                    'entry_type' => 'adjustment',
                    'source' => $locked,
                    'voucher_no' => $locked->number,
                    'remarks' => 'Stock durusti cancel',
                ];
                $accountId = $line->item->inventory_account_id;

                if ($qty > 0) {
                    // It was added — take it out again at the rate it came in at
                    // (fails if it was already used).
                    $added = $sle ? abs((float) $sle->value) : round($qty * (float) $line->rate, 4);
                    $out = $this->inventory->issueAtCost($line->item, $line->warehouse, $qty, $added, $meta);
                    array_push($newIds, ...array_map(fn ($e) => $e->id, $out['entries']));
                    $value = $out['value'];
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) - $value, 4);
                    $offsetNet = round($offsetNet + $value, 4);
                } else {
                    // It was taken out — put it back at the cost it left at.
                    $unit = $sle && abs((float) $sle->quantity) > 1e-9
                        ? round(abs((float) $sle->value) / abs((float) $sle->quantity), 6)
                        : 0.0;
                    $in = $this->inventory->receive($line->item, $line->warehouse, abs($qty), $unit, $meta);
                    $newIds[] = $in->id;
                    $value = abs((float) $in->value);
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) + $value, 4);
                    $offsetNet = round($offsetNet - $value, 4);
                }
            }

            $lines = [];
            foreach ($inventoryNet as $accountId => $net) {
                if ($net > 0.00005) {
                    $lines[] = LedgerLine::debit((int) $accountId, $net, "Stock durusti {$locked->number} cancel");
                } elseif ($net < -0.00005) {
                    $lines[] = LedgerLine::credit((int) $accountId, -$net, "Stock durusti {$locked->number} cancel");
                }
            }
            if ($offsetNet > 0.00005) {
                $lines[] = LedgerLine::debit($locked->offset_account_id, $offsetNet, "Stock durusti {$locked->number} cancel");
            } elseif ($offsetNet < -0.00005) {
                $lines[] = LedgerLine::credit($locked->offset_account_id, -$offsetNet, "Stock durusti {$locked->number} cancel");
            }

            $journalId = null;
            if (count($lines) >= 2) {
                $journal = $this->posting->post(new LedgerEntry(
                    entryDate: $today,
                    lines: $lines,
                    type: 'stock_adjustment_cancel',
                    reference: $locked->number,
                    memo: "Stock durusti {$locked->number} cancel",
                    source: $locked,
                ));
                $journalId = $journal->id;
                StockLedgerEntry::whereIn('id', $newIds)->update(['journal_id' => $journalId]);
            }

            $locked->update(['status' => 'cancelled', 'cancel_journal_id' => $journalId, 'cancelled_at' => now()]);
            $adjustment->refresh();

            return $adjustment;
        });
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'stock_adjustment'],
            ['prefix' => 'ADJ-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('stock_adjustment');
    }
}
