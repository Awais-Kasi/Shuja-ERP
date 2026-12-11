<?php

namespace App\Models\Concerns;

use App\Models\Company;
use App\Support\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Builder;

/**
 * For a bill that goods can be returned against (SalesInvoice, PurchaseBill):
 * what is really still owed once returns are counted. A posted return credits
 * the party's Khata but never touches the bill's amount_paid, so outstanding()
 * alone overstates the "Baqi".
 *
 * Returns are posted in the base currency (a purchase return at the carried
 * stock cost, a sales return at the bill's line rates), so they are netted only
 * against base-currency bills; a foreign-currency bill keeps its plain
 * outstanding() rather than mixing rupees into dollars.
 *
 * The using model must define returns(): HasMany and outstanding(): float.
 */
trait NetsReturns
{
    /**
     * Goods taken back against this bill (posted, not reversed returns). Uses the
     * `posted_returns_total` loaded by withPostedReturns() when present.
     */
    public function returnedTotal(): float
    {
        if (! $this->isInBaseCurrency()) {
            return 0.0;
        }

        $sum = array_key_exists('posted_returns_total', $this->attributes)
            ? $this->attributes['posted_returns_total']
            : $this->returns()->where('status', 'posted')->sum('total');

        return round((float) $sum, 4);
    }

    /**
     * The "Baqi" shown to people, the cap for spreading money over bills, and
     * the most a payment may settle on this bill.
     */
    public function balanceDue(): float
    {
        return max(0.0, round($this->outstanding() - $this->returnedTotal(), 4));
    }

    /**
     * Load returnedTotal() for a whole list in one query (no N+1). With $asOf,
     * only returns dated on or before it count (aging "as of" a date).
     */
    public function scopeWithPostedReturns(Builder $query, ?string $asOf = null): Builder
    {
        return $query->withSum(['returns as posted_returns_total' => fn ($q) => $q->where('status', 'posted')
            ->when($asOf, fn ($w) => $w->whereDate('return_date', '<=', $asOf))], 'total');
    }

    private function isInBaseCurrency(): bool
    {
        if (! $this->currency) {
            return true;
        }

        $tenant = app(TenantManager::class)->get();
        $base = $tenant && (int) $tenant->id === (int) $this->company_id
            ? $tenant->base_currency
            : Company::whereKey($this->company_id)->value('base_currency');

        return $base === null || $this->currency === $base;
    }
}
