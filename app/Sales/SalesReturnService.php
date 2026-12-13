<?php

namespace App\Sales;

use App\Consignment\AccountResolver;
use App\Inventory\InventoryService;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Models\Account;
use App\Models\NumberSequence;
use App\Models\SalesInvoiceLine;
use App\Models\SalesReturn;
use App\Models\StockBalance;
use App\Models\StockLedgerEntry;
use App\Payments\AdvanceApplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Posts a sales return (credit note) — the mirror of a sales invoice: goods come back
 * into stock at their original cost, revenue/output-tax/COGS are reversed, and the
 * customer's receivable is reduced.
 *
 *   Dr Sales Revenue     (subtotal)      Dr Cost of Goods Sold reversal → Cr COGS (cost)
 *   Dr Output Tax        (tax)           Dr Inventory (cost)
 *       Cr Accounts Receivable (total, party = customer)
 *
 * A return against a foreign-currency bill carries revenue, tax and the
 * receivable in THAT currency at the bill's own rate (the rates typed on the
 * return are the bill's rates), so the customer's foreign balance drops by the
 * right amount; stock and COGS always stay in the base currency.
 */
class SalesReturnService
{
    private const EPSILON = 1e-4;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PostingEngine $posting,
        private readonly TenantManager $tenant,
    ) {}

    public function post(SalesReturn $return): SalesReturn
    {
        if ($return->status !== 'draft') {
            throw new SalesException('Yeh wapsi pehle hi darj ho chuki hai.');
        }

        $return->load('lines.item', 'lines.invoiceLine', 'customer', 'warehouse', 'invoice');
        if ($return->lines->isEmpty()) {
            throw new SalesException('Kam az kam ek cheez daalein.');
        }

        $receivable = $return->customer->receivable_account_id
            ? Account::find($return->customer->receivable_account_id)
            : Account::where('control_type', 'ar')->first();
        if (! $receivable) {
            throw new SalesException('Gahak ke udhaar ka khata (Accounts Receivable) nahi mila — admin se rabta karein.');
        }

        $posted = DB::transaction(function () use ($return, $receivable) {
            $date = $return->return_date->toDateString();
            $number = $this->allocateNumber();

            $revenueByAccount = [];
            $cogsByAccount = [];
            $inventoryByAccount = [];
            $subtotal = 0.0;
            $cogsTotal = 0.0;

            foreach ($return->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    throw new SalesException('Wapsi ki tadaad zero se zyada honi chahiye.');
                }
                $stocked = (bool) $item->tracks_inventory;
                $invAccount = $stocked ? AccountResolver::find($item, $return->warehouse) : null;
                if ($stocked && ! $invAccount) {
                    throw new SalesException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
                }

                // Cap against the invoice line and record the return: the same maal,
                // no more than is left, and never back at more than the bill charged.
                if ($line->sales_invoice_line_id) {
                    $il = SalesInvoiceLine::whereKey($line->sales_invoice_line_id)->lockForUpdate()->first();
                    if ($il) {
                        if ((int) $il->item_id !== (int) $item->id) {
                            throw new SalesException("{$item->name} is bill ki us line ka maal nahi — bill wali line ka maal na badlein.");
                        }
                        if ((float) $line->rate - (float) $il->rate > self::EPSILON) {
                            throw new SalesException("{$item->name}: bill mein rate ".self::plain((float) $il->rate).' tha — wapsi us se zyada rate par nahi ho sakti.');
                        }
                        $remaining = round((float) $il->quantity - (float) $il->returned_qty, 4);
                        if ($qty - $remaining > self::EPSILON) {
                            throw new SalesException("{$item->name}: is bill se sirf {$remaining} wapas ho sakte hain, aap {$qty} wapas kar rahe hain.");
                        }
                        $il->update(['returned_qty' => round((float) $il->returned_qty + $qty, 4)]);
                    }
                }

                $revenueAccount = $item->income_account_id ?: optional(Account::where('code', '4100')->first())->id;
                if (! $revenueAccount) {
                    throw new SalesException("{$item->name} ka bikri khata set nahi — admin se rabta karein.");
                }
                $amount = round($qty * (float) $line->rate, 4);
                $subtotal = round($subtotal + $amount, 4);
                $revenueByAccount[$revenueAccount] = round(($revenueByAccount[$revenueAccount] ?? 0) + $amount, 4);

                // A service (kiraya, mazdoori…) has no stock to take back: revenue only.
                if (! $stocked) {
                    $line->update(['amount' => $amount, 'cost' => 0]);

                    continue;
                }

                $cogsAccount = $item->cogs_account_id ?: optional(Account::where('code', '5100')->first())->id;
                if (! $cogsAccount) {
                    throw new SalesException("{$item->name} ka laagat khata set nahi — admin se rabta karein.");
                }
                $unitCost = $this->unitCost($line, $item, $return->warehouse_id);
                $cost = round($qty * $unitCost, 4);
                $this->inventory->receive($item, $return->warehouse, $qty, $unitCost, [
                    'posting_date' => $date, 'entry_type' => 'receipt', 'source' => $return,
                    'voucher_no' => $number, 'remarks' => 'Gahak se wapsi',
                ]);

                $line->update(['amount' => $amount, 'cost' => $cost]);
                $cogsTotal = round($cogsTotal + $cost, 4);
                $cogsByAccount[$cogsAccount] = round(($cogsByAccount[$cogsAccount] ?? 0) + $cost, 4);
                $inventoryByAccount[$invAccount] = round(($inventoryByAccount[$invAccount] ?? 0) + $cost, 4);
            }

            $this->checkTax($return);
            $tax = round((float) $return->tax_amount, 4);
            $total = round($subtotal + $tax, 4);

            [$currency, $rate] = $this->documentCurrency($return);

            $lines = [];
            foreach ($revenueByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = new LedgerLine((int) $accountId, debit: $amount, description: 'Sales return', currency: $currency, fxRate: $rate);
                }
            }
            if ($tax > self::EPSILON) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'liability')->first();
                if (! $taxAccount) {
                    throw new SalesException('Sales tax ka khata nahi mila — admin se rabta karein.');
                }
                $lines[] = new LedgerLine($taxAccount->id, debit: $tax, description: 'Output tax reversed', currency: $currency, fxRate: $rate);
            }
            $lines[] = new LedgerLine(accountId: $receivable->id, credit: $total, description: "Gahak se wapsi {$number}", currency: $currency, fxRate: $rate, partyType: $return->customer->getMorphClass(), partyId: $return->customer->id);
            foreach ($inventoryByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = LedgerLine::debit((int) $accountId, $amount, 'Inventory returned');
                }
            }
            foreach ($cogsByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = LedgerLine::credit((int) $accountId, $amount, 'COGS reversed');
                }
            }

            $lines = $this->squareInBase($lines);

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $date, lines: $lines, type: 'sales_return', reference: $number,
                memo: $return->memo ?: "Gahak se wapsi {$number}", source: $return,
            ));
            $this->inventory->stampJournal($return, $journal->id);

            $return->update([
                'number' => $number, 'status' => 'posted', 'subtotal' => $subtotal,
                'tax_amount' => $tax, 'total' => $total, 'cogs_total' => $cogsTotal,
                'journal_id' => $journal->id, 'posted_at' => now(),
            ]);

            return $return;
        });

        // The credit lowers the Khata: let the bills' "Baqi" follow it.
        app(AdvanceApplier::class)->settleCustomer($posted->customer);

        return $posted;
    }

    public function reverse(SalesReturn $return): SalesReturn
    {
        if ($return->isReversed()) {
            throw new SalesException('Yeh wapsi pehle hi cancel ho chuki hai.');
        }
        if (! $return->isPosted()) {
            throw new SalesException('Sirf pakki wapsi hi cancel ho sakti hai.');
        }

        $return->load('lines.item', 'lines.invoiceLine', 'customer', 'warehouse', 'invoice');

        $reversed = DB::transaction(function () use ($return) {
            $locked = SalesReturn::whereKey($return->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'posted') {
                throw new SalesException('Yeh wapsi ab cancel nahi ho sakti.');
            }

            $receivable = $return->customer->receivable_account_id
                ? Account::find($return->customer->receivable_account_id)
                : Account::where('control_type', 'ar')->first();

            $date = now()->toDateString();
            $sleIds = [];
            $revenueByAccount = [];
            $cogsByAccount = [];
            $inventoryByAccount = [];
            $subtotal = 0.0;

            foreach ($return->lines as $line) {
                $item = $line->item;
                $qty = (float) $line->quantity;
                $amount = round((float) $line->amount, 4);
                $subtotal = round($subtotal + $amount, 4);
                $revenueAccount = $item->income_account_id ?: optional(Account::where('code', '4100')->first())->id;
                $revenueByAccount[$revenueAccount] = round(($revenueByAccount[$revenueAccount] ?? 0) + $amount, 4);

                // A service line took no stock back, so none goes out again.
                if ($item->tracks_inventory) {
                    $invAccount = AccountResolver::find($item, $return->warehouse) ?? $item->inventory_account_id;
                    // Take the restocked goods back out at current cost.
                    $out = $this->inventory->issue($item, $return->warehouse, $qty, [
                        'posting_date' => $date, 'entry_type' => 'issue', 'source' => $return,
                        'voucher_no' => $return->number, 'remarks' => 'Gahak se wapsi cancel',
                    ]);
                    $sleIds[] = $out->id;
                    $cost = abs((float) $out->value);
                    $cogsAccount = $item->cogs_account_id ?: optional(Account::where('code', '5100')->first())->id;
                    $cogsByAccount[$cogsAccount] = round(($cogsByAccount[$cogsAccount] ?? 0) + $cost, 4);
                    $inventoryByAccount[$invAccount] = round(($inventoryByAccount[$invAccount] ?? 0) + $cost, 4);
                }

                if ($line->sales_invoice_line_id && $line->invoiceLine) {
                    $il = SalesInvoiceLine::whereKey($line->sales_invoice_line_id)->lockForUpdate()->first();
                    if ($il) {
                        $il->update(['returned_qty' => round(max(0, (float) $il->returned_qty - $qty), 4)]);
                    }
                }
            }

            $tax = round((float) $return->tax_amount, 4);
            $total = round($subtotal + $tax, 4);

            [$currency, $rate] = $this->documentCurrency($return);

            $lines = [];
            foreach ($revenueByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = new LedgerLine((int) $accountId, credit: $amount, description: 'Sales return reversed', currency: $currency, fxRate: $rate);
                }
            }
            if ($tax > self::EPSILON) {
                $taxAccount = Account::where('control_type', 'tax')->where('type', 'liability')->first();
                $lines[] = new LedgerLine($taxAccount->id, credit: $tax, description: 'Output tax restored', currency: $currency, fxRate: $rate);
            }
            $lines[] = new LedgerLine(accountId: $receivable->id, debit: $total, description: "Gahak se wapsi {$return->number} cancel", currency: $currency, fxRate: $rate, partyType: $return->customer->getMorphClass(), partyId: $return->customer->id);
            foreach ($inventoryByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = LedgerLine::credit((int) $accountId, $amount, 'Inventory relieved');
                }
            }
            foreach ($cogsByAccount as $accountId => $amount) {
                if ($amount > self::EPSILON) {
                    $lines[] = LedgerLine::debit((int) $accountId, $amount, 'COGS restored');
                }
            }

            $lines = $this->squareInBase($lines);

            $journal = $this->posting->post(new LedgerEntry(
                entryDate: $date, lines: $lines, type: 'sales_return_reversal', reference: $return->number,
                memo: "Gahak se wapsi {$return->number} cancel", source: $return,
            ));
            StockLedgerEntry::whereIn('id', $sleIds)->update(['journal_id' => $journal->id]);

            $return->update(['status' => 'reversed', 'reversal_journal_id' => $journal->id, 'reversed_at' => now()]);

            return $return;
        });

        // The Khata went up again: let the bills' "Baqi" follow it.
        app(AdvanceApplier::class)->settleCustomer($reversed->customer);

        return $reversed;
    }

    /**
     * The currency + rate the return is booked in: its bill's, so the customer's
     * foreign balance drops by the right amount. No bill (or a rupee bill) = base.
     *
     * @return array{0: string, 1: float}
     */
    private function documentCurrency(SalesReturn $return): array
    {
        $base = $this->tenant->get()->base_currency;
        $currency = $return->invoice?->currency ?: $base;
        if ($currency === $base) {
            return [$base, 1.0];
        }

        return [$currency, (float) $return->invoice->fx_rate ?: 1.0];
    }

    /**
     * Converting each foreign line to base rounds on its own, so the base total
     * can be off by a paisa fraction; put that crumb on Currency Gain/(Loss)
     * (4400) so the voucher balances exactly.
     *
     * @param  array<int, LedgerLine>  $lines
     * @return array<int, LedgerLine>
     */
    private function squareInBase(array $lines): array
    {
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $l) {
            $r = (float) $l->fxRate ?: 1.0;
            $debit = round($debit + round((float) $l->debit * $r, 4), 4);
            $credit = round($credit + round((float) $l->credit * $r, 4), 4);
        }
        $gap = round($debit - $credit, 4);
        if (abs($gap) < 0.00005) {
            return $lines;
        }

        $fx = Account::where('code', '4400')->first();
        if (! $fx) {
            throw new SalesException('Currency ke farq ka khata (4400) nahi mila — admin se rabta karein.');
        }
        $lines[] = $gap > 0
            ? LedgerLine::credit($fx->id, $gap, 'Currency rounding')
            : LedgerLine::debit($fx->id, -$gap, 'Currency rounding');

        return $lines;
    }

    /**
     * Tax given back on a return against a bill can never be more than the tax
     * that bill charged, less what earlier returns already gave back.
     */
    private function checkTax(SalesReturn $return): void
    {
        $tax = round((float) $return->tax_amount, 4);
        if ($tax <= self::EPSILON || ! $return->invoice) {
            return;
        }

        $given = (float) SalesReturn::where('sales_invoice_id', $return->invoice->id)
            ->where('status', 'posted')->whereKeyNot($return->id)->sum('tax_amount');
        $left = round(max(0, (float) $return->invoice->tax_amount - $given), 4);
        if ($tax - $left > self::EPSILON) {
            throw new SalesException($left <= self::EPSILON
                ? "Bill {$return->invoice->number} par tax nahi laga tha (ya pehle hi wapas ho chuka) — wapsi mein Tax khaali chhorein."
                : "Bill {$return->invoice->number} par sirf ".self::plain($left).' tax wapas ho sakta hai.');
        }
    }

    /** 300.0000 → "300", 12.5 → "12.50" — the way the owner reads a figure. */
    private static function plain(float $value): string
    {
        return abs($value - round($value)) < 0.005 ? number_format($value, 0) : number_format($value, 2);
    }

    /**
     * Per-unit cost to restock at: the invoice line's snapshot, else the current
     * average cost, else the last cost this maal moved at, else its standard cost.
     * Never the sale rate — that would put profit into the stock value.
     */
    private function unitCost($line, $item, int $warehouseId): float
    {
        if ($line->sales_invoice_line_id && $line->invoiceLine && (float) $line->invoiceLine->quantity > 0 && (float) $line->invoiceLine->cost > 0) {
            return round((float) $line->invoiceLine->cost / (float) $line->invoiceLine->quantity, 6);
        }
        $wac = (float) (StockBalance::where('item_id', $item->id)->where('warehouse_id', $warehouseId)->first()?->averageRate() ?? 0);
        if ($wac > 0) {
            return round($wac, 6);
        }

        // Sold out: the cost it last moved at — this godown first, then any.
        $last = fn (?int $warehouse) => (float) (StockLedgerEntry::where('item_id', $item->id)
            ->when($warehouse, fn ($q) => $q->where('warehouse_id', $warehouse))
            ->where('rate', '>', 0)
            ->orderByDesc('posting_date')->orderByDesc('id')
            ->value('rate') ?? 0);
        $lastCost = $last($warehouseId) ?: $last(null);
        if ($lastCost > 0) {
            return round($lastCost, 6);
        }
        if ((float) $item->standard_cost > 0) {
            return round((float) $item->standard_cost, 6);
        }

        return round((float) $line->rate, 6);
    }

    private function allocateNumber(): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $this->tenant->id(), 'key' => 'sales_return'],
            ['prefix' => 'CRN-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('sales_return');
    }
}
