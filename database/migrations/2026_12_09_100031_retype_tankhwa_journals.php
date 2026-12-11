<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Tankhwa Dein" used to post its voucher as a plain 'payment', the same type
 * as a supplier payment, so Aaj ka Hisaab could not tell the two apart. New
 * entries post as 'tankhwa'; this gives the existing ones the same type.
 * Journal type is a display/grouping label only — no balance depends on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('journals')
            ->where('type', 'payment')
            ->whereNull('source_type')
            ->where('memo', 'like', 'Tankhwa — %')
            ->update(['type' => 'tankhwa']);
    }

    public function down(): void
    {
        DB::table('journals')
            ->where('type', 'tankhwa')
            ->update(['type' => 'payment']);
    }
};
