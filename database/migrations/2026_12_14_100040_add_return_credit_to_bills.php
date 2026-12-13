<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Goods returned WITHOUT naming a bill still lower the party's Khata. That
 * credit is spread over their open bills (oldest first) so each bill's "Baqi"
 * and the aging reports agree with the Khata — this column records how much
 * of such return credit a bill has taken. See App\Payments\AdvanceApplier.
 *
 * payment_allocations.via_advance marks money tied to a bill LATER, from an
 * advance (AdvanceApplier) — such money was not paid for that bill, so
 * cancelling the bill must never undo that payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_invoices', 'purchase_bills'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('return_credit', 18, 4)->default(0)->after('amount_paid');
            });
        }

        Schema::table('payment_allocations', function (Blueprint $t) {
            $t->boolean('via_advance')->default(false)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('payment_allocations', function (Blueprint $t) {
            $t->dropColumn('via_advance');
        });

        foreach (['sales_invoices', 'purchase_bills'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('return_credit');
            });
        }
    }
};
