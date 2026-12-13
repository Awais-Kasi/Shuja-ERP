<?php

namespace App\Inventory;

use App\Consignment\AccountResolver;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Item;
use App\Models\NumberSequence;
use App\Models\StockAdjustment;
use App\Models\StockLedgerEntry;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a stock adjustment: applies each line to the stock ledger and books a
 * single balanced journal — inventory accounts against the chosen offset
 * account (variance, opening equity, damage expense, …).
 */
class StockAdjustmentService
{
    /** Below this a GL line is dropped (PostingEngine keeps 4 decimals). */
    private const DUST = 0.00005;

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

            foreach ($adjustment->lines as $line) {
                $item = $line->item;
                $warehouse = $line->warehouse;
                $accountId = $this->inventoryAccount($item, $warehouse);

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
                } elseif ($qty < 0) {
                    $sle = $this->inventory->issue($item, $warehouse, abs($qty), $meta);
                    $value = abs((float) $sle->value);
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) - $value, 4);
                }
            }

            $journalId = $this->postJournal($inventoryNet, (int) $adjustment->offset_account_id, $date, 'stock_adjustment', $number,
                $adjustment->memo ?: "Stock durusti {$number}", "Stock durusti {$number}", $adjustment);
            if ($journalId) {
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
     * Lines are undone LAST-FIRST, so a durusti that added 10 and then took 3
     * of the same maal undoes the 3 before taking the 10 back out.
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

            $moves = [];
            $moved = 0;
            foreach ($locked->lines as $line) {
                if (abs((float) $line->quantity) < 1e-9) {
                    continue;
                }
                $moves[] = [$line, $original->get($moved++)];
            }

            $today = now()->toDateString();
            $inventoryNet = [];
            $newIds = [];
            foreach (array_reverse($moves) as [$line, $sle]) {
                $qty = (float) $line->quantity;
                $meta = [
                    'posting_date' => $today,
                    'entry_type' => 'adjustment',
                    'source' => $locked,
                    'voucher_no' => $locked->number,
                    'remarks' => 'Stock durusti cancel',
                ];
                $accountId = $this->inventoryAccount($line->item, $line->warehouse);

                if ($qty > 0) {
                    // It was added — take it out again at the rate it came in at
                    // (fails if it was already used). FIFO draws this line's own layer.
                    $added = $sle ? abs((float) $sle->value) : round($qty * (float) $line->rate, 4);
                    $out = $this->inventory->issueAtCost($line->item, $line->warehouse, $qty, $added,
                        $sle ? $meta + ['layer_sle_id' => $sle->id] : $meta);
                    array_push($newIds, ...array_map(fn ($e) => $e->id, $out['entries']));
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) - $out['value'], 4);
                } else {
                    // It was taken out — put it back at the cost it left at.
                    $unit = $sle && abs((float) $sle->quantity) > 1e-9
                        ? round(abs((float) $sle->value) / abs((float) $sle->quantity), 6)
                        : 0.0;
                    $in = $this->inventory->receive($line->item, $line->warehouse, abs($qty), $unit, $meta);
                    $newIds[] = $in->id;
                    $inventoryNet[$accountId] = round(($inventoryNet[$accountId] ?? 0) + abs((float) $in->value), 4);
                }
            }

            $journalId = $this->postJournal($inventoryNet, (int) $locked->offset_account_id, $today, 'stock_adjustment_cancel',
                (string) $locked->number, "Stock durusti {$locked->number} cancel", "Stock durusti {$locked->number} cancel", $locked);
            if ($journalId) {
                StockLedgerEntry::whereIn('id', $newIds)->update(['journal_id' => $journalId]);
            }

            $locked->update(['status' => 'cancelled', 'cancel_journal_id' => $journalId, 'cancelled_at' => now()]);
            $adjustment->refresh();

            return $adjustment;
        });
    }

    /**
     * One journal: each inventory account's net against the offset account. The
     * offset is the exact opposite of the lines actually emitted, so a dust-sized
     * line can never unbalance the voucher. Null when nothing needs booking.
     *
     * @param  array<int|string, float>  $inventoryNet  account_id => net debit
     */
    private function postJournal(array $inventoryNet, int $offsetAccountId, string $date, string $type, string $reference, string $memo, string $description, StockAdjustment $source): ?int
    {
        $lines = [];
        $emitted = 0.0;
        foreach ($inventoryNet as $accountId => $net) {
            if ($net > self::DUST) {
                $lines[] = LedgerLine::debit((int) $accountId, $net, $description);
                $emitted = round($emitted + $net, 4);
            } elseif ($net < -self::DUST) {
                $lines[] = LedgerLine::credit((int) $accountId, -$net, $description);
                $emitted = round($emitted + $net, 4);
            }
        }
        if ($emitted > self::DUST) {
            $lines[] = LedgerLine::credit($offsetAccountId, $emitted, $description);
        } elseif ($emitted < -self::DUST) {
            $lines[] = LedgerLine::debit($offsetAccountId, -$emitted, $description);
        }

        if (count($lines) < 2) {
            return null;
        }

        return $this->posting->post(new LedgerEntry(
            entryDate: $date,
            lines: $lines,
            type: $type,
            reference: $reference,
            memo: $memo,
            source: $source,
        ))->id;
    }

    /** The GL account this godown's stock of this maal sits on (godown override first). */
    private function inventoryAccount(Item $item, Warehouse $warehouse): int
    {
        return AccountResolver::find($item, $warehouse)
            ?? throw new InventoryException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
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
