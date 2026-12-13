<?php

namespace App\Consignment;

use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\ConsignmentDispatch;
use App\Models\NumberSequence;
use App\Models\StockLedgerEntry;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Ships owned goods to a consignment warehouse. Stock moves via the
 * issue()+receive() loop; because the two locations resolve to different GL
 * accounts, one reclass journal is posted: Dr Inventory-on-Consignment (1124) /
 * Cr the source inventory account. No sale is recognised — the goods are still
 * owned by the company. Zero-cost stock moves without a journal (nothing to book).
 */
class ConsignmentDispatchService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(ConsignmentDispatch $dispatch): ConsignmentDispatch
    {
        if ($dispatch->isPosted()) {
            throw new ConsignmentException('Yeh dispatch pehle hi pakka ho chuka hai.');
        }

        $dispatch->load('lines.item', 'fromWarehouse', 'toWarehouse');

        if ($dispatch->lines->isEmpty()) {
            throw new ConsignmentException('Kam az kam ek maal daalein.');
        }
        if ((int) $dispatch->from_warehouse_id === (int) $dispatch->to_warehouse_id) {
            throw new ConsignmentException('Kahan se aur agent ka godown — dono alag hone chahiye.');
        }
        if (! $dispatch->fromWarehouse || ! $dispatch->toWarehouse) {
            throw new ConsignmentException('Godown theek se chunein.');
        }
        if ($dispatch->toWarehouse->type !== 'consignment') {
            throw new ConsignmentException('Maal sirf agent (consignment) wale godown mein bheja ja sakta hai.');
        }

        // Optional two-step shipping: issue into Goods-in-Transit now, land on consignment
        // at receipt. Leaves the dispatch 'in_transit' (not settleable until received).
        if ($dispatch->via_transit) {
            return $this->postToTransit($dispatch);
        }

        return DB::transaction(function () use ($dispatch) {
            $date = $dispatch->dispatch_date->toDateString();
            $number = $this->allocateNumber();

            $net = []; // account => net debit (consignment account up, source account down)

            foreach ($dispatch->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }

                $out = $this->inventory->issue($item, $dispatch->fromWarehouse, $qty, [
                    'posting_date' => $date, 'entry_type' => 'issue', 'source' => $dispatch,
                    'voucher_no' => $number, 'remarks' => 'Agent ko maal bheja',
                ]);
                $cost = abs((float) $out->value);
                $rate = $cost / $qty;

                $this->inventory->receive($item, $dispatch->toWarehouse, $qty, $rate, [
                    'posting_date' => $date, 'entry_type' => 'receipt', 'source' => $dispatch,
                    'voucher_no' => $number, 'remarks' => 'Agent ko maal bheja',
                ]);

                $line->update(['dispatch_rate' => round($rate, 4), 'dispatch_value' => round($cost, 4)]);

                $toAccount = AccountResolver::accountFor($item, $dispatch->toWarehouse);
                $fromAccount = AccountResolver::accountFor($item, $dispatch->fromWarehouse);
                $net[$toAccount] = round(($net[$toAccount] ?? 0) + $cost, 4);
                $net[$fromAccount] = round(($net[$fromAccount] ?? 0) - $cost, 4);
            }

            $journalId = $this->postIfAny($this->netLines($net, 'Agent ke paas maal', 'Godown se agent ko maal'), $date,
                'consignment_dispatch', $number, $dispatch->memo ?: "Agent ko maal {$number}", $dispatch);
            if ($journalId) {
                $this->inventory->stampJournal($dispatch, $journalId);
            }

            $dispatch->update([
                'number' => $number,
                'status' => 'posted',
                'journal_id' => $journalId,
                'posted_at' => now(),
            ]);

            return $dispatch;
        });
    }

    /**
     * Reverse a posted, untouched dispatch: move the goods back from the consignment
     * warehouse to the source and post the mirror reclass (Dr source inventory / Cr
     * Inventory-on-Consignment). Only a dispatch with no POSTED settlements and no
     * POSTED capitalised expenses can be reversed — reversed ones have already been
     * undone, so they no longer stand in the way.
     */
    public function reverse(ConsignmentDispatch $dispatch): ConsignmentDispatch
    {
        if ($dispatch->status === 'draft') {
            throw new ConsignmentException('Kachcha dispatch — wapas karne ko kuch nahi.');
        }
        if ($dispatch->isReversed()) {
            throw new ConsignmentException('Yeh dispatch pehle hi wapas ho chuka hai.');
        }
        // An in-transit dispatch is reversed by returning the goods from transit to source.
        if ($dispatch->status === 'in_transit') {
            return $this->reverseInTransit($dispatch);
        }
        if ($dispatch->status !== 'posted') {
            throw new ConsignmentException('Is dispatch ka hisaab (settlement) ho chuka hai — pehle woh hisaab wapas karein.');
        }
        if ($this->hasPostedSettlements($dispatch)) {
            throw new ConsignmentException('Is dispatch ka hisaab (settlement) bana hua hai — pehle woh wapas karein.');
        }
        if ($this->hasPostedExpenses($dispatch)) {
            throw new ConsignmentException('Is dispatch par kharcha (freight waghera) laga hua hai — pehle woh kharcha wapas karein.');
        }

        $dispatch->load('lines.item', 'fromWarehouse', 'toWarehouse');

        return DB::transaction(function () use ($dispatch) {
            // Serialise concurrent reversals against the locked row, and re-run the
            // settlement/expense guards under the lock — an expense post never changes the
            // dispatch status, so a status-only re-check could miss one that committed
            // between the pre-transaction guard and here.
            $locked = ConsignmentDispatch::whereKey($dispatch->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'posted') {
                throw new ConsignmentException('Yeh dispatch ab wapas nahi ho sakta.');
            }
            if ($this->hasPostedSettlements($dispatch) || $this->hasPostedExpenses($dispatch)) {
                throw new ConsignmentException('Is dispatch par abhi hisaab ya kharcha lag gaya — ab yeh wapas nahi ho sakta.');
            }

            $date = now()->toDateString();
            $sleIds = [];
            $net = []; // source account up, consignment account down

            foreach ($dispatch->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }

                $out = $this->inventory->issue($item, $dispatch->toWarehouse, $qty, [
                    'posting_date' => $date, 'entry_type' => 'issue', 'source' => $dispatch,
                    'voucher_no' => $dispatch->number, 'remarks' => 'Agent wala dispatch wapas',
                ]);
                $sleIds[] = $out->id;
                $cost = abs((float) $out->value);
                $rate = $cost / $qty;

                $in = $this->inventory->receive($item, $dispatch->fromWarehouse, $qty, $rate, [
                    'posting_date' => $date, 'entry_type' => 'receipt', 'source' => $dispatch,
                    'voucher_no' => $dispatch->number, 'remarks' => 'Agent wala dispatch wapas',
                ]);
                $sleIds[] = $in->id;

                $fromAccount = AccountResolver::accountFor($item, $dispatch->fromWarehouse);
                $toAccount = AccountResolver::accountFor($item, $dispatch->toWarehouse);
                $net[$fromAccount] = round(($net[$fromAccount] ?? 0) + $cost, 4);
                $net[$toAccount] = round(($net[$toAccount] ?? 0) - $cost, 4);
            }

            $journalId = $this->postIfAny($this->netLines($net, 'Agent se maal wapas godown mein', 'Agent ke paas maal wapas'), $date,
                'consignment_dispatch_reversal', (string) $dispatch->number, "Dispatch {$dispatch->number} wapas", $dispatch);

            // Stamp ONLY the reversal's own stock entries — stampJournal() would re-point
            // the original dispatch entries too, since it matches by source.
            if ($journalId) {
                StockLedgerEntry::whereIn('id', $sleIds)->update(['journal_id' => $journalId]);
            }

            $dispatch->update([
                'status' => 'reversed',
                'reversal_journal_id' => $journalId,
                'reversed_at' => now(),
            ]);

            return $dispatch->load('journal', 'reversalJournal', 'lines.item');
        });
    }

    /** Settlements that still count (a reversed one has been undone). */
    public function hasPostedSettlements(ConsignmentDispatch $dispatch): bool
    {
        return $dispatch->settlements()->where('status', 'posted')->exists();
    }

    /** Capitalised expenses that still count (a reversed one has been undone). */
    public function hasPostedExpenses(ConsignmentDispatch $dispatch): bool
    {
        return $dispatch->expenses()->where('status', 'posted')->exists();
    }

    /**
     * Post a via-transit dispatch: issue stock out of the source into Goods-in-Transit
     * (Dr 1140 / Cr source inventory). Stock is not on consignment yet — receive() lands it.
     */
    private function postToTransit(ConsignmentDispatch $dispatch): ConsignmentDispatch
    {
        $transit = $this->transitAccount();

        return DB::transaction(function () use ($dispatch, $transit) {
            $date = $dispatch->dispatch_date->toDateString();
            $number = $this->allocateNumber();

            $net = []; // transit up, source account down

            foreach ($dispatch->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }

                $out = $this->inventory->issue($item, $dispatch->fromWarehouse, $qty, [
                    'posting_date' => $date, 'entry_type' => 'issue', 'source' => $dispatch,
                    'voucher_no' => $number, 'remarks' => 'Agent ko maal (raaste mein)',
                ]);
                $cost = abs((float) $out->value);
                $line->update(['dispatch_rate' => round($cost / $qty, 4), 'dispatch_value' => round($cost, 4)]);

                $fromAccount = AccountResolver::accountFor($item, $dispatch->fromWarehouse);
                $net[$transit->id] = round(($net[$transit->id] ?? 0) + $cost, 4);
                $net[$fromAccount] = round(($net[$fromAccount] ?? 0) - $cost, 4);
            }

            $journalId = $this->postIfAny($this->netLines($net, 'Maal raaste mein (truck par)', 'Godown se maal raaste mein'), $date,
                'consignment_dispatch', $number, $dispatch->memo ?: "Agent ko maal {$number} (raaste mein)", $dispatch);
            if ($journalId) {
                $this->inventory->stampJournal($dispatch, $journalId);
            }

            $dispatch->update([
                'number' => $number,
                'status' => 'in_transit',
                'journal_id' => $journalId,
                'posted_at' => now(),
            ]);

            return $dispatch;
        });
    }

    /**
     * Receive an in-transit dispatch onto the consignment warehouse: land the stock and
     * post Dr Inventory-on-Consignment (1124) / Cr Goods-in-Transit (1140). After this the
     * dispatch is 'posted' and behaves exactly like a directly-shipped one.
     */
    public function receive(ConsignmentDispatch $dispatch): ConsignmentDispatch
    {
        if ($dispatch->status !== 'in_transit') {
            throw new ConsignmentException('Sirf raaste wala (in-transit) dispatch wasool ho sakta hai.');
        }

        $dispatch->load('lines.item', 'toWarehouse');
        $transit = $this->transitAccount();

        return DB::transaction(function () use ($dispatch, $transit) {
            $locked = ConsignmentDispatch::whereKey($dispatch->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'in_transit') {
                throw new ConsignmentException('Yeh dispatch ab raaste mein nahi — pehle hi wasool ho chuka hai.');
            }

            $date = now()->toDateString();
            $sleIds = [];
            $net = []; // consignment up, transit down

            foreach ($dispatch->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }

                $cost = round((float) $line->dispatch_value, 4);
                $in = $this->inventory->receive($item, $dispatch->toWarehouse, $qty, $cost / $qty, [
                    'posting_date' => $date, 'entry_type' => 'receipt', 'source' => $dispatch,
                    'voucher_no' => $dispatch->number, 'remarks' => 'Agent ke godown mein maal pahuncha',
                ]);
                $sleIds[] = $in->id;

                $toAccount = AccountResolver::accountFor($item, $dispatch->toWarehouse);
                $net[$toAccount] = round(($net[$toAccount] ?? 0) + $cost, 4);
                $net[$transit->id] = round(($net[$transit->id] ?? 0) - $cost, 4);
            }

            $journalId = $this->postIfAny($this->netLines($net, 'Agent ke paas maal pahuncha', 'Raaste wala maal pahuncha'), $date,
                'consignment_receipt', (string) $dispatch->number, "Dispatch {$dispatch->number} agent tak pahuncha", $dispatch);
            if ($journalId) {
                StockLedgerEntry::whereIn('id', $sleIds)->update(['journal_id' => $journalId]);
            }

            $dispatch->update(['status' => 'posted', 'received_at' => now()]);

            return $dispatch->load('journal', 'lines.item');
        });
    }

    /**
     * Reverse an in-transit dispatch: return the goods from transit back to source
     * (Dr source inventory / Cr Goods-in-Transit) and mark it reversed.
     */
    private function reverseInTransit(ConsignmentDispatch $dispatch): ConsignmentDispatch
    {
        $dispatch->load('lines.item', 'fromWarehouse');
        $transit = $this->transitAccount();

        return DB::transaction(function () use ($dispatch, $transit) {
            $locked = ConsignmentDispatch::whereKey($dispatch->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'in_transit') {
                throw new ConsignmentException('Yeh dispatch ab wapas nahi ho sakta.');
            }

            $date = now()->toDateString();
            $sleIds = [];
            $net = []; // source up, transit down

            foreach ($dispatch->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }

                $cost = round((float) $line->dispatch_value, 4);
                $in = $this->inventory->receive($item, $dispatch->fromWarehouse, $qty, $cost / $qty, [
                    'posting_date' => $date, 'entry_type' => 'receipt', 'source' => $dispatch,
                    'voucher_no' => $dispatch->number, 'remarks' => 'Raaste wala maal wapas godown mein',
                ]);
                $sleIds[] = $in->id;

                $fromAccount = AccountResolver::accountFor($item, $dispatch->fromWarehouse);
                $net[$fromAccount] = round(($net[$fromAccount] ?? 0) + $cost, 4);
                $net[$transit->id] = round(($net[$transit->id] ?? 0) - $cost, 4);
            }

            $journalId = $this->postIfAny($this->netLines($net, 'Raaste wala maal wapas godown mein', 'Raaste wala maal wapas'), $date,
                'consignment_dispatch_reversal', (string) $dispatch->number, "Dispatch {$dispatch->number} wapas", $dispatch);
            if ($journalId) {
                StockLedgerEntry::whereIn('id', $sleIds)->update(['journal_id' => $journalId]);
            }

            $dispatch->update([
                'status' => 'reversed',
                'reversal_journal_id' => $journalId,
                'reversed_at' => now(),
            ]);

            return $dispatch->load('journal', 'reversalJournal', 'lines.item');
        });
    }

    /**
     * Ledger lines from per-account nets (debit positive); accounts that net to zero
     * (e.g. both godowns on the same account) drop out.
     *
     * @param  array<int|string, float>  $net
     * @return list<LedgerLine>
     */
    private function netLines(array $net, string $debitText, string $creditText): array
    {
        $lines = [];
        foreach ($net as $accountId => $amount) {
            if ($amount > 0.00005) {
                $lines[] = LedgerLine::debit((int) $accountId, $amount, $debitText);
            } elseif ($amount < -0.00005) {
                $lines[] = LedgerLine::credit((int) $accountId, -$amount, $creditText);
            }
        }

        return $lines;
    }

    /**
     * Post the journal when there is something to book; zero-cost stock moves
     * without one. Returns the journal id or null.
     *
     * @param  list<LedgerLine>  $lines
     */
    private function postIfAny(array $lines, string $date, string $type, string $reference, string $memo, ConsignmentDispatch $source): ?int
    {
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

    private function transitAccount(): Account
    {
        $transit = Account::where('code', '1140')->first();
        if (! $transit || ! $transit->isPostable()) {
            throw new ConsignmentException('"Goods in Transit" (1140) ka khata nahi mila — admin se rabta karein.');
        }

        return $transit;
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'consignment_dispatch'],
            ['prefix' => 'CDO-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('consignment_dispatch');
    }
}
