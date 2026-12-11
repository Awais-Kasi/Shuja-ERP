<?php

namespace App\Ledger;

use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Support\Tenancy\TenantManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the accounting calendar open-ended: when the business reaches a date
 * after its last fiscal year-end, the next year and its 12 monthly periods are
 * created automatically (open), instead of every sale failing with "no period".
 *
 * It only ever extends FORWARD from the last year-end, and only up to about a
 * year ahead of today — so a typo like 2072 can't open decades of years, and
 * dates before the first year are never invented.
 */
class FiscalCalendar
{
    /** How far ahead of today a posting date may open a new year by itself. */
    public const MAX_DAYS_AHEAD = 366;

    /** Safety stop: never create more than this many years in one go. */
    private const MAX_YEARS_PER_CALL = 5;

    /** First key of the Postgres advisory lock that guards year creation (second key = company id). */
    private const LOCK_NAMESPACE = 7301;

    public function __construct(private readonly TenantManager $tenant) {}

    /**
     * Make sure the active company has a period covering $date, creating the
     * missing year(s) after the last year-end when allowed. Returns the
     * covering period, or null when the date is not one to open by itself.
     */
    public function ensureCovers(string $date): ?AccountingPeriod
    {
        $company = $this->tenant->get();
        $target = rescue(fn () => CarbonImmutable::parse($date)->startOfDay(), null, false);
        if (! $company || ! $target) {
            return null;
        }

        $today = CarbonImmutable::today();
        if ($target->gt($today->addDays(self::MAX_DAYS_AHEAD))) {
            return null;
        }

        return DB::transaction(function () use ($company, $target, $today) {
            // Serialise year creation per company (this runs about once a year);
            // a concurrent request waits here, then sees the year already made.
            $this->lockCompany($company);

            $covering = $this->periodFor($target);
            if ($covering) {
                return $covering;
            }

            $latest = FiscalYear::query()->orderByDesc('ends_on')->first();

            if ($latest === null) {
                // A company with no calendar at all: open the year holding the date,
                // but only for a date near today.
                if ($target->lt($today->subDays(self::MAX_DAYS_AHEAD))) {
                    return null;
                }
                $this->createYear($company, $this->yearStartFor($company, $target));
            } else {
                $lastEnd = CarbonImmutable::parse($latest->ends_on)->startOfDay();
                if ($target->lte($lastEnd)) {
                    return null; // inside or before the known years: never invent those
                }

                $next = $lastEnd->addDay();
                for ($i = 0; $i < self::MAX_YEARS_PER_CALL && $next->lte($target); $i++) {
                    $this->createYear($company, $next);
                    $next = $next->addYear();
                }
            }

            return $this->periodFor($target);
        });
    }

    /**
     * Create one fiscal year starting on $start, with 12 open monthly periods.
     */
    public function createYear(Company $company, CarbonImmutable $start): FiscalYear
    {
        $start = $start->startOfDay();
        $end = $start->addYear()->subDay();

        $year = FiscalYear::create([
            'company_id' => $company->id,
            'name' => self::yearName($start, $end),
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'status' => 'open',
        ]);

        for ($i = 0; $i < 12; $i++) {
            $periodStart = $start->addMonths($i);
            $periodEnd = $start->addMonths($i + 1)->subDay();
            $year->periods()->create([
                'company_id' => $company->id,
                'name' => $periodStart->format('M Y'),
                'starts_on' => $periodStart->toDateString(),
                'ends_on' => ($periodEnd->gt($end) ? $end : $periodEnd)->toDateString(),
                'status' => 'open',
            ]);
        }

        return $year;
    }

    /** First day of the fiscal year that contains $date for this company. */
    public function yearStartFor(Company $company, CarbonImmutable $date): CarbonImmutable
    {
        $month = (int) ($company->fiscal_start_month ?: 7);
        $year = $date->month >= $month ? $date->year : $date->year - 1;

        return CarbonImmutable::create($year, $month, 1);
    }

    /** "FY 2026-2027", or "FY 2027" for a calendar-year company. */
    public static function yearName(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->year === $end->year
            ? "FY {$start->year}"
            : "FY {$start->year}-{$end->year}";
    }

    private function periodFor(CarbonImmutable $date): ?AccountingPeriod
    {
        return AccountingPeriod::query()
            ->whereDate('starts_on', '<=', $date->toDateString())
            ->whereDate('ends_on', '>=', $date->toDateString())
            ->first();
    }

    /**
     * A per-company lock held until the surrounding transaction ends. On
     * Postgres this is an advisory lock, NOT "FOR UPDATE" on the company row:
     * the posting transactions that call this already hold a FOR KEY SHARE lock
     * on that row (from the company_id foreign keys of the rows they inserted),
     * and two of them both asking for FOR UPDATE would deadlock. SQLite (tests)
     * has a single writer, so a no-op lockForUpdate is enough there.
     */
    private function lockCompany(Company $company): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACE, (int) $company->id]);

            return;
        }

        Company::query()->whereKey($company->id)->lockForUpdate()->first();
    }
}
