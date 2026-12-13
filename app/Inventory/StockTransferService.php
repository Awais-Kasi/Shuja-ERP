<?php

namespace App\Inventory;

use App\Consignment\AccountResolver;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\NumberSequence;
use App\Models\StockTransfer;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a warehouse-to-warehouse transfer. Stock (and its valued cost) leaves
 * the source warehouse and enters the destination at the same relieved rate, so
 * total inventory value is unchanged. When the two godowns sit on different GL
 * inventory accounts (e.g. an agent's consignment godown on 1124) a reclass
 * journal moves the value too — Dr destination account / Cr source account — so
 * every godown's stock keeps matching its ledger line.
 */
class StockTransferService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(StockTransfer $transfer): StockTransfer
    {
        if ($transfer->isPosted()) {
            throw new InventoryException('Yeh transfer pehle hi pakka ho chuka hai.');
        }
        if ((int) $transfer->from_warehouse_id === (int) $transfer->to_warehouse_id) {
            throw new InventoryException('Kahan se aur kahan ko — dono godown alag hone chahiye.');
        }

        $transfer->load('lines.item', 'fromWarehouse', 'toWarehouse');

        if (! $transfer->fromWarehouse || ! $transfer->toWarehouse) {
            throw new InventoryException('Godown theek se chunein.');
        }
        if ($transfer->lines->isEmpty()) {
            throw new InventoryException('Kam az kam ek maal daalein.');
        }

        return DB::transaction(function () use ($transfer) {
            $date = $transfer->transfer_date->toDateString();
            $number = $this->allocateNumber();
            $net = []; // account_id => net debit (reclass between godown accounts)

            foreach ($transfer->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;

                if ($qty <= 0) {
                    continue;
                }
                if (! $item) {
                    throw new InventoryException('Maal theek se chunein.');
                }

                $out = $this->inventory->issue($item, $transfer->fromWarehouse, $qty, [
                    'posting_date' => $date,
                    'entry_type' => 'transfer_out',
                    'source' => $transfer,
                    'voucher_no' => $number,
                    'remarks' => $line->description,
                ]);

                $value = abs((float) $out->value);
                $rate = $value / $qty;

                $this->inventory->receive($item, $transfer->toWarehouse, $qty, $rate, [
                    'posting_date' => $date,
                    'entry_type' => 'transfer_in',
                    'source' => $transfer,
                    'voucher_no' => $number,
                    'remarks' => $line->description,
                ]);

                $fromAccount = AccountResolver::find($item, $transfer->fromWarehouse);
                $toAccount = AccountResolver::find($item, $transfer->toWarehouse);
                if ($fromAccount !== $toAccount && $value > 0.00005) {
                    if (! $fromAccount || ! $toAccount) {
                        throw new InventoryException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                    }
                    $net[$toAccount] = round(($net[$toAccount] ?? 0) + $value, 4);
                    $net[$fromAccount] = round(($net[$fromAccount] ?? 0) - $value, 4);
                }
            }

            $journalId = null;
            $lines = [];
            foreach ($net as $accountId => $amount) {
                if ($amount > 0.00005) {
                    $lines[] = LedgerLine::debit((int) $accountId, $amount, "Maal transfer {$number}");
                } elseif ($amount < -0.00005) {
                    $lines[] = LedgerLine::credit((int) $accountId, -$amount, "Maal transfer {$number}");
                }
            }
            if (count($lines) >= 2) {
                $journalId = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $lines,
                    type: 'stock_transfer',
                    reference: $number,
                    memo: $transfer->memo ?: "Maal transfer {$number}",
                    source: $transfer,
                ))->id;
                $this->inventory->stampJournal($transfer, $journalId);
            }

            $transfer->update([
                'number' => $number,
                'status' => 'posted',
                'journal_id' => $journalId,
                'posted_at' => now(),
            ]);

            return $transfer;
        });
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'stock_transfer'],
            ['prefix' => 'TRF-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('stock_transfer');
    }
}
