<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One payroll run per company and month — but a run that was reversed (wapas)
 * no longer counts, so a month whose salary was undone can be run again.
 * The plain unique index becomes a partial one (WHERE status <> 'reversed');
 * PostgreSQL and SQLite both support partial indexes with the same SQL.
 */
return new class extends Migration
{
    private const OLD = 'payroll_runs_company_id_period_year_period_month_unique';

    private const NEW = 'payroll_runs_one_live_run_per_month';

    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropUnique(self::OLD);
        });

        DB::statement('CREATE UNIQUE INDEX '.self::NEW." ON payroll_runs (company_id, period_year, period_month) WHERE status <> 'reversed'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::NEW);

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->unique(['company_id', 'period_year', 'period_month']);
        });
    }
};
