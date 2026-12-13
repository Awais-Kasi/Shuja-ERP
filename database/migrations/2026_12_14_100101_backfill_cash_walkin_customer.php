<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Companies made through Admin > Naya Kaarobar after 2026_12_04_100030 ran got
 * no built-in "Cash Walk-in (Phutkar)" gahak, so Nai Bikri had nothing to
 * pre-select. Give every company one (new companies now get it on creation).
 * Idempotent: skips companies that already have a CASH customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $exists = DB::table('customers')
                ->where('company_id', $companyId)
                ->where('code', 'CASH')
                ->exists();

            if (! $exists) {
                DB::table('customers')->insert([
                    'company_id' => $companyId,
                    'code' => 'CASH',
                    'name' => 'Cash Walk-in (Phutkar)',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the customer may already carry sales.
    }
};
