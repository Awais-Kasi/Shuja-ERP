<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Recurring\RecurringJournalService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Console\Command;

/**
 * Posts every recurring journal (rent, salaries, ...) that has fallen due, for
 * every active company, so the templates really run "by themselves" instead of
 * waiting for someone to press "Run due" on the screen. A template whose date is
 * in a locked or missing period stops there and is retried on the next run.
 * Safe to run any number of times: the service locks and advances each template.
 */
class RunRecurringJournalsCommand extends Command
{
    protected $signature = 'recurring:run';

    protected $description = 'Post all due recurring journals for every active company';

    public function handle(TenantManager $tenant, RecurringJournalService $service): int
    {
        foreach (Company::query()->where('is_active', true)->get() as $company) {
            $tenant->withCompany($company, function () use ($service, $company) {
                // "Today" is the company's own date, not the server's.
                $asOf = now($company->timezone ?: config('app.timezone'))->toDateString();
                $result = $service->runDue($asOf);

                $this->line(sprintf('%s: %d journal(s) posted', $company->code, $result['generated']));
                foreach ($result['errors'] as $error) {
                    $this->warn(sprintf('%s: %s (%s) — %s', $company->code, $error['template'], $error['date'], $error['message']));
                }
            });
        }

        return self::SUCCESS;
    }
}
