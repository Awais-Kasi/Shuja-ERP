<?php

namespace App\Ledger;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Journal;
use App\Models\NumberSequence;
use App\Support\Tenancy\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The single component allowed to write journals. Every module posts through
 * here so that the ledger invariants — balanced, atomic, into an open period,
 * against postable accounts — hold in exactly one place.
 */
class PostingEngine
{
    /** Money is compared in integer units of 1/10000 to avoid float drift. */
    private const SCALE = 10000;

    public function __construct(
        private readonly TenantManager $tenant,
        private readonly ?FiscalCalendar $calendar = null,
    ) {}

    public function postDocument(PostsToLedger $document): Journal
    {
        return $this->post($document->toLedgerEntry());
    }

    public function post(LedgerEntry $entry): Journal
    {
        $company = $this->tenant->get();
        if (! $company) {
            throw new PostingException('Koi kaarobar chuna hua nahi. Dobara login karein.');
        }
        $companyId = $company->id;
        $baseCurrency = $company->base_currency;

        if (count($entry->lines) < 2) {
            throw new PostingException('Voucher mein kam az kam do lines honi chahiye.');
        }

        $period = $this->resolvePeriod($entry->entryDate);

        $accounts = Account::query()
            ->whereIn('id', array_map(fn (LedgerLine $l) => $l->accountId, $entry->lines))
            ->get()
            ->keyBy('id');

        $prepared = [];
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($entry->lines as $index => $line) {
            $account = $accounts->get($line->accountId);
            if (! $account) {
                throw new PostingException("Khata #{$line->accountId} is kaarobar mein nahi mila.");
            }
            if (! $account->isPostable()) {
                throw new PostingException("Khata {$account->code} — {$account->name} group ya band khata hai, is mein entry nahi ho sakti.");
            }

            $debit = round((float) $line->debit, 4);
            $credit = round((float) $line->credit, 4);

            if (($debit > 0) === ($credit > 0)) {
                throw new PostingException('Har line mein ya Debit ho ya Credit — ek hi raqam likhein.');
            }

            $rate = (float) $line->fxRate ?: 1.0;
            $baseDebit = round($debit * $rate, 4);
            $baseCredit = round($credit * $rate, 4);

            $totalDebit += (int) round($baseDebit * self::SCALE);
            $totalCredit += (int) round($baseCredit * self::SCALE);

            $prepared[] = [
                'company_id' => $companyId,
                'account_id' => $account->id,
                'cost_center_id' => $line->costCenterId,
                'line_no' => $index + 1,
                'description' => $line->description,
                'debit' => $debit,
                'credit' => $credit,
                'currency' => $line->currency ?: $baseCurrency,
                'fx_rate' => $rate,
                'base_debit' => $baseDebit,
                'base_credit' => $baseCredit,
                'party_type' => $line->partyType,
                'party_id' => $line->partyId,
            ];
        }

        if ($totalDebit !== $totalCredit) {
            $d = number_format($totalDebit / self::SCALE, 2);
            $c = number_format($totalCredit / self::SCALE, 2);
            throw new PostingException("Voucher barabar nahi: Debit {$d} aur Credit {$c} ek jaise hone chahiye.");
        }

        return DB::transaction(function () use ($entry, $companyId, $period, $prepared) {
            $journal = Journal::create([
                'company_id' => $companyId,
                'period_id' => $period->id,
                'number' => $this->allocateNumber($companyId),
                'entry_date' => $entry->entryDate,
                'type' => $entry->type,
                'reference' => $entry->reference,
                'memo' => $entry->memo,
                'status' => 'draft',
                'source_type' => $entry->source?->getMorphClass(),
                'source_id' => $entry->source?->getKey(),
                'created_by' => Auth::id(),
            ]);

            foreach ($prepared as $line) {
                $journal->lines()->create($line);
            }

            // Flip to posted last, so the deferred balance check validates a
            // complete, balanced set at commit.
            $journal->update(['status' => 'posted', 'posted_at' => now()]);

            return $journal->load('lines');
        });
    }

    /**
     * Reverse a posted journal by posting a mirror entry. The original stays
     * posted; the two net to zero and both remain in the audit trail.
     *
     * Runs under a row lock so a double click (or two people) can never
     * reverse the same journal twice, and a mirror is never itself mirrored.
     */
    public function reverse(Journal $journal, ?string $date = null): Journal
    {
        return DB::transaction(function () use ($journal, $date) {
            $original = Journal::query()->whereKey($journal->id)->lockForUpdate()->first();

            if (! $original || ! $original->isPosted()) {
                throw new PostingException('Sirf pakka voucher wapas ho sakta hai.');
            }
            if ($original->reverses_id !== null) {
                throw new PostingException("{$original->number} khud ek ulta (wapsi) voucher hai — isay dobara ulta nahi kar sakte.");
            }
            $existing = Journal::query()->where('reverses_id', $original->id)->value('number');
            if ($existing) {
                throw new PostingException("{$original->number} pehle hi wapas ho chuka hai ({$existing}).");
            }

            $lines = $original->lines()->get()->map(fn ($l) => new LedgerLine(
                accountId: $l->account_id,
                debit: (float) $l->credit,
                credit: (float) $l->debit,
                costCenterId: $l->cost_center_id,
                description: $l->description,
                currency: $l->currency,
                fxRate: (float) $l->fx_rate,
                partyType: $l->party_type,
                partyId: $l->party_id,
            ))->all();

            $reversal = $this->post(new LedgerEntry(
                entryDate: $date ?? now()->toDateString(),
                lines: $lines,
                type: 'reversal',
                memo: "{$original->number} ki galti theek (ulta)",
                reference: $original->number,
            ));

            $reversal->update(['reverses_id' => $original->id]);

            return $reversal;
        });
    }

    private function resolvePeriod(string $date): AccountingPeriod
    {
        $period = AccountingPeriod::query()
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->first()
            // Past the last year-end? Open the next year by itself (bounded).
            ?? ($this->calendar ?? app(FiscalCalendar::class))->ensureCovers($date);

        if (! $period) {
            $shown = rescue(fn () => Carbon::parse($date)->format('d-m-Y'), $date, false);
            throw new PostingException("{$shown} ki tareekh ka hisaab ka saal system mein nahi hai. Tareekh check karein, ya admin se rabta karein.");
        }
        if ($period->status === 'locked') {
            throw new PostingException("{$period->name} ka mahina band (lock) hai — is mein entry nahi ho sakti. Admin se kholwayein.");
        }

        return $period;
    }

    private function allocateNumber(int $companyId): string
    {
        NumberSequence::firstOrCreate(
            ['company_id' => $companyId, 'key' => 'journal'],
            ['prefix' => 'JV-', 'padding' => 5, 'next_number' => 1],
        );

        return NumberSequence::next('journal');
    }
}
