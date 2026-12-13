<?php

namespace App\Consignment;

use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\ConsignmentDispatch;
use App\Models\ConsignmentExpense;
use App\Models\ConsignmentSettlement;
use App\Models\Item;
use App\Models\NumberSequence;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use App\Models\StockLedgerEntry;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Captures landed costs (freight, transport, loading, labour) against a
 * dispatch. Capitalised lines are allocated across the dispatch's on-hand items
 * (by value or quantity, residual forced onto the largest so shares sum exactly)
 * and applied via InventoryService::addLandedCost — Dr each item's consignment
 * inventory account / Cr cash|bank|accrued|AP. Non-capitalised lines go straight
 * to P&L.
 */
class ConsignmentExpenseService
{
    private const DEFAULT_PL = ['freight' => '5400', 'transport' => '6400', 'loading' => '6500', 'labour' => '6500', 'other' => '6900'];

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(ConsignmentExpense $expense): ConsignmentExpense
    {
        if ($expense->isPosted()) {
            throw new ConsignmentException('Yeh kharcha pehle hi pakka ho chuka hai.');
        }

        $expense->load('lines', 'dispatch.lines.item', 'warehouse');
        if ($expense->lines->isEmpty()) {
            throw new ConsignmentException('Kam az kam ek kharcha daalein.');
        }
        if ((int) $expense->warehouse_id !== (int) $expense->dispatch->to_warehouse_id) {
            throw new ConsignmentException('Kharcha usi agent ke godown par lagta hai jahan yeh dispatch gaya.');
        }
        if ($expense->dispatch->isReversed()) {
            throw new ConsignmentException('Yeh dispatch wapas ho chuka hai — is par ab kharcha nahi lag sakta.');
        }
        if ($expense->dispatch->status === 'in_transit') {
            throw new ConsignmentException('Maal abhi raaste mein hai — pehle agent ke godown mein wasool karein, phir kharcha lagayein.');
        }

        $credit = Account::find($expense->credit_account_id);
        if (! $credit) {
            throw new ConsignmentException('Paisa kis khate se gaya — theek khata chunein.');
        }

        return DB::transaction(function () use ($expense, $credit) {
            // Lock the parent dispatch so an expense and a reversal serialise on the same
            // row; re-check the state under the lock.
            $lockedDispatch = ConsignmentDispatch::whereKey($expense->consignment_dispatch_id)->lockForUpdate()->first();
            if (! $lockedDispatch || $lockedDispatch->status === 'reversed') {
                throw new ConsignmentException('Yeh dispatch wapas ho chuka hai — is par ab kharcha nahi lag sakta.');
            }

            $date = $expense->expense_date->toDateString();
            $number = $this->allocateNumber();

            $ecap = round((float) $expense->lines->where('capitalise', true)->sum('amount'), 4);
            $lines = [];
            $applied = 0.0; // sum actually capitalised onto stock — the GL debit derives from THIS, never ecap alone

            if ($ecap > 1e-9) {
                ['shares' => $shares, 'items' => $items] = $this->allocate($expense, $ecap);
                $capByAccount = []; // each item's own consignment inventory account
                foreach ($shares as $itemId => $share) {
                    if ($share > 1e-9) {
                        $this->inventory->addLandedCost($items[$itemId], $expense->warehouse, $share, [
                            'posting_date' => $date, 'source' => $expense, 'voucher_no' => $number, 'remarks' => 'Maal par kharcha',
                        ]);
                        $account = AccountResolver::accountFor($items[$itemId], $expense->warehouse);
                        $capByAccount[$account] = round(($capByAccount[$account] ?? 0) + $share, 4);
                        $applied = round($applied + $share, 4);
                    }
                }
                foreach ($capByAccount as $account => $amount) {
                    // Debit exactly what was added to stock, keeping the reconciliation invariant intact.
                    $lines[] = LedgerLine::debit((int) $account, $amount, 'Kharcha maal ki laagat mein');
                }
            }

            // Non-capitalised legs → straight to P&L
            $nonCapTotal = 0.0;
            foreach ($expense->lines->where('capitalise', false) as $line) {
                $amount = round((float) $line->amount, 4);
                if ($amount <= 1e-9) {
                    continue;
                }
                $accountId = $line->expense_account_id
                    ?? Account::where('code', self::DEFAULT_PL[$line->expense_type] ?? '6900')->value('id');
                if (! $accountId) {
                    throw new ConsignmentException('Is kharche ka khata nahi mila — admin se rabta karein.');
                }
                $lines[] = LedgerLine::debit((int) $accountId, $amount, ucfirst($line->expense_type));
                $nonCapTotal = round($nonCapTotal + $amount, 4);
            }

            if (in_array($credit->control_type, ['ar', 'ap'], true) && ! $expense->party_id) {
                throw new ConsignmentException('Supplier chunein — kharcha udhaar par hai to udhaar kis ka hai?');
            }

            $total = round($applied + $nonCapTotal, 4); // credit == sum of debits actually emitted
            $lines[] = new LedgerLine(
                accountId: $credit->id,
                credit: $total,
                description: "Agent wala kharcha {$number}",
                partyType: $expense->party_type,
                partyId: $expense->party_id,
            );

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $date,
                lines: $lines,
                type: 'consignment_expense',
                reference: $number,
                memo: $expense->memo ?: "Agent wala kharcha {$number}",
                source: $expense,
            ));
            $this->inventory->stampJournal($expense, $journal->id);

            $expense->update([
                'number' => $number,
                'status' => 'posted',
                'journal_id' => $journal->id,
                'posted_at' => now(),
            ]);

            return $expense;
        });
    }

    /**
     * Why this expense can't be reversed right now (Roman Urdu), or null when it can.
     *
     * The agent's godown pools every dispatch's stock of an item, so once ANY of that
     * stock has left the godown after this expense was capitalised (sold, returned,
     * moved, dispatch reversed …) part of this cost has left with it. Pulling the full
     * amount back off what is left would under-value that stock. Movements whose own
     * document was later undone (a reversed settlement, a cancelled durusti) don't count.
     */
    public function reversalBlocker(ConsignmentExpense $expense): ?string
    {
        if ($expense->isReversed()) {
            return 'Yeh kharcha pehle hi wapas ho chuka hai.';
        }
        if (! $expense->isPosted() || ! $expense->journal_id) {
            return 'Sirf pakka kharcha wapas ho sakta hai.';
        }

        $expense->loadMissing('dispatch');
        if ($expense->dispatch->isReversed()) {
            return 'Dispatch wapas ho chuka hai.';
        }
        if ($expense->dispatch->settlements()->where('status', 'posted')->exists()) {
            return 'Is dispatch ka hisaab (settlement) bana hua hai — pehle woh wapas karein, phir kharcha.';
        }

        $settlementType = (new ConsignmentSettlement)->getMorphClass();
        $adjustmentType = (new StockAdjustment)->getMorphClass();
        $capEntries = StockLedgerEntry::where('source_type', $expense->getMorphClass())
            ->where('source_id', $expense->id)
            ->where('entry_type', 'landed_cost')
            ->get();
        foreach ($capEntries as $cap) {
            $outflows = StockLedgerEntry::where('item_id', $cap->item_id)
                ->where('warehouse_id', $cap->warehouse_id)
                ->where('id', '>', $cap->id)
                ->where('quantity', '<', 0)
                ->get(['source_type', 'source_id']);
            foreach ($outflows as $out) {
                $undone = ($out->source_type === $settlementType
                        && ConsignmentSettlement::whereKey($out->source_id)->value('status') === 'reversed')
                    || ($out->source_type === $adjustmentType
                        && StockAdjustment::whereKey($out->source_id)->value('status') === 'cancelled');
                if (! $undone) {
                    return 'Is kharche ke baad agent ke godown se yeh maal nikal chuka hai (bika, wapas aaya ya bheja gaya) — '
                        .'kharche ka kuch hissa us maal ke saath chala gaya, is liye ab yeh kharcha wapas nahi ho sakta.';
                }
            }
        }

        return null;
    }

    /**
     * Reverse a posted expense: remove the capitalised value from stock (using the exact
     * per-item landed-cost entries it recorded) and post the mirror journal. Only allowed
     * while the stock it was capitalised onto is still intact (see reversalBlocker()).
     */
    public function reverse(ConsignmentExpense $expense): ConsignmentExpense
    {
        if ($reason = $this->reversalBlocker($expense)) {
            throw new ConsignmentException($reason);
        }

        return DB::transaction(function () use ($expense) {
            $locked = ConsignmentExpense::whereKey($expense->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'posted') {
                throw new ConsignmentException('Yeh kharcha ab wapas nahi ho sakta.');
            }

            $date = now()->toDateString();

            // Pull the capitalised value back out of stock, item by item, from the exact
            // landed-cost entries this expense wrote.
            $capEntries = StockLedgerEntry::where('source_type', $expense->getMorphClass())
                ->where('source_id', $expense->id)
                ->where('entry_type', 'landed_cost')
                ->get();

            foreach ($capEntries as $sle) {
                $amount = round((float) $sle->value, 4);
                if ($amount <= 1e-9) {
                    continue;
                }
                $item = Item::find($sle->item_id);
                $warehouse = Warehouse::find($sle->warehouse_id);
                if ($item && $warehouse) {
                    $this->inventory->removeLandedCost($item, $warehouse, $amount, [
                        'posting_date' => $date, 'source' => $expense,
                        'voucher_no' => $expense->number, 'remarks' => 'Kharcha wapas',
                    ]);
                }
            }

            // Mirror the whole expense journal (capitalised + P&L legs + credit account).
            $reversal = $this->posting->reverse($expense->journal, $date);

            $expense->update([
                'status' => 'reversed',
                'reversal_journal_id' => $reversal->id,
                'reversed_at' => now(),
            ]);

            return $expense->load('journal', 'reversalJournal');
        });
    }

    /**
     * Allocate the capitalised total across the dispatch's on-hand items.
     *
     * @return array{shares: array<int, float>, items: array<int, Item>}
     */
    private function allocate(ConsignmentExpense $expense, float $ecap): array
    {
        $basis = $expense->allocation_basis === 'quantity' ? 'quantity' : 'value';
        $weights = [];
        $items = [];

        foreach ($expense->dispatch->lines as $line) {
            $itemId = $line->item_id;
            if (isset($weights[$itemId])) {
                continue;
            }
            $balance = StockBalance::where('item_id', $itemId)->where('warehouse_id', $expense->warehouse_id)->first();
            if ((float) ($balance->quantity ?? 0) <= 0) {
                continue; // nothing on hand to carry the cost
            }
            $weight = $basis === 'quantity' ? (float) $balance->quantity : (float) $balance->value;
            if ($weight > 0) {
                $weights[$itemId] = $weight;
                $items[$itemId] = $line->item;
            }
        }

        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0) {
            throw new ConsignmentException('Agent ke godown mein is dispatch ka koi maal baqi nahi — kharcha kis par lagayein? "Maal mein shamil?" ka nishan hata kar seedha kharche mein daalein.');
        }

        $shares = [];
        foreach ($weights as $itemId => $weight) {
            $shares[$itemId] = round($ecap * $weight / $totalWeight, 4);
        }
        // Force the rounding residual onto the largest-weight line so shares sum exactly to ecap.
        $largestId = array_keys($weights, max($weights))[0];
        $shares[$largestId] = round($shares[$largestId] + ($ecap - array_sum($shares)), 4);

        return ['shares' => $shares, 'items' => $items];
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'consignment_expense'],
            ['prefix' => 'CEX-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('consignment_expense');
    }
}
