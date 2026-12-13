<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three more "Nai Kharcha" heads the owner asked for — Factory, Machinery and
 * Kitchen — as expense accounts under Operating Expenses (6000) in every
 * company. Idempotent: a company that already has the code keeps its account.
 */
return new class extends Migration
{
    private const ACCOUNTS = [
        '6800' => 'Factory Expenses',
        '6810' => 'Machinery Repair & Maintenance',
        '6820' => 'Kitchen & Staff Food',
    ];

    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $parentId = DB::table('accounts')
                ->where('company_id', $companyId)
                ->where('code', '6000')
                ->value('id');

            if (! $parentId) {
                continue; // a company without the standard chart — nothing to hang them on
            }

            foreach (self::ACCOUNTS as $code => $name) {
                $exists = DB::table('accounts')
                    ->where('company_id', $companyId)
                    ->where('code', $code)
                    ->exists();

                if (! $exists) {
                    DB::table('accounts')->insert([
                        'company_id' => $companyId,
                        'parent_id' => $parentId,
                        'code' => $code,
                        'name' => $name,
                        'type' => 'expense',
                        'is_group' => false,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Only remove the ones nothing was ever posted to.
        DB::table('accounts')
            ->whereIn('code', array_keys(self::ACCOUNTS))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('journal_lines')
                ->whereColumn('journal_lines.account_id', 'accounts.id'))
            ->delete();
    }
};
