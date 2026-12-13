<?php

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Company;
use App\Support\Tenancy\TenantManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agent (consignment) and in-transit godowns made on the Godown screen got no
 * inventory-account override, so their stock stayed on the maal's own account
 * (1121/1123) and the Consignment Stock page never matched GL 1124/1140. New
 * godowns now get the override on creation; this gives the existing ones theirs:
 * consignment -> 1124 Inventory on Consignment, transit -> 1140 Goods in Transit.
 *
 * A godown that already holds stock first gets a reclass voucher (Dr 1124|1140 /
 * Cr the maal's own stock account) for the value it holds, so the ledger keeps
 * matching the godown. If that voucher cannot be posted (e.g. the month is
 * locked) or a maal has no stock account, the godown is left as it was.
 * Idempotent: only touches godowns with no override yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        $targets = ['consignment' => '1124', 'transit' => '1140'];
        $tenant = app(TenantManager::class);
        $posting = app(PostingEngine::class);

        $godowns = DB::table('warehouses')
            ->whereIn('type', array_keys($targets))
            ->whereNull('inventory_account_id')
            ->orderBy('id')
            ->get(['id', 'company_id', 'code', 'type']);

        foreach ($godowns as $godown) {
            $accountId = DB::table('accounts')
                ->where('company_id', $godown->company_id)
                ->where('code', $targets[$godown->type])
                ->where('is_group', false)
                ->value('id');
            if (! $accountId) {
                continue;
            }

            // Value currently held in this godown, per the maal's own stock account.
            $held = DB::table('stock_balances as b')
                ->join('items as i', 'i.id', '=', 'b.item_id')
                ->where('b.company_id', $godown->company_id)
                ->where('b.warehouse_id', $godown->id)
                ->where('b.value', '<>', 0)
                ->get(['i.inventory_account_id', 'b.value']);

            if ($held->contains(fn ($row) => $row->inventory_account_id === null)) {
                continue; // cannot tell which account the value sits on
            }

            $net = [];
            foreach ($held as $row) {
                $from = (int) $row->inventory_account_id;
                if ($from === (int) $accountId) {
                    continue;
                }
                $net[$from] = round(($net[$from] ?? 0) + (float) $row->value, 4);
            }

            $lines = [];
            $total = 0.0;
            foreach ($net as $from => $value) {
                if (abs($value) < 0.00005) {
                    continue;
                }
                $lines[] = $value > 0
                    ? LedgerLine::credit($from, $value, "Godown {$godown->code} ka stock")
                    : LedgerLine::debit($from, -$value, "Godown {$godown->code} ka stock");
                $total = round($total + $value, 4);
            }
            if (abs($total) >= 0.00005) {
                $lines[] = $total > 0
                    ? LedgerLine::debit((int) $accountId, $total, "Godown {$godown->code} ka stock")
                    : LedgerLine::credit((int) $accountId, -$total, "Godown {$godown->code} ka stock");
            }

            if (count($lines) >= 2) {
                $company = Company::find($godown->company_id);
                if (! $company) {
                    continue;
                }
                try {
                    $tenant->withCompany($company, fn () => $posting->post(new LedgerEntry(
                        entryDate: now()->toDateString(),
                        lines: $lines,
                        type: 'stock_reclass',
                        memo: "Godown {$godown->code} ka stock apne khate ({$targets[$godown->type]}) mein",
                        reference: $godown->code,
                    )));
                } catch (PostingException) {
                    continue; // leave this godown untouched rather than split stock and ledger
                }
            }

            DB::table('warehouses')->where('id', $godown->id)->update([
                'inventory_account_id' => $accountId,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the reclass vouchers are real ledger entries; reverse them by hand if needed.
    }
};
