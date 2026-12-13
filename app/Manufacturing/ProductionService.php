<?php

namespace App\Manufacturing;

use App\Consignment\AccountResolver;
use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\WorkOrder;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Drives a work order through production:
 *
 *  issueMaterials(): consume components at cost →  Dr WIP / Cr Raw Material Inventory
 *  complete():       apply overhead and receive the finished good at its produced
 *                    unit cost →  Dr WIP / Cr Overhead, then Dr Finished Goods / Cr WIP
 *
 * Across both steps WIP nets to zero and the finished good enters stock at
 * (materials + overhead) / quantity. Both steps lock the work order row and
 * re-check its status, so a double click can never issue or complete twice.
 * Zero-cost materials (stock entered without a rate) move stock without a journal.
 */
class ProductionService
{
    /** Below this a GL line is dropped (PostingEngine keeps 4 decimals). */
    private const DUST = 0.00005;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function issueMaterials(WorkOrder $wo): WorkOrder
    {
        if ($wo->status !== 'draft') {
            throw new ManufacturingException('Is work order ka maal pehle hi istemaal ho chuka hai.');
        }

        $wip = Account::where('control_type', 'wip')->first();
        if (! $wip) {
            throw new ManufacturingException('Work-in-Progress (WIP) ka khata nahi mila — admin se rabta karein.');
        }

        return DB::transaction(function () use ($wo, $wip) {
            $locked = WorkOrder::whereKey($wo->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'draft') {
                throw new ManufacturingException('Is work order ka maal pehle hi istemaal ho chuka hai.');
            }

            $locked->load('lines.componentItem', 'sourceWarehouse');
            if ($locked->lines->isEmpty()) {
                throw new ManufacturingException('Is work order mein koi maal (component) nahi.');
            }
            if (! $locked->sourceWarehouse) {
                throw new ManufacturingException('Kis godown se maal nikle — godown theek se chunein.');
            }

            $date = $locked->order_date->toDateString();
            $inventoryByAccount = [];

            foreach ($locked->lines as $line) {
                $item = $line->componentItem;
                $accountId = AccountResolver::find($item, $locked->sourceWarehouse);
                if (! $accountId) {
                    throw new ManufacturingException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                }
                if ((float) $line->quantity <= 0) {
                    continue;
                }

                $sle = $this->inventory->issue($item, $locked->sourceWarehouse, (float) $line->quantity, [
                    'posting_date' => $date,
                    'entry_type' => 'issue',
                    'source' => $locked,
                    'voucher_no' => $locked->number,
                    'remarks' => 'Production mein istemaal',
                ]);
                $cost = abs((float) $sle->value);
                $inventoryByAccount[$accountId] = round(($inventoryByAccount[$accountId] ?? 0) + $cost, 4);

                $line->update(['issued_qty' => $line->quantity]);
            }

            // WIP takes exactly what the credit lines relieve — never unbalanced by dust.
            $lines = [];
            $materialCost = 0.0;
            foreach ($inventoryByAccount as $accountId => $cost) {
                if ($cost > self::DUST) {
                    $lines[] = LedgerLine::credit((int) $accountId, $cost, 'Production mein maal istemaal');
                    $materialCost = round($materialCost + $cost, 4);
                }
            }

            $journalId = null;
            if ($lines !== []) {
                array_unshift($lines, LedgerLine::debit($wip->id, $materialCost, 'WIP — maal'));
                $journalId = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $lines,
                    type: 'production_issue',
                    reference: $locked->number,
                    memo: "Work order {$locked->number} — maal istemaal",
                    source: $locked,
                ))->id;
                $this->inventory->stampJournal($locked, $journalId);
            }

            $locked->update([
                'status' => 'in_progress',
                'material_cost' => $materialCost,
                'issue_journal_id' => $journalId,
                'issued_at' => now(),
            ]);
            $wo->refresh();

            return $wo;
        });
    }

    /**
     * Finish production: the finished maal enters stock TODAY (the day it is
     * actually made), at materials + overhead.
     */
    public function complete(WorkOrder $wo, float $overhead = 0, ?int $overheadAccountId = null): WorkOrder
    {
        if ($wo->status !== 'in_progress') {
            throw new ManufacturingException('Pehle maal istemaal karein, phir production mukammal karein.');
        }

        $wip = Account::where('control_type', 'wip')->first();
        if (! $wip) {
            throw new ManufacturingException('Work-in-Progress (WIP) ka khata nahi mila — admin se rabta karein.');
        }
        $overhead = round(max($overhead, 0), 4);

        return DB::transaction(function () use ($wo, $wip, $overhead, $overheadAccountId) {
            $locked = WorkOrder::whereKey($wo->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'in_progress') {
                throw new ManufacturingException('Yeh work order pehle hi mukammal ho chuka hai.');
            }

            $locked->load('item', 'targetWarehouse');
            if (! $locked->targetWarehouse) {
                throw new ManufacturingException('Tayyar maal kis godown mein jaye — godown theek se chunein.');
            }
            $fgAccount = AccountResolver::find($locked->item, $locked->targetWarehouse);
            if (! $fgAccount) {
                throw new ManufacturingException("{$locked->item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
            }

            $date = now()->toDateString();
            $totalCost = round((float) $locked->material_cost + $overhead, 4);
            $qty = (float) $locked->quantity;
            $unitCost = $qty > 0 ? $totalCost / $qty : 0.0;

            // Receive finished goods at produced unit cost.
            $sle = $this->inventory->receive($locked->item, $locked->targetWarehouse, $qty, $unitCost, [
                'posting_date' => $date,
                'entry_type' => 'receipt',
                'source' => $locked,
                'voucher_no' => $locked->number,
                'remarks' => 'Production se tayyar maal',
            ]);
            $fgValue = abs((float) $sle->value);

            $lines = [];
            if ($overhead > self::DUST) {
                $overheadAccount = $overheadAccountId
                    ? Account::find($overheadAccountId)
                    : ($locked->overhead_account_id ? Account::find($locked->overhead_account_id) : Account::where('code', '5200')->first());
                if (! $overheadAccount) {
                    throw new ManufacturingException('Overhead / mazdoori ka khata (5200) nahi mila — koi aur khata chunein.');
                }
                $lines[] = LedgerLine::debit($wip->id, $overhead, 'WIP — overhead');
                $lines[] = LedgerLine::credit($overheadAccount->id, $overhead, 'Overhead lagaya');
            }
            if ($fgValue > self::DUST) {
                $lines[] = LedgerLine::debit($fgAccount, $fgValue, 'Tayyar maal bana');
                $lines[] = LedgerLine::credit($wip->id, $fgValue, 'WIP se tayyar maal');
            }

            $journalId = null;
            if (count($lines) >= 2) {
                $journalId = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $lines,
                    type: 'production_complete',
                    reference: $locked->number,
                    memo: "Work order {$locked->number} — production mukammal",
                    source: $locked,
                ))->id;
                $sle->update(['journal_id' => $journalId]); // only the FG receipt; material SLEs keep the issue journal
            }

            $locked->update([
                'status' => 'completed',
                'overhead_cost' => $overhead,
                'produced_cost' => $fgValue,
                'overhead_account_id' => $overheadAccountId ?? $locked->overhead_account_id,
                'completion_journal_id' => $journalId,
                'completed_at' => now(),
            ]);
            $wo->refresh();

            return $wo;
        });
    }
}
