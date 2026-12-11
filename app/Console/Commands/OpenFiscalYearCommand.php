<?php

namespace App\Console\Commands;

use App\Ledger\FiscalCalendar;
use App\Models\Company;
use App\Support\Tenancy\TenantManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Opens the next fiscal year a little before it starts, for every active
 * company, so reports show the new year on its first morning. Posting also
 * opens it on demand (PostingEngine → FiscalCalendar); this just makes it
 * happen without waiting for the first sale. Safe to run any number of times.
 */
class OpenFiscalYearCommand extends Command
{
    protected $signature = 'fiscal:open-next-year {--days=31 : Open the year this many days before it starts}';

    protected $description = 'Make sure every active company has an open accounting year covering today and the next few weeks';

    public function handle(TenantManager $tenant, FiscalCalendar $calendar): int
    {
        $days = max(0, (int) $this->option('days'));
        $dates = [CarbonImmutable::today()->toDateString(), CarbonImmutable::today()->addDays($days)->toDateString()];

        foreach (Company::query()->where('is_active', true)->get() as $company) {
            $tenant->withCompany($company, function () use ($calendar, $company, $dates) {
                foreach ($dates as $date) {
                    $period = $calendar->ensureCovers($date);
                    $this->line(sprintf('%s: %s → %s', $company->code, $date, $period?->name ?? 'not opened'));
                }
            });
        }

        return self::SUCCESS;
    }
}
