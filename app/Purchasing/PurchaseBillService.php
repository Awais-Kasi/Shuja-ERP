<?php

namespace App\Purchasing;

use App\Consignment\AccountResolver;
use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\GoodsReceipt;
use App\Models\Item;
use App\Models\NumberSequence;
use App\Models\PurchaseBill;
use App\Models\StockBalance;
use App\Models\StockLedgerEntry;
use App\Models\Warehouse;
use App\Payments\AdvanceApplier;
use App\Payments\BillPayments;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a supplier bill. Item lines clear the GRNI accrual, charge lines hit
 * their expense account, input tax is recognised, and Accounts Payable is
 * credited against the supplier's subledger.
 *
 *   Dr Goods Received Not Invoiced (exactly what the maal-aamad accrued)
 *   Dr/Cr Inventory or 5500        (bill price − maal-aamad price, if any)
 *   Dr <charge accounts>            (freight, etc.)
 *   Dr Input Tax Receivable         (tax)
 *       Cr Accounts Payable         (total, party = supplier)
 *
 * A bill made from a maal-aamad must be for that maal-aamad's supplier and for
 * exactly the quantities that came in; the rate may differ (the supplier's real
 * price). The difference reaches the stock value while the goods are still in
 * the godown, otherwise Inventory Variance (5500) — GRNI always nets to zero.
 */
class PurchaseBillService
{
    private const EPSILON = 0.00005;

    public function __construct(
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
        private readonly AdvanceApplier $advances,
        private readonly BillPayments $billPayments,
        private readonly GoodsReceiptService $receipts,
        private readonly InventoryService $inventory,
    ) {}

    public function post(PurchaseBill $bill): PurchaseBill
    {
        if ($bill->isPosted()) {
            throw new PurchasingException('Yeh bill pehle hi pakka ho chuka hai.');
        }

        $bill->load('lines.item', 'supplier');
        if ($bill->lines->isEmpty()) {
            throw new PurchasingException('Kam az kam ek cheez daalein.');
        }
        if (! $bill->supplier) {
            throw new PurchasingException('Supplier nahi mila — supplier dobara chunein.');
        }

        $payable = $bill->supplier->payable_account_id
            ? Account::find($bill->supplier->payable_account_id)
            : Account::where('control_type', 'ap')->first();
        if (! $payable) {
            throw new PurchasingException('Supplier ke udhaar ka khata (Accounts Payable) nahi mila — admin se rabta karein.');
        }

        return DB::transaction(function () use ($bill, $payable) {
            // Foreign-currency bills carry AP, input tax and expense charges at the bill's
            // fx_rate (base per unit). The GRNI accrual was booked in base at receipt time
            // and is cleared at exactly that amount; the rest is a price difference.
            $baseCurrency = $this->tenant->get()->base_currency;
            $currency = $bill->currency ?: $baseCurrency;
            $rate = $currency === $baseCurrency ? 1.0 : ((float) $bill->fx_rate ?: 1.0);

            $grn = $bill->goods_receipt_id ? $this->lockBillableReceipt($bill) : null;

            $grniAmount = 0.0;
            $goods = []; // item_id => ['qty' => float, 'amount' => float, 'name' => string]
            $charges = [];

            foreach ($bill->lines as $line) {
                $amount = round((float) $line->amount, 4);
                if ($line->item_id) {
                    $grniAmount = round($grniAmount + $amount, 4);
                    $g = $goods[$line->item_id] ?? ['qty' => 0.0, 'amount' => 0.0, 'name' => $line->item?->name ?? 'Maal'];
                    $g['qty'] = round($g['qty'] + (float) $line->quantity, 4);
                    $g['amount'] = round($g['amount'] + $amount, 4);
                    $goods[$line->item_id] = $g;
                } elseif ($line->account_id) {
                    $charges[$line->account_id] = round(($charges[$line->account_id] ?? 0) + $amount, 4);
                } else {
                    throw new PurchasingException('Har line mein maal ya khata chunein.');
                }
            }

            $subtotal = round($grniAmount + array_sum($charges), 4);
            $tax = round((float) $bill->tax_amount, 4);
            $total = round($subtotal + $tax, 4);
            if ($total <= 0.005) {
                throw new PurchasingException('Bill ki kul raqam zero hai — muft aaye maal ka bill banane ki zaroorat nahi.');
            }

            $number = $this->allocateNumber();
            $lines = [];
            $grni = null;
            if ($grn || $grniAmount > 0.005) {
                $grni = Account::where('control_type', 'grni')->first();
                if (! $grni) {
                    throw new PurchasingException('Maal-aamad ka khata (GRNI) nahi mila — admin se rabta karein.');
                }
            }

            if ($grn) {
                $accrued = $this->accrualsByItem($grn);
                $this->assertSameQuantities($goods, $accrued, $grn);

                $accrualTotal = round(array_sum(array_column($accrued, 'value')), 4);
                if ($accrualTotal > self::EPSILON) {
                    $lines[] = LedgerLine::debit($grni->id, $accrualTotal, 'Clear goods received');
                }

                // Bill price vs maal-aamad price, item by item (in base). The last item
                // takes the rounding so the voucher always balances.
                $goodsBase = round($grniAmount * $rate, 4);
                $left = round($goodsBase - $accrualTotal, 4);
                $itemIds = array_keys($goods);
                $lastId = end($itemIds);
                foreach ($goods as $itemId => $g) {
                    $gap = $itemId === $lastId
                        ? $left
                        : round(round($g['amount'] * $rate, 4) - $accrued[$itemId]['value'], 4);
                    $left = round($left - $gap, 4);
                    if (abs($gap) > self::EPSILON) {
                        array_push($lines, ...$this->priceDifference($bill, $grn, (int) $itemId, (float) $accrued[$itemId]['qty'], $gap, $number));
                    }
                }
            } elseif ($grniAmount > 0.005) {
                $lines[] = LedgerLine::debit($grni->id, round($grniAmount * $rate, 4), 'Clear goods received');
            }

            foreach ($charges as $accountId => $amount) {
                if ($amount > 0.005) {
                    $lines[] = new LedgerLine((int) $accountId, debit: $amount, description: 'Purchase charge', currency: $currency, fxRate: $rate);
                }
            }
            if ($tax > 0.005) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'asset')->first();
                if (! $taxAccount) {
                    throw new PurchasingException('Input tax ka khata nahi mila — admin se rabta karein.');
                }
                $lines[] = new LedgerLine($taxAccount->id, debit: $tax, description: 'Input tax', currency: $currency, fxRate: $rate);
            }

            // Shown as the "Tafseel" on the supplier's Khata, so name our bill and their parchi.
            $lines[] = new LedgerLine(
                accountId: $payable->id,
                credit: $total,
                description: $bill->supplier_invoice_no
                    ? "Khareed bill {$number} (parchi {$bill->supplier_invoice_no})"
                    : "Khareed bill {$number}",
                currency: $currency,
                fxRate: $rate,
                partyType: $bill->supplier->getMorphClass(),
                partyId: $bill->supplier->id,
            );

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $bill->bill_date->toDateString(),
                lines: $lines,
                type: 'purchase_bill',
                reference: $number,
                memo: $bill->memo ?: "Khareed bill {$number}",
                source: $bill,
            ));
            // The stock value corrections (if any) point at this voucher.
            $this->inventory->stampJournal($bill, $journal->id);

            // "Udhaar ke din" of the supplier set the pay-by date when none was given.
            $dueDate = $bill->due_date;
            $terms = (int) $bill->supplier->payment_terms_days;
            if (! $dueDate && $terms > 0) {
                $dueDate = $bill->bill_date->copy()->addDays($terms);
            }

            $bill->update([
                'number' => $number,
                'status' => 'posted',
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'total' => $total,
                'due_date' => $dueDate,
                'journal_id' => $journal->id,
                'posted_at' => now(),
            ]);

            $grn?->update(['billed' => true]);

            // Money already paid to this supplier in advance pays this bill.
            $this->advances->settleSupplier($bill->supplier);

            return $bill->refresh();
        });
    }

    /**
     * The maal-aamad a bill is made from, locked: it must be this company's,
     * pakki, not cancelled, of the same supplier and not billed already (a second
     * tab, the back button or an old link must never bill it twice).
     */
    private function lockBillableReceipt(PurchaseBill $bill): GoodsReceipt
    {
        $grn = GoodsReceipt::whereKey($bill->goods_receipt_id)->lockForUpdate()->first();
        if (! $grn) {
            throw new PurchasingException('Yeh maal-aamad nahi mili — screen dobara khol kar bill banayein.');
        }
        if ($grn->isCancelled()) {
            throw new PurchasingException("Maal-aamad {$grn->number} cancel ho chuki hai — is ka bill nahi ban sakta.");
        }
        if (! $grn->isPosted()) {
            throw new PurchasingException('Sirf pakki maal-aamad ka bill banta hai.');
        }
        if ((int) $grn->supplier_id !== (int) $bill->supplier_id) {
            $name = $grn->supplier()->value('name');
            throw new PurchasingException("Maal-aamad {$grn->number} supplier {$name} ki hai — bill bhi usi supplier ke naam banayein.");
        }
        $other = PurchaseBill::where('goods_receipt_id', $grn->id)->where('status', 'posted')
            ->whereKeyNot($bill->id)->value('number');
        if ($other || $grn->billed) {
            throw new PurchasingException($other
                ? "Maal-aamad {$grn->number} ka bill {$other} pehle hi ban chuka hai — dobara nahi ban sakta."
                : "Maal-aamad {$grn->number} ka bill pehle hi ban chuka hai — dobara nahi ban sakta.");
        }

        return $grn;
    }

    /** @return array<int, array{qty: float, value: float, name: string}> item_id => what the maal-aamad accrued */
    private function accrualsByItem(GoodsReceipt $grn): array
    {
        $out = [];
        foreach ($grn->lines()->with('item:id,name')->get() as $l) {
            $a = $out[$l->item_id] ?? ['qty' => 0.0, 'value' => 0.0, 'name' => $l->item?->name ?? 'Maal'];
            $a['qty'] = round($a['qty'] + (float) $l->quantity, 4);
            // The same rounding GoodsReceiptService::post used for the accrual.
            $a['value'] = round($a['value'] + round((float) $l->quantity * (float) $l->rate, 4), 4);
            $out[$l->item_id] = $a;
        }

        return $out;
    }

    /**
     * @param  array<int, array{qty: float, amount: float, name: string}>  $goods
     * @param  array<int, array{qty: float, value: float, name: string}>  $accrued
     */
    private function assertSameQuantities(array $goods, array $accrued, GoodsReceipt $grn): void
    {
        foreach ($goods as $itemId => $g) {
            if (! isset($accrued[$itemId])) {
                throw new PurchasingException("{$g['name']} maal-aamad {$grn->number} mein nahi aaya — bill mein sirf aaya hua maal likhein.");
            }
        }
        foreach ($accrued as $itemId => $a) {
            $billed = $goods[$itemId]['qty'] ?? 0.0;
            if (abs($billed - $a['qty']) > 0.0001) {
                throw new PurchasingException(sprintf(
                    '%s: maal-aamad mein %s aaya, bill mein %s likha hai. Bill mein wohi tadaad rakhein jo aayi thi — kam maal ka hisaab "Supplier ko Wapsi" se karein.',
                    $a['name'], self::plainQty($a['qty']), self::plainQty($billed),
                ));
            }
        }
    }

    /**
     * The bill priced an item differently from its maal-aamad: the share still in
     * the godown changes the stock value (and Inventory); the share already used
     * or sold goes to Inventory Variance (5500).
     *
     * @return list<LedgerLine>
     */
    private function priceDifference(PurchaseBill $bill, GoodsReceipt $grn, int $itemId, float $receivedQty, float $gap, string $number): array
    {
        $item = Item::findOrFail($itemId);
        $warehouse = Warehouse::findOrFail($grn->warehouse_id);
        $invAccount = AccountResolver::find($item, $warehouse);
        if (! $invAccount) {
            throw new PurchasingException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
        }

        $balance = StockBalance::where('item_id', $item->id)->where('warehouse_id', $warehouse->id)->first();
        $onHand = max(0.0, (float) ($balance->quantity ?? 0));
        $share = $receivedQty > 0 ? min(1.0, $onHand / $receivedQty) : 0.0;
        $toStock = round($gap * $share, 4);
        // Stock value can't go below zero.
        if ($toStock < 0 && -$toStock > (float) ($balance->value ?? 0)) {
            $toStock = 0.0;
        }
        $toVariance = round($gap - $toStock, 4);

        $meta = [
            'posting_date' => $bill->bill_date->toDateString(),
            'source' => $bill,
            'voucher_no' => $number,
            'remarks' => "Bill {$number} ka rate maal-aamad {$grn->number} se mukhtalif",
        ];
        $lines = [];
        if (abs($toStock) > self::EPSILON) {
            $toStock > 0
                ? $this->inventory->addLandedCost($item, $warehouse, $toStock, $meta)
                : $this->inventory->removeLandedCost($item, $warehouse, -$toStock, $meta);
            $lines[] = $toStock > 0
                ? LedgerLine::debit($invAccount, $toStock, 'Bill aur maal-aamad ke rate ka farq')
                : LedgerLine::credit($invAccount, -$toStock, 'Bill aur maal-aamad ke rate ka farq');
        }
        if (abs($toVariance) > self::EPSILON) {
            $variance = $this->varianceAccount();
            $lines[] = $toVariance > 0
                ? LedgerLine::debit($variance->id, $toVariance, 'Bill aur maal-aamad ke rate ka farq (maal istemal ho chuka)')
                : LedgerLine::credit($variance->id, -$toVariance, 'Bill aur maal-aamad ke rate ka farq (maal istemal ho chuka)');
        }

        return $lines;
    }

    /**
     * "Galti? Bill cancel karein" — the opposite (ulta) voucher undoes the bill:
     * the supplier's udhaar, the input tax and the charges. The goods stay in the
     * godown (their maal-aamad can be billed again) unless $cancelReceipt is set,
     * which cancels that maal-aamad too and takes the goods back out — together
     * that undoes a whole mistaken Nai Khareed.
     *
     * Money already paid against the bill stays with the supplier as an advance,
     * or — with $undoOwnPayments — a Paisa Diya made only for this bill is undone.
     *
     * @return array{freed: float, reversed: list<string>, receipt: ?string, applied: float}
     */
    public function cancel(PurchaseBill $bill, bool $undoOwnPayments = false, bool $cancelReceipt = false): array
    {
        return DB::transaction(function () use ($bill, $undoOwnPayments, $cancelReceipt) {
            $locked = PurchaseBill::whereKey($bill->id)->lockForUpdate()->first();
            if (! $locked || $locked->isCancelled()) {
                throw new PurchasingException('Yeh bill pehle hi cancel ho chuka hai.');
            }
            if (! $locked->isPosted() || ! $locked->journal_id) {
                throw new PurchasingException('Sirf pakka bill cancel ho sakta hai.');
            }
            $returnNo = $locked->returns()->where('status', 'posted')->value('number');
            if ($returnNo) {
                throw new PurchasingException("Is bill ki wapsi {$returnNo} pehle cancel karein, phir bill cancel hoga.");
            }

            $money = $this->billPayments->release($locked, $undoOwnPayments);

            $today = now()->toDateString();
            $reversal = $this->posting->reverse($locked->journal()->firstOrFail(), $today);
            // Take back any change the bill's rate made to the stock value, so the
            // maal-aamad (if cancelled next) leaves at exactly its own price.
            $this->undoPriceDifferences($locked, $reversal->id, $today);
            $locked->update(['status' => 'cancelled', 'cancel_journal_id' => $reversal->id, 'cancelled_at' => now()]);

            $receiptNo = null;
            if ($locked->goods_receipt_id) {
                $grn = $locked->goodsReceipt()->first();
                if ($grn) {
                    $grn->update(['billed' => false]);
                    if ($cancelReceipt && $grn->isPosted()) {
                        $this->receipts->cancel($grn);
                        $receiptNo = $grn->number;
                    }
                }
            }

            // Money freed from this bill pays the supplier's other open bills.
            $applied = $this->advances->settleSupplier($locked->supplier()->firstOrFail());

            $bill->refresh();

            return $money + ['receipt' => $receiptNo, 'applied' => (float) $applied];
        });
    }

    /**
     * Undo the stock-value corrections a bill's rate made. The reversal voucher
     * already mirrored their Inventory lines; when the stock to take it back from is
     * gone (sold / used), the stock stays and Inventory is squared with 5500.
     */
    private function undoPriceDifferences(PurchaseBill $bill, int $reversalId, string $date): void
    {
        $entries = StockLedgerEntry::query()
            ->where('source_type', $bill->getMorphClass())
            ->where('source_id', $bill->id)
            ->whereIn('entry_type', ['landed_cost', 'landed_cost_reversal'])
            ->get();
        if ($entries->isEmpty()) {
            return;
        }

        $newIds = [];
        $stuck = []; // inventory account id => signed amount the stock could not take back
        $meta = ['posting_date' => $date, 'source' => $bill, 'voucher_no' => $bill->number, 'remarks' => "Bill {$bill->number} cancel — rate ka farq wapas"];
        foreach ($entries as $e) {
            $value = round((float) $e->value, 4);
            if (abs($value) <= self::EPSILON) {
                continue;
            }
            $item = Item::findOrFail($e->item_id);
            $warehouse = Warehouse::findOrFail($e->warehouse_id);
            $balance = StockBalance::where('item_id', $item->id)->where('warehouse_id', $warehouse->id)->first();
            $qty = (float) ($balance->quantity ?? 0);
            $stockValue = (float) ($balance->value ?? 0);

            if ($value > 0 && $qty > 1e-9 && $value <= $stockValue + 1e-9) {
                $newIds[] = $this->inventory->removeLandedCost($item, $warehouse, $value, $meta)->id;
            } elseif ($value < 0 && $qty > 1e-9) {
                $newIds[] = $this->inventory->addLandedCost($item, $warehouse, -$value, $meta)->id;
            } else {
                $stuckAccount = AccountResolver::find($item, $warehouse) ?? $item->inventory_account_id;
                $stuck[$stuckAccount] = round(($stuck[$stuckAccount] ?? 0) + $value, 4);
            }
        }
        if ($newIds !== []) {
            StockLedgerEntry::whereIn('id', $newIds)->update(['journal_id' => $reversalId]);
        }

        $lines = [];
        $net = 0.0;
        foreach ($stuck as $accountId => $value) {
            if (abs($value) <= self::EPSILON) {
                continue;
            }
            // The reversal took $value out of Inventory; the stock still carries it.
            $lines[] = $value > 0
                ? LedgerLine::debit((int) $accountId, $value, 'Rate ka farq — maal istemal ho chuka')
                : LedgerLine::credit((int) $accountId, -$value, 'Rate ka farq — maal istemal ho chuka');
            $net = round($net + $value, 4);
        }
        if ($lines === []) {
            return;
        }
        $variance = $this->varianceAccount();
        $lines[] = $net > 0
            ? LedgerLine::credit($variance->id, $net, 'Rate ka farq — maal istemal ho chuka')
            : LedgerLine::debit($variance->id, -$net, 'Rate ka farq — maal istemal ho chuka');
        if (abs($net) <= self::EPSILON) {
            array_pop($lines);
        }
        if (count($lines) >= 2) {
            $this->posting->post(new LedgerEntry(
                entryDate: $date,
                lines: $lines,
                type: 'purchase_bill_cancel',
                reference: $bill->number,
                memo: "Bill {$bill->number} cancel — rate ka farq",
                source: $bill,
            ));
        }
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

    /** 2.0000 → "2", 2.5 → "2.5". */
    private static function plainQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 4), '0'), '.');
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'purchase_bill'],
            ['prefix' => 'BILL-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('purchase_bill');
    }
}
