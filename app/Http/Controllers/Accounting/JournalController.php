<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Journal;
use App\Models\RecurringJournal;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WageWorker;
use App\Support\DocumentLinks;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
    private const REVERSIBLE_HERE = ['manual', 'opening', 'recurring', 'expense', 'tankhwa', 'transfer'];

    private function reversibleHere(Journal $journal): bool
    {
        // A recurring voucher points at its template, but the template keeps no
        // per-voucher state (it only remembers the next due date), so undoing
        // one here is safe — and this is the only place it can be undone.
        $ownSource = $journal->source_type === null
            || ($journal->type === 'recurring' && $journal->source_type === (new RecurringJournal)->getMorphClass())
            // Tankhwa Dein points at the mulazim, who keeps no per-payment state.
            || ($journal->type === 'tankhwa' && $journal->source_type === (new Employee)->getMorphClass())
            // A kharcha changed with "Badlein" points at the kharcha it replaced.
            || ($journal->type === 'expense' && $journal->source_type === (new Journal)->getMorphClass());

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
                ->get(['id', 'code', 'name', 'type', 'control_type'])
                ->map(fn (Account $a) => [
                    'id' => $a->id,
                    'code' => $a->code,
                    'name' => $a->name,
                    'type' => $a->type->value,
                    'control_type' => $a->control_type,
                ]),
            'costCenters' => CostCenter::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            // For lines on the receivable / payable control: which gahak / supplier.
            'customers' => Customer::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'baseCurrency' => $tenant->get()?->base_currency,
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        $companyId = $tenant->id();
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'memo' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.cost_center_id' => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->where('company_id', $companyId)],
            'lines.*.party_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ], [
            'lines.*.account_id.required' => 'Khata chunein.',
            'lines.*.account_id.exists' => 'Yeh khata is kaarobar mein nahi mila.',
            'lines.*.cost_center_id.exists' => 'Yeh cost center is kaarobar mein nahi mila.',
            'lines.min' => 'Voucher mein kam az kam do lines honi chahiye.',
        ]);

        $lines = array_map(fn (array $l) => new LedgerLine(
            accountId: (int) $l['account_id'],
            debit: $l['debit'] ?? 0,
            credit: $l['credit'] ?? 0,
            costCenterId: $l['cost_center_id'] ?? null,
            description: $l['description'] ?? null,
            partyType: $l['party_type'] ?? null,
            partyId: $l['party_id'] ?? null,
        ), $this->withParties($validated['lines']));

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

    /**
     * A line on the receivable (ar) or payable (ap) control must name its gahak /
     * supplier, or the Khata total and the Udhaar list drift apart. Other lines
     * carry no party.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function withParties(array $lines): array
    {
        $controls = Account::query()
            ->whereIn('id', array_map(fn ($l) => (int) $l['account_id'], $lines))
            ->pluck('control_type', 'id');
        $errors = [];

        foreach ($lines as $i => &$line) {
            $control = $controls[(int) $line['account_id']] ?? null;
            $partyId = isset($line['party_id']) ? (int) $line['party_id'] : null;
            $line['party_type'] = null;
            $line['party_id'] = null;

            if (! in_array($control, PostingEngine::PARTY_CONTROLS, true)) {
                continue;
            }
            $class = $control === 'ar' ? Customer::class : Supplier::class;
            $who = $control === 'ar' ? 'gahak' : 'supplier';
            if (! $partyId) {
                $errors["lines.{$i}.party_id"] = "Is khaate ke liye {$who} chunein.";

                continue;
            }
            $party = $class::query()->find($partyId);   // company-scoped
            if (! $party) {
                $errors["lines.{$i}.party_id"] = ucfirst($who).' is kaarobar mein nahi mila.';

                continue;
            }
            $line['party_type'] = $party->getMorphClass();
            $line['party_id'] = $party->id;
        }
        unset($line);

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    public function show(Request $request, Journal $journal): Response
    {
        $journal->load(['lines.account', 'lines.costCenter', 'creator', 'reverses']);
        $reversedBy = Journal::query()->where('reverses_id', $journal->id)->first(['id', 'number']);
        $sourceUrl = DocumentLinks::forJournals(collect([$journal]), $request->user(), lists: false)[$journal->id] ?? null;
        $parties = $this->partyNames($journal, $request->user());

        // A standing Nai Kharcha can also be changed ("Badlein") on its own screen.
        $editUrl = $journal->type === 'expense' && $journal->isPosted() && ! $reversedBy
            && $journal->reverses_id === null && $request->user()?->can('purchase.payment.manage')
            ? "/expenses/{$journal->id}/edit"
            : null;

        return Inertia::render('accounting/journals/show', [
            'can_reverse' => $journal->isPosted() && ! $reversedBy && $this->reversibleHere($journal),
            'source_url' => $sourceUrl,
            'edit_url' => $editUrl,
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
                    'party' => $parties[$l->party_type.'#'.$l->party_id] ?? null,
                    'debit' => (float) $l->base_debit,
                    'credit' => (float) $l->base_credit,
                ]),
            ],
        ]);
    }

    /**
     * Who each Khata line belongs to — "Gahak: Ali Traders", "Supplier: …",
     * "Mulazim: …", "Dihari: …" — keyed "type#id". Only these known kinds are
     * looked up (the type comes from the line), always inside this company.
     *
     * @return array<string, array{kind: string, name: string, url: ?string}>
     */
    private function partyNames(Journal $journal, User $user): array
    {
        // The name always shows; the link to the party's Khata only for logins
        // that may open that statement.
        $kinds = [
            Customer::class => ['Gahak', $user->can('sales.order.manage') ? fn (int $id) => "/sales/customer-ledger/{$id}" : null],
            Supplier::class => ['Supplier', $user->can('purchase.order.manage') ? fn (int $id) => "/purchase/supplier-ledger/{$id}" : null],
            Employee::class => ['Mulazim', null],
            WageWorker::class => ['Dihari', null],
        ];

        $out = [];
        foreach ($journal->lines->whereNotNull('party_id')->groupBy('party_type') as $type => $lines) {
            $class = collect(array_keys($kinds))->first(fn ($c) => (new $c)->getMorphClass() === $type);
            if (! $class) {
                continue;
            }
            [$kind, $url] = $kinds[$class];
            $models = $class::query()->whereIn('id', $lines->pluck('party_id')->unique())->get(['id', 'code', 'name']);
            foreach ($models as $m) {
                $out[$type.'#'.$m->id] = [
                    'kind' => $kind,
                    'name' => trim(($m->code ? $m->code.' — ' : '').$m->name),
                    'url' => $url ? $url((int) $m->id) : null,
                ];
            }
        }

        return $out;
    }

    public function reverse(Request $request, Journal $journal, PostingEngine $engine): RedirectResponse
    {
        if (! $this->reversibleHere($journal)) {
            $fromDocument = isset(DocumentLinks::forJournals(collect([$journal]), $request->user(), lists: false)[$journal->id]);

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
