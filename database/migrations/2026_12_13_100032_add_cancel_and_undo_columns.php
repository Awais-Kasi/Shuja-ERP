<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Galti? Cancel karein" for bills, maal-aamad (GRN) and stock durusti, and
 * "Wapas karein" for Dihari work / payments. Nothing is ever deleted: the
 * document keeps its row, is marked cancelled / reversed, and points at the
 * opposite (ulta) voucher that undid it.
 */
return new class extends Migration
{
    /** @var array<int, string> */
    private array $documents = ['sales_invoices', 'purchase_bills', 'goods_receipts', 'stock_adjustments'];

    /** @var array<int, string> */
    private array $wages = ['wage_entries', 'wage_payments'];

    public function up(): void
    {
        foreach ($this->documents as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('cancel_journal_id')->nullable()->constrained('journals')->nullOnDelete();
                $t->timestamp('cancelled_at')->nullable();
            });
        }

        foreach ($this->wages as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('reversal_journal_id')->nullable()->constrained('journals')->nullOnDelete();
                $t->timestamp('reversed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->documents as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('cancel_journal_id');
                $t->dropColumn('cancelled_at');
            });
        }

        foreach ($this->wages as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('reversal_journal_id');
                $t->dropColumn('reversed_at');
            });
        }
    }
};
