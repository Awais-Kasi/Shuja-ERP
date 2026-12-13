<?php

namespace App\Purchasing;

use App\Consignment\AccountResolver;
use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\NumberSequence;
use App\Models\PurchaseBillLine;
use App\Models\PurchaseReturn;
use App\Models\StockLedgerEntry;
use App\Payments\AdvanceApplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a purchase return (debit note): goods are shipped back to the supplier and
 * Accounts Payable is reduced.
 *
 * A line returned against a bill line (base-currency bill) comes off the supplier's
 * Khata at the price THAT BILL charged — what the supplier's own statement will
 * show. The goods leave stock at that price too where the stock left can carry the
 * difference (as a maal-aamad cancel does); any remaining gap goes to Inventory
 * Variance (5500). A line without a bill leaves at its carried stock cost.
 *
 *   Dr Accounts Payable  (bill price + tax, party = supplier)
 *       Cr Inventory      (stock value taken out, per item inventory account)
 *       Cr/Dr 5500        (bill price − stock value, if any)
 *       Cr Input Tax      (tax)
 */
class PurchaseReturnService
{
    private const EPSILON = 1e-4;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(PurchaseReturn $return): PurchaseReturn
    {
        if ($return->status !== 'draft') {
            throw new PurchasingException('Yeh wapsi pehle hi darj ho chuki hai.');
        }

        $return->load('lines.item', 'lines.billLine', 'supplier', 'warehouse', 'bill');
        if ($return->lines->isEmpty()) {
            throw new PurchasingException('Kam az kam ek cheez daalein.');
        }

        $payable = $return->supplier->payable_account_id
            ? Account::find($return->supplier->payable_account_id)
            : Account::where('control_type', 'ap')->first();
        if (! $payable) {
            throw new PurchasingException('Supplier ke udhaar ka khata (Accounts Payable) nahi mila — admin se rabta karein.');
        }

        $base = $this->tenant->get()?->base_currency;
        // Bill prices are used only when the bill is in rupees (the return is booked in base).
        $billInBase = $return->bill && (! $return->bill->currency || $return->bill->currency === $base);

        $posted = DB::transaction(function () use ($return, $payable, $billInBase) {
            $date = $return->return_date->toDateString();
            $number = $this->allocateNumber();

            $inventoryByAccount = [];
            $subtotal = 0.0;
            $variance = 0.0;

            foreach ($return->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    throw new PurchasingException('Wapsi ki tadaad zero se zyada honi chahiye.');
                }
                $invAccount = AccountResolver::find($item, $return->warehouse);
                if (! $invAccount) {
                    throw new PurchasingException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                }

                $billPrice = null;
                if ($line->purchase_bill_line_id) {
                    $bl = PurchaseBillLine::whereKey($line->purchase_bill_line_id)->lockForUpdate()->first();
                    if (! $bl || ($return->purchase_bill_id && (int) $bl->purchase_bill_id !== (int) $return->purchase_bill_id)) {
                        throw new PurchasingException('Wapsi ki koi cheez is bill ki nahi — screen dobara khol kar bharein.');
                    }
                    if ((int) $bl->item_id !== (int) $line->item_id) {
                        throw new PurchasingException("{$item->name} is bill ki us line ka maal nahi — screen dobara khol kar bharein.");
                    }
                    $remaining = round((float) $bl->quantity - (float) $bl->returned_qty, 4);
                    if ($qty - $remaining > self::EPSILON) {
                        throw new PurchasingException("{$item->name}: is bill se sirf {$remaining} wapas ho sakte hain, aap {$qty} wapas kar rahe hain.");
                    }
                    $bl->update(['returned_qty' => round((float) $bl->returned_qty + $qty, 4)]);
                    if ($billInBase && (float) $bl->quantity > 0) {
                        $billPrice = (float) $bl->amount / (float) $bl->quantity;
                    }
                }

                $meta = [
                    'posting_date' => $date, 'entry_type' => 'issue', 'source' => $return,
                    'voucher_no' => $number, 'remarks' => 'Supplier ko wapsi',
                ];
                if ($billPrice !== null) {
                    // Off the Khata at the bill's price; out of stock at that price where possible.
                    $amount = round($qty * $billPrice, 4);
                    $cost = round((float) $this->inventory->issueAtCost($item, $return->warehouse, $qty, $amount, $meta)['value'], 4);
                } else {
                    $sle = $this->inventory->issue($item, $return->warehouse, $qty, $meta);
                    $cost = round(abs((float) $sle->value), 4);
                    $amount = $cost;
                }

                $line->update(['rate' => round($amount / $qty, 4), 'amount' => $amount, 'cost' => $cost]);
                $subtotal = round($subtotal + $amount, 4);
                $variance = round($variance + $amount - $cost, 4);
                $inventoryByAccount[$invAccount] = round(($inventoryByAccount[$invAccount] ?? 0) + $cost, 4);
            }

            $tax = round((float) $return->tax_amount, 4);
            $total = round($subtotal + $tax, 4);

            $lines = [];
            $lines[] = new LedgerLine(accountId: $payable->id, debit: $total, description: "Supplier ko wapsi {$number}", partyType: $return->supplier->getMorphClass(), partyId: $return->supplier->id);
            foreach ($inventoryByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = LedgerLine::credit((int) $accountId, $amount, 'Goods returned to supplier');
                }
            }
            if (abs($variance) > self::EPSILON) {
                $varianceAccount = $this->varianceAccount();
                $lines[] = $variance > 0
                    ? LedgerLine::credit($varianceAccount->id, $variance, 'Wapsi: bill ki keemat aur stock ki keemat ka farq')
                    : LedgerLine::debit($varianceAccount->id, -$variance, 'Wapsi: bill ki keemat aur stock ki keemat ka farq');
            }
            if ($tax > self::EPSILON) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'asset')->first();
                if (! $taxAccount) {
                    throw new PurchasingException('Input tax ka khata nahi mila — admin se rabta karein.');
                }
                $lines[] = LedgerLine::credit($taxAccount->id, $tax, 'Input tax reversed');
            }

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $date, lines: $lines, type: 'purchase_return', reference: $number,
                memo: $return->memo ?: "Supplier ko wapsi {$number}", source: $return,
            ));
            $this->inventory->stampJournal($return, $journal->id);

            $return->update([
                'number' => $number, 'status' => 'posted', 'subtotal' => $subtotal,
                'tax_amount' => $tax, 'total' => $total, 'journal_id' => $journal->id, 'posted_at' => now(),
            ]);

            return $return;
        });

        // The credit this return gave (or the money it freed on a paid bill) pays
        // the supplier's other open bills.
        app(AdvanceApplier::class)->settleSupplier($return->supplier);

        return $posted;
    }

    public function reverse(PurchaseReturn $return): PurchaseReturn
    {
        if ($return->isReversed()) {
            throw new PurchasingException('Yeh wapsi pehle hi cancel ho chuki hai.');
        }
        if (! $return->isPosted()) {
            throw new PurchasingException('Sirf pakki wapsi hi cancel ho sakti hai.');
        }

        $return->load('lines.item', 'lines.billLine', 'supplier', 'warehouse');

        $reversed = DB::transaction(function () use ($return) {
            $locked = PurchaseReturn::whereKey($return->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'posted') {
                throw new PurchasingException('Yeh wapsi ab cancel nahi ho sakti.');
            }

            $payable = $return->supplier->payable_account_id
                ? Account::find($return->supplier->payable_account_id)
                : Account::where('control_type', 'ap')->first();

            $date = now()->toDateString();
            $sleIds = [];
            $inventoryByAccount = [];
            $subtotal = 0.0;
            $variance = 0.0;

            foreach ($return->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                $cost = round((float) $line->cost, 4);
                // What came off the Khata (older returns: the same as the cost).
                $amount = $line->amount !== null ? round((float) $line->amount, 4) : $cost;
                $unitCost = $qty > 0 ? round($cost / $qty, 6) : 0.0;
                $invAccount = AccountResolver::find($item, $return->warehouse) ?? $item->inventory_account_id;

                $in = $this->inventory->receive($item, $return->warehouse, $qty, $unitCost, [
                    'posting_date' => $date, 'entry_type' => 'receipt', 'source' => $return,
                    'voucher_no' => $return->number, 'remarks' => 'Supplier ko wapsi cancel',
                ]);
                $sleIds[] = $in->id;
                $subtotal = round($subtotal + $amount, 4);
                $variance = round($variance + $amount - $cost, 4);
                $inventoryByAccount[$invAccount] = round(($inventoryByAccount[$invAccount] ?? 0) + $cost, 4);

                if ($line->purchase_bill_line_id && $line->billLine) {
                    $bl = PurchaseBillLine::whereKey($line->purchase_bill_line_id)->lockForUpdate()->first();
                    if ($bl) {
                        $bl->update(['returned_qty' => round(max(0, (float) $bl->returned_qty - $qty), 4)]);
                    }
                }
            }

            $tax = round((float) $return->tax_amount, 4);
            $total = round($subtotal + $tax, 4);

            $lines = [];
            $lines[] = new LedgerLine(accountId: $payable->id, credit: $total, description: "Supplier ko wapsi {$return->number} cancel", partyType: $return->supplier->getMorphClass(), partyId: $return->supplier->id);
            foreach ($inventoryByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = LedgerLine::debit((int) $accountId, $amount, 'Goods restored');
                }
            }
            if (abs($variance) > self::EPSILON) {
                $varianceAccount = $this->varianceAccount();
                $lines[] = $variance > 0
                    ? LedgerLine::debit($varianceAccount->id, $variance, 'Wapsi cancel: keemat ka farq wapas')
                    : LedgerLine::credit($varianceAccount->id, -$variance, 'Wapsi cancel: keemat ka farq wapas');
            }
            if ($tax > self::EPSILON) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'asset')->first();
                $lines[] = LedgerLine::debit($taxAccount->id, $tax, 'Input tax restored');
            }

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $date, lines: $lines, type: 'purchase_return_reversal', reference: $return->number,
                memo: "Supplier ko wapsi {$return->number} cancel", source: $return,
            ));
            StockLedgerEntry::whereIn('id', $sleIds)->update(['journal_id' => $journal->id]);

            $return->update(['status' => 'reversed', 'reversal_journal_id' => $journal->id, 'reversed_at' => now()]);

            return $return;
        });

        // Bills the return's credit had paid are owed again — re-spread what is left.
        app(AdvanceApplier::class)->settleSupplier($return->supplier);

        return $reversed;
    }

    private function varianceAccount(): Account
    {
        $account = Account::where('code', '5500')->where('is_group', false)->first()
            ?? Account::where('code', '5100')->where('is_group', false)->first();
        if (! $account) {
            throw new PurchasingException('Stock ke farq ka khata (5500) nahi mila — admin se rabta karein.');
        }

        return $account;
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'purchase_return'],
            ['prefix' => 'DRN-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('purchase_return');
    }
}
