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
 * A sales return is booked in its bill's own currency, so it always nets. A
 * purchase return leaves at the carried stock cost in the base currency, so it
 * nets only against a base-currency bill; a foreign-currency purchase bill
 * keeps its plain outstanding() rather than mixing rupees into dollars.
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
        if ($this->status === 'cancelled' || ! $this->returnsShareCurrency()) {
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
        // A cancelled bill is owed nothing (its voucher was undone).
        if ($this->status === 'cancelled') {
            return 0.0;
        }

        return max(0.0, round($this->outstanding() - $this->returnedTotal() - $this->returnCredit(), 4));
    }

    /** Credit from goods returned without naming a bill, spread onto this one (AdvanceApplier). */
    public function returnCredit(): float
    {
        return round((float) ($this->attributes['return_credit'] ?? 0), 4);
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

    /** Are this bill's returns booked in the bill's own currency? */
    protected function returnsShareCurrency(): bool
    {
        return $this->isInBaseCurrency();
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
