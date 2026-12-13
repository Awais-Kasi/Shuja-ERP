<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Employee;
use App\Models\Journal;
use App\Models\RecurringJournal;
use App\Support\DocumentLinks;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class JournalController extends Controller
{
    /**
     * Voucher kinds that have no document of their own, so this screen is the
     * right place to undo them. Everything else (a bill, raseed, return,
     * dihari, payroll, closing…) must be undone from its own screen, or the
     * ledger would disagree with the stock, the bill and the Khata.
     */
    private const REVERSIBLE_HERE = ['manual', 'opening', 'recurring', 'expense', 'tankhwa'];

    private function reversibleHere(Journal $journal): bool
    {
        // A recurring voucher points at its template, but the template keeps no
        // per-voucher state (it only remembers the next due date), so undoing
        // one here is safe — and this is the only place it can be undone.
        $ownSource = $journal->source_type === null
            || ($journal->type === 'recurring' && $journal->source_type === (new RecurringJournal)->getMorphClass())
            // Tankhwa Dein points at the mulazim, who keeps no per-payment state.
            || ($journal->type === 'tankhwa' && $journal->source_type === (new Employee)->getMorphClass());

        return $ownSource
            && $journal->reverses_id === null
            && in_array($journal->type, self::REVERSIBLE_HERE, true);
    }

    public function index(Request $request): Response
    {
        $journals = Journal::query()
            ->withSum('lines as debit_total', 'base_debit')
            ->withCount('lines')
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->paginate(20)
            ->through(fn (Journal $j) => [
                'id' => $j->id,
                'number' => $j->number,
                'entry_date' => $j->entry_date->toDateString(),
                'type' => $j->type,
                'reference' => $j->reference,
                'memo' => $j->memo,
                'status' => $j->status,
                'amount' => (float) $j->debit_total,
                'lines_count' => $j->lines_count,
            ]);

        return Inertia::render('accounting/journals/index', [
            'journals' => $journals,
        ]);
    }

    public function create(TenantManager $tenant): Response
    {
        return Inertia::render('accounting/journals/create', [
            'accounts' => Account::query()
                ->where('is_group', false)
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'type'])
                ->map(fn (Account $a) => [
                    'id' => $a->id,
                    'code' => $a->code,
                    'name' => $a->name,
                    'type' => $a->type->value,
                ]),
            'costCenters' => CostCenter::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'baseCurrency' => $tenant->get()?->base_currency,
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request, PostingEngine $engine): RedirectResponse
    {
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'memo' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.cost_center_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);

        $lines = array_map(fn (array $l) => new LedgerLine(
            accountId: (int) $l['account_id'],
            debit: $l['debit'] ?? 0,
            credit: $l['credit'] ?? 0,
            costCenterId: $l['cost_center_id'] ?? null,
            description: $l['description'] ?? null,
        ), $validated['lines']);

        try {
            $journal = $engine->post(new LedgerEntry(
                entryDate: $validated['entry_date'],
                lines: $lines,
                type: 'manual',
                reference: $validated['reference'] ?? null,
                memo: $validated['memo'] ?? null,
            ));
        } catch (PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return redirect()
            ->route('accounting.journals.show', $journal)
            ->with('success', "Voucher {$journal->number} pakka ho gaya.");
    }

    public function show(Request $request, Journal $journal): Response
    {
        $journal->load(['lines.account', 'lines.costCenter', 'creator', 'reverses']);
        $reversedBy = Journal::query()->where('reverses_id', $journal->id)->first(['id', 'number']);
        $sourceUrl = DocumentLinks::forJournals(collect([$journal]), $request->user())[$journal->id] ?? null;

        return Inertia::render('accounting/journals/show', [
            'can_reverse' => $journal->isPosted() && ! $reversedBy && $this->reversibleHere($journal),
            'source_url' => $sourceUrl,
            'reversed_by' => $reversedBy ? ['id' => $reversedBy->id, 'number' => $reversedBy->number] : null,
            'journal' => [
                'id' => $journal->id,
                'number' => $journal->number,
                'entry_date' => $journal->entry_date->toDateString(),
                'type' => $journal->type,
                'reference' => $journal->reference,
                'memo' => $journal->memo,
                'status' => $journal->status,
                'posted_at' => $journal->posted_at?->toDayDateTimeString(),
                'created_by' => $journal->creator?->name,
                'reverses' => $journal->reverses?->number,
                'lines' => $journal->lines->map(fn ($l) => [
                    'id' => $l->id,
                    'account' => $l->account->code.' — '.$l->account->name,
                    'cost_center' => $l->costCenter?->name,
                    'description' => $l->description,
                    'debit' => (float) $l->base_debit,
                    'credit' => (float) $l->base_credit,
                ]),
            ],
        ]);
    }

    public function reverse(Request $request, Journal $journal, PostingEngine $engine): RedirectResponse
    {
        if (! $this->reversibleHere($journal)) {
            $fromDocument = isset(DocumentLinks::forJournals(collect([$journal]), $request->user())[$journal->id]);

            return back()->with('error', $fromDocument
                ? 'Yeh voucher kisi bill / raseed se bana hai — usi ki screen khol kar theek karein, warna stock aur khata ghalat ho jayenge.'
                : 'Yeh voucher yahan se wapas nahi ho sakta — jis screen se bana tha, wahan se theek karein.');
        }

        try {
            $reversal = $engine->reverse($journal);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('accounting.journals.show', $reversal)
            ->with('success', "{$journal->number} wapas ho gaya — ulta voucher {$reversal->number} ban gaya.");
    }
}
