<?php

namespace App\Purchasing;

use App\Consignment\AccountResolver;
use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\GoodsReceipt;
use App\Models\NumberSequence;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrderLine;
use App\Models\StockLedgerEntry;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a goods receipt: receives each line into stock through the valuation
 * engine and books Dr Inventory / Cr Goods-Received-Not-Invoiced (GRNI). The
 * GRNI accrual is later cleared by the supplier's purchase bill.
 */
class GoodsReceiptService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(GoodsReceipt $grn): GoodsReceipt
    {
        if ($grn->isPosted()) {
            throw new PurchasingException('Yeh maal-aamad pehle hi pakki ho chuki hai.');
        }

        $grn->load('lines.item');
        if ($grn->lines->isEmpty()) {
            throw new PurchasingException('Kam az kam ek cheez daalein.');
        }

        $grni = Account::where('control_type', 'grni')->first();
        if (! $grni) {
            throw new PurchasingException('Maal-aamad ka khata (GRNI) nahi mila — admin se rabta karein.');
        }

        return DB::transaction(function () use ($grn, $grni) {
            $date = $grn->receipt_date->toDateString();
            $number = $this->allocateNumber();

            $inventoryNet = [];
            $total = 0.0;

            foreach ($grn->lines as $line) {
                $item = $line->item;
                // The godown's own stock khata wins (agent / transit godowns).
                $invAccount = AccountResolver::find($item, $grn->warehouse);
                if (! $invAccount) {
                    throw new PurchasingException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                }

                $this->inventory->receive($item, $grn->warehouse, (float) $line->quantity, (float) $line->rate, [
                    'posting_date' => $date,
                    'entry_type' => 'receipt',
                    'source' => $grn,
                    'voucher_no' => $number,
                    'remarks' => $line->description,
                ]);

                $value = round((float) $line->quantity * (float) $line->rate, 4);
                $inventoryNet[$invAccount] = round(($inventoryNet[$invAccount] ?? 0) + $value, 4);
                $total = round($total + $value, 4);

                if ($line->purchase_order_line_id) {
                    PurchaseOrderLine::whereKey($line->purchase_order_line_id)->increment('received_qty', (float) $line->quantity);
                }
            }

            // Free goods (bonus maal, samples — every rate 0) only move stock: there
            // is no money to book, so no voucher.
            $journalId = null;
            if ($total > 0.00005) {
                $lines = [];
                foreach ($inventoryNet as $accountId => $value) {
                    if ($value > 0.00005) {
                        $lines[] = LedgerLine::debit((int) $accountId, $value, 'Goods received');
                    }
                }
                $lines[] = LedgerLine::credit($grni->id, $total, 'Goods received not invoiced');

                $journal = $this->posting->post(new LedgerEntry(
                    entryDate: $date,
                    lines: $lines,
                    type: 'goods_receipt',
                    reference: $number,
                    memo: $grn->memo ?: "Maal aaya {$number}",
                    source: $grn,
                ));
                $journalId = $journal->id;

                $this->inventory->stampJournal($grn, $journalId);
            }

            $grn->update([
                'number' => $number,
                'status' => 'posted',
                'journal_id' => $journalId,
                'total_value' => $total,
                'posted_at' => now(),
            ]);

            $this->syncPurchaseOrderStatus($grn);

            return $grn;
        });
    }

    /**
     * "Galti? Cancel karein" on a maal-aamad: the goods leave the godown again and
     * a voucher undoes the GRNI accrual. Only while no pakka bill uses it (cancel
     * that bill first), and only if the goods are still in stock — maal that was
     * already sold or used can't be sent back from here.
     *
     * Stock leaves at the cost this receipt added it at (the average of the
     * stock that stays is corrected for that). Only if no stock is left to carry
     * the difference does it go to Inventory Variance (5500), so the stock value
     * and the ledger always stay equal.
     */
    public function cancel(GoodsReceipt $grn): GoodsReceipt
    {
        return DB::transaction(function () use ($grn) {
            $locked = GoodsReceipt::whereKey($grn->id)->lockForUpdate()->first();
            if (! $locked || $locked->isCancelled()) {
                throw new PurchasingException('Yeh maal-aamad pehle hi cancel ho chuki hai.');
            }
            if (! $locked->isPosted()) {
                throw new PurchasingException('Sirf pakki maal-aamad cancel ho sakti hai.');
            }
            $billNo = PurchaseBill::where('goods_receipt_id', $locked->id)->where('status', 'posted')->value('number');
            if ($billNo) {
                throw new PurchasingException("Is maal ka bill {$billNo} bana hua hai — pehle woh bill cancel karein.");
            }

            $grni = Account::where('control_type', 'grni')->first();
            if (! $grni) {
                throw new PurchasingException('Maal-aamad ka khata (GRNI) nahi mila — admin se rabta karein.');
            }

            $locked->load('lines.item', 'warehouse');
            $today = now()->toDateString();
            $inventoryOut = [];
            $issued = 0.0;
            $newIds = [];
            foreach ($locked->lines as $line) {
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }
                // Out at what this receipt brought it in at (qty × rate).
                $out = $this->inventory->issueAtCost($line->item, $locked->warehouse, $qty, round($qty * (float) $line->rate, 4), [
                    'posting_date' => $today,
                    'entry_type' => 'issue',
                    'source' => $locked,
                    'voucher_no' => $locked->number,
                    'remarks' => 'Maal-aamad cancel',
                ]);
                array_push($newIds, ...array_map(fn ($e) => $e->id, $out['entries']));
                $value = $out['value'];
                $accountId = AccountResolver::find($line->item, $locked->warehouse) ?? $line->item->inventory_account_id;
                $inventoryOut[$accountId] = round(($inventoryOut[$accountId] ?? 0) + $value, 4);
                $issued = round($issued + $value, 4);

                if ($line->purchase_order_line_id) {
                    $poLine = PurchaseOrderLine::whereKey($line->purchase_order_line_id)->lockForUpdate()->first();
                    $poLine?->update(['received_qty' => round(max(0, (float) $poLine->received_qty - $qty), 4)]);
                }
            }

            $accrued = round((float) $locked->total_value, 4);
            $lines = [];
            if ($accrued > 0.00005) {
                $lines[] = LedgerLine::debit($grni->id, $accrued, "Maal-aamad {$locked->number} cancel");
            }
            foreach ($inventoryOut as $accountId => $value) {
                if ($value > 0.00005) {
                    $lines[] = LedgerLine::credit((int) $accountId, $value, "Maal-aamad {$locked->number} cancel");
                }
            }
            $gap = round($issued - $accrued, 4);
            if (abs($gap) > 0.00005) {
                $variance = Account::where('code', '5500')->where('is_group', false)->first()
                    ?? Account::where('code', '5100')->where('is_group', false)->first();
                if (! $variance) {
                    throw new PurchasingException('Stock ke farq ka khata (5500) nahi mila — admin se rabta karein.');
                }
                $lines[] = $gap > 0
                    ? LedgerLine::debit($variance->id, $gap, 'Stock ki keemat ka farq')
                    : LedgerLine::credit($variance->id, -$gap, 'Stock ki keemat ka farq');
            }

            $journalId = null;
            if (count($lines) >= 2) {
                $journal = $this->posting->post(new LedgerEntry(
                    entryDate: $today,
                    lines: $lines,
                    type: 'goods_receipt_cancel',
                    reference: $locked->number,
                    memo: "Maal-aamad {$locked->number} cancel",
                    source: $locked,
                ));
                $journalId = $journal->id;
                StockLedgerEntry::whereIn('id', $newIds)->update(['journal_id' => $journalId]);
            }

            $locked->update([
                'status' => 'cancelled',
                'billed' => false,
                'cancel_journal_id' => $journalId,
                'cancelled_at' => now(),
            ]);
            $this->syncPurchaseOrderStatus($locked);

            $grn->refresh();

            return $grn;
        });
    }

    private function syncPurchaseOrderStatus(GoodsReceipt $grn): void
    {
        if (! $grn->purchase_order_id) {
            return;
        }

        $po = $grn->purchaseOrder()->with('lines')->first();
        if (! $po) {
            return;
        }

        $fullyReceived = $po->lines->every(fn ($l) => (float) $l->received_qty >= (float) $l->quantity - 1e-9);
        $po->update(['status' => $fullyReceived ? 'received' : 'confirmed']);
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'grn'],
            ['prefix' => 'GRN-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('grn');
    }
}
