<?php

namespace App\Support;

use App\Models\GoodsReceipt;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\PurchaseBill;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Models\WageEntry;
use App\Models\WagePayment;
use Illuminate\Support\Collection;

/**
 * Maps a journal (voucher) to the screen of the document it came from — the
 * bill / raseed / return / stock durusti / dihari khata — so the owner opens
 * that instead of an accountant's voucher. Used by Aaj ka Hisaab, the
 * dashboard and the voucher screen itself.
 */
class DocumentLinks
{
    /**
     * Where each journal's row should open — only when the user may open that
     * screen. A reversal opens the document of the entry it undid. A Nai
     * Kharcha (and its ulta) opens Saare Kharchay on its day, where it can be
     * changed or undone — unless $lists is false (the voucher screen, which
     * only wants a real bill / raseed). Other entries with no document (manual
     * vouchers, Tankhwa…) get no URL. Batch-loaded (no N+1).
     *
     * @param  Collection<int, Journal>  $journals
     * @return array<int, string> journal id => url
     */
    public static function forJournals(Collection $journals, ?User $user, bool $lists = true): array
    {
        if (! $user || $journals->isEmpty()) {
            return [];
        }

        // A reversal carries no source of its own — use the original entry's.
        $originalIds = $journals
            ->filter(fn (Journal $j) => $j->source_type === null && $j->reverses_id !== null)
            ->pluck('reverses_id')->unique()->values();
        $originals = $originalIds->isEmpty()
            ? collect()
            : Journal::whereIn('id', $originalIds)->get(['id', 'type', 'entry_date', 'source_type', 'source_id'])->keyBy('id');

        /** @var array<int, array{0: ?string, 1: ?int}> $sources journal id => [source_type, source_id] */
        $sources = [];
        /** @var array<int, string> $expenseDays journal id => the Nai Kharcha's day (for it and its ulta) */
        $expenseDays = [];
        foreach ($journals as $j) {
            $origin = ($j->source_type === null && $j->reverses_id !== null)
                ? $originals->get($j->reverses_id)
                : $j;
            $sources[$j->id] = [$origin?->source_type, $origin?->source_id !== null ? (int) $origin->source_id : null];
            if ($origin?->type === 'expense' && $origin->entry_date !== null) {
                $expenseDays[$j->id] = $origin->entry_date->toDateString();
            }
        }

        $paymentClass = (new Payment)->getMorphClass();
        $paymentIds = collect($sources)
            ->filter(fn (array $s) => $s[0] === $paymentClass && $s[1] !== null)
            ->map(fn (array $s) => $s[1])->unique()->values();
        $directions = $paymentIds->isEmpty()
            ? collect()
            : Payment::whereIn('id', $paymentIds)->pluck('direction', 'id');

        // Dihari entries carry no source; their wage rows point back at the journal
        // (for an undone row, at the journal its ulta voucher reverses).
        $wageKey = fn (Journal $j) => $j->reverses_id !== null && $j->source_type === null ? (int) $j->reverses_id : (int) $j->id;
        $wageJournalIds = $journals
            ->filter(fn (Journal $j) => in_array($j->type, ['wage_entry', 'wage_payment'], true) || ($j->type === 'reversal' && $j->reverses_id !== null))
            ->map($wageKey)->unique()->values();
        $wageWorkers = $wageJournalIds->isEmpty()
            ? collect()
            : WageEntry::whereIn('journal_id', $wageJournalIds)->pluck('wage_worker_id', 'journal_id')
                ->union(WagePayment::whereIn('journal_id', $wageJournalIds)->pluck('wage_worker_id', 'journal_id'));

        /** @var array<string, array{0: string, 1: string}> $routes morph class => [path prefix, ability that opens it] */
        $routes = [
            (new SalesInvoice)->getMorphClass() => ['/sales/invoices/', 'sales.invoice.post'],
            (new PurchaseBill)->getMorphClass() => ['/purchase/bills/', 'purchase.bill.post'],
            (new GoodsReceipt)->getMorphClass() => ['/purchase/receipts/', 'purchase.grn.create'],
            (new SalesReturn)->getMorphClass() => ['/sales/returns/', 'sales.return.create'],
            (new PurchaseReturn)->getMorphClass() => ['/purchase/returns/', 'purchase.return.create'],
            (new StockAdjustment)->getMorphClass() => ['/inventory/adjustments/', 'inventory.stock.view'],
        ];

        $allowed = [];
        $can = function (string $ability) use ($user, &$allowed): bool {
            return $allowed[$ability] ??= $user->can($ability);
        };

        $urls = [];
        foreach ($journals as $j) {
            [$type, $id] = $sources[$j->id];
            $target = null;

            if ($lists && isset($expenseDays[$j->id])) {
                // Nai Kharcha (a corrected one points at the kharcha it replaced).
                $day = $expenseDays[$j->id];
                $target = ["/expenses?from={$day}&to={$day}", 'purchase.payment.manage'];
            } elseif ($type !== null && $id !== null) {
                if ($type === $paymentClass) {
                    $target = match ($directions->get($id)) {
                        'receive' => ['/sales/receipts/', 'sales.receipt.manage'],
                        'pay' => ['/purchase/payments/', 'purchase.payment.manage'],
                        default => null,
                    };
                } else {
                    $target = $routes[$type] ?? null;
                }
                $target = $target ? [$target[0].$id, $target[1]] : null;
            } elseif ($wageWorkers->has($wageKey($j))) {
                $target = ['/hr/wages/'.$wageWorkers->get($wageKey($j)), 'hr.payroll.run'];
            }

            if ($target && $can($target[1])) {
                $urls[$j->id] = $target[0];
            }
        }

        return $urls;
    }
}
