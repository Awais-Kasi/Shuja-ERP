<?php

namespace App\Http\Controllers;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Support\MoneyEntries;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One-screen "Nai Kharcha": the owner picks a friendly category (Kiraya, Bijli,
 * Transport…), an amount and Cash/Bank, and we post the balanced journal behind
 * the scenes — so a non-accountant can record a business expense without ever
 * touching a double-entry voucher. Mirrors Quick Sale/Purchase on the spend side.
 */
class ExpenseController extends Controller
{
    /** Friendly category key + label -> the expense account code it posts to. */
    private const CATEGORIES = [
        ['key' => 'kiraya', 'label' => 'Kiraya (Rent)', 'icon' => 'home', 'code' => '6200'],
        ['key' => 'bijli', 'label' => 'Bijli / Gas / Paani', 'icon' => 'zap', 'code' => '6300'],
        ['key' => 'transport', 'label' => 'Transport / Petrol', 'icon' => 'truck', 'code' => '6400'],
        ['key' => 'mazdoori', 'label' => 'Mazdoori / Labour', 'icon' => 'users', 'code' => '6500'],
        ['key' => 'tankhwa', 'label' => 'Tankhwa (cash)', 'icon' => 'wallet', 'code' => '6100'],
        ['key' => 'bank_charges', 'label' => 'Bank Charges', 'icon' => 'landmark', 'code' => '6700'],
        ['key' => 'factory', 'label' => 'Factory', 'hint' => 'Factory ka chhota mota kharcha', 'icon' => 'factory', 'code' => '6800'],
        ['key' => 'machinery', 'label' => 'Machinery', 'hint' => 'Marammat, parts, tel', 'icon' => 'wrench', 'code' => '6810'],
        ['key' => 'kitchen', 'label' => 'Kitchen', 'hint' => 'Khana, chai, raashan', 'icon' => 'utensils', 'code' => '6820'],
        ['key' => 'deegar', 'label' => 'Deegar (Doosra kharcha)', 'icon' => 'more', 'code' => '6900'],
    ];

    /**
     * Heads the owner adds with "+ Nayi Qism" are plain expense accounts coded
     * 6901–6999 (under Operating Expenses) — they show up as categories here.
     */
    private const HEAD_FIRST = 6901;

    private const HEAD_LAST = 6999;

    /**
     * The built-in categories plus the owner's own heads.
     *
     * @return list<array{key: string, label: string, hint: ?string, icon: string, code: string}>
     */
    private function categories(): array
    {
        $builtIn = array_map(fn (array $c) => $c + ['hint' => null], self::CATEGORIES);

        $own = Account::query()
            ->where('type', 'expense')
            ->where('is_group', false)
            ->where('is_active', true)
            ->whereBetween('code', [(string) self::HEAD_FIRST, (string) self::HEAD_LAST])
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->filter(fn (Account $a) => ctype_digit($a->code) && strlen($a->code) === 4)
            ->map(fn (Account $a) => [
                'key' => 'head-'.$a->id,
                'label' => $a->name,
                'hint' => null,
                'icon' => 'tag',
                'code' => $a->code,
            ])
            ->values()
            ->all();

        return [...$builtIn, ...$own];
    }

    /**
     * "Saare Kharchay" — every Nai Kharcha in a date range (this month by
     * default) with its total, and a "Galti? Wapas karein" on each row.
     */
    public function index(Request $request): Response
    {
        [$from, $to] = MoneyEntries::range($request);
        $labels = collect($this->categories())->pluck('label', 'code');

        $rows = MoneyEntries::page('expense', $from, $to);

        // A kharcha changed with "Badlein" is undone and a corrected one posted
        // in its place (pointing back at it): show which replaced which.
        $journalClass = (new Journal)->getMorphClass();
        $ids = collect($rows->items())->pluck('id');
        $replacedBy = Journal::query()->where('type', 'expense')
            ->where('source_type', $journalClass)->whereIn('source_id', $ids)
            ->pluck('number', 'source_id');
        $replaces = Journal::query()
            ->whereIn('id', collect($rows->items())->pluck('source_id')->filter())
            ->pluck('number', 'id');

        $rows->through(fn (array $r) => $r + [
            'category' => $labels[$r['account_code']] ?? $r['account_name'],
            // The memo is "Category — paid to — note"; show only what the owner typed.
            'detail' => trim(implode(' — ', array_slice(explode(' — ', (string) $r['memo']), 1))) ?: null,
            'replaced_by' => $replacedBy[$r['id']] ?? null,
            'replaces' => $r['source_id'] !== null ? ($replaces[$r['source_id']] ?? null) : null,
        ]);

        return Inertia::render('expense/index', [
            'rows' => $rows,
            'total' => MoneyEntries::total('expense', $from, $to),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /**
     * Undo one Nai Kharcha: the opposite (ulta) voucher puts the money back —
     * dated the kharcha's own day, so that day's hisaab comes out as if the
     * mistake never happened (today, if that month is already band).
     */
    public function reverse(Journal $journal, PostingEngine $engine): RedirectResponse
    {
        if ($journal->type !== 'expense' || $journal->reverses_id !== null) {
            return back()->with('error', 'Yeh kharcha yahan se wapas nahi ho sakta.');
        }

        try {
            $reversal = $engine->reverse($journal, $this->undoDate($journal));
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Kharcha {$journal->number} wapas ho gaya — paisa wapas khate mein aa gaya (ulta voucher {$reversal->number}).");
    }

    public function create(TenantManager $tenant): Response
    {
        return Inertia::render('expense/create', $this->formProps($tenant) + ['editing' => null]);
    }

    public function store(Request $request, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate($this->rules($tenant));
        [$entry, $label, $amount] = $this->entryFor($validated);

        try {
            $engine->post($entry);
        } catch (PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        // Land on Saare Kharchay: the new kharcha sits on top, with "Badlein"
        // and "Wapas" right beside it if anything was typed wrong.
        return $this->listFor($entry->entryDate)
            ->with('success', "Kharcha likh liya — {$label}, Rs ".number_format($amount, 0).'. Galti ho to is ki line par "Badlein" ya "Wapas" dabayein.');
    }

    /**
     * "Badlein": the Nai Kharcha form again, filled in with this kharcha, so
     * the owner fixes the amount, qism, Cash/Bank, tareekh or note.
     */
    public function edit(Journal $journal, TenantManager $tenant): Response|RedirectResponse
    {
        if ($why = $this->notEditable($journal)) {
            return redirect()->route('expense.index')->with('error', $why);
        }

        [$debit, $credit] = $this->sides($journal);
        $category = collect($this->categories())->firstWhere('code', $debit->account?->code);

        // The memo is "Qism — paid to — note" (empty parts left out): peel off
        // the qism and the paid-to name, what is left is the note.
        $memo = (string) $journal->memo;
        $label = $category['label'] ?? (string) $debit->description;
        $rest = $label !== '' && str_starts_with($memo, $label)
            ? ltrim(substr($memo, strlen($label)))
            : implode(' — ', array_slice(explode(' — ', $memo), 1));
        $rest = str_starts_with($rest, '— ') ? substr($rest, strlen('— ')) : $rest;
        $paidTo = (string) $journal->reference;
        if ($paidTo !== '' && str_starts_with($rest, $paidTo)) {
            $rest = ltrim(substr($rest, strlen($paidTo)));
            $rest = str_starts_with($rest, '— ') ? substr($rest, strlen('— ')) : $rest;
        }

        return Inertia::render('expense/create', $this->formProps($tenant) + [
            'editing' => [
                'id' => $journal->id,
                'number' => $journal->number,
                'category' => $category['key'] ?? null,
                'old_category' => $category ? null : $debit->account?->name,
                'amount' => round((float) $debit->base_debit, 2),
                'account_id' => $credit->account_id,
                'expense_date' => $journal->entry_date->toDateString(),
                'paid_to' => $paidTo,
                'note' => trim($rest),
            ],
        ]);
    }

    /**
     * Save a "Badlein": posted vouchers never change, so the old kharcha is
     * undone (on its own day) and the corrected one posted in its place — both
     * or neither. The new voucher points back at the old one.
     */
    public function update(Request $request, Journal $journal, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        if ($why = $this->notEditable($journal)) {
            return redirect()->route('expense.index')->with('error', $why);
        }

        $validated = $request->validate($this->rules($tenant));
        [$entry, $label, $amount] = $this->entryFor($validated, $journal);

        if ($this->unchanged($journal, $entry)) {
            return $this->listFor($entry->entryDate)->with('success', "Kuch tabdeel nahi hua — kharcha {$journal->number} waisa hi hai.");
        }

        try {
            $new = DB::transaction(function () use ($engine, $journal, $entry) {
                $engine->reverse($journal, $this->undoDate($journal));

                return $engine->post($entry);
            });
        } catch (PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return $this->listFor($entry->entryDate)
            ->with('success', "Kharcha badal gaya — {$label}, Rs ".number_format($amount, 0)." (purana {$journal->number} hata kar naya {$new->number}).");
    }

    /**
     * Why this voucher cannot be changed here, or null when it can: only a
     * standing Nai Kharcha (two lines: the kharcha and Cash/Bank).
     */
    private function notEditable(Journal $journal): ?string
    {
        if ($journal->type !== 'expense' || $journal->reverses_id !== null || ! $journal->isPosted()) {
            return 'Yeh kharcha yahan se badla nahi ja sakta.';
        }

        $undone = Journal::query()->where('reverses_id', $journal->id)->value('number');
        if ($undone) {
            return "Kharcha {$journal->number} pehle hi wapas ho chuka hai ({$undone}) — zaroorat ho to naya kharcha likhein.";
        }

        $lines = $journal->lines()->with('account:id,code,name,control_type')->get();
        $debits = $lines->filter(fn (JournalLine $l) => (float) $l->base_debit > 0);
        $credits = $lines->filter(fn (JournalLine $l) => (float) $l->base_credit > 0);
        if ($lines->count() !== 2 || $debits->count() !== 1 || $credits->count() !== 1
            || ! in_array($credits->first()->account?->control_type, ['cash', 'bank'], true)) {
            return "Kharcha {$journal->number} kai hisson ka hai — 'Wapas' karke naya kharcha likhein.";
        }
        $journal->setRelation('lines', $lines);

        return null;
    }

    /**
     * The kharcha line and the Cash/Bank line of a two-line Nai Kharcha.
     *
     * @return array{0: JournalLine, 1: JournalLine}
     */
    private function sides(Journal $journal): array
    {
        $lines = $journal->relationLoaded('lines') ? $journal->lines : $journal->lines()->with('account')->get();

        return [
            $lines->first(fn (JournalLine $l) => (float) $l->base_debit > 0),
            $lines->first(fn (JournalLine $l) => (float) $l->base_credit > 0),
        ];
    }

    /** True when a "Badlein" was saved without changing anything. */
    private function unchanged(Journal $journal, LedgerEntry $entry): bool
    {
        [$debit, $credit] = $this->sides($journal);
        [$newDebit, $newCredit] = $entry->lines;

        return $journal->entry_date->toDateString() === $entry->entryDate
            && (string) $journal->memo === (string) $entry->memo
            && (string) $journal->reference === (string) $entry->reference
            && (int) $debit->account_id === $newDebit->accountId
            && (int) $credit->account_id === $newCredit->accountId
            && round((float) $debit->base_debit, 2) === round((float) $newDebit->debit, 2);
    }

    /**
     * The day an ulta (undo) voucher is dated: the kharcha's own day, so that
     * day's hisaab comes out right — or today when that month is band (locked).
     */
    private function undoDate(Journal $journal): string
    {
        $date = $journal->entry_date->toDateString();
        $locked = AccountingPeriod::query()
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->where('status', 'locked')
            ->exists();

        return $locked ? now()->toDateString() : $date;
    }

    /** Saare Kharchay, opened on the month the kharcha falls in. */
    private function listFor(string $date): RedirectResponse
    {
        $day = Carbon::parse($date);
        if ($day->betweenIncluded(now()->startOfMonth(), now()->endOfDay())) {
            return redirect()->route('expense.index');
        }

        return redirect()->route('expense.index', [
            'from' => $day->copy()->startOfMonth()->toDateString(),
            'to' => max($day->toDateString(), now()->toDateString()),
        ]);
    }

    /**
     * The checks shared by "Nai Kharcha" and "Badlein".
     *
     * @return array<string, mixed>
     */
    private function rules(TenantManager $tenant): array
    {
        return [
            'category' => ['required', Rule::in(array_column($this->categories(), 'key'))],
            'amount' => ['required', 'numeric', 'gt:0'],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
            'expense_date' => ['required', 'date'],
            'paid_to' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * The balanced voucher behind a kharcha: Dr the qism's expense khata, Cr
     * the Cash / Bank it was paid from.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: LedgerEntry, 1: string, 2: float} entry, qism label, amount
     */
    private function entryFor(array $validated, ?Journal $replaces = null): array
    {
        $category = collect($this->categories())->firstWhere('key', $validated['category']);

        // Expense account (6xxx) and the chosen Cash/Bank account — both company-scoped.
        $expenseAccount = Account::where('code', $category['code'])->where('is_group', false)->first();
        if (! $expenseAccount) {
            throw ValidationException::withMessages(['category' => 'Is kharche ka khata nahi mila. Admin se kahein.']);
        }
        $cashBank = Account::whereKey($validated['account_id'])->first();

        $amount = round((float) $validated['amount'], 2);
        $paidTo = trim((string) ($validated['paid_to'] ?? '')) ?: null;
        $note = trim((string) ($validated['note'] ?? '')) ?: null;
        $memo = implode(' — ', array_filter([$category['label'], $paidTo, $note]));

        return [
            new LedgerEntry(
                entryDate: Carbon::parse($validated['expense_date'])->toDateString(),
                type: 'expense',
                memo: $memo,
                reference: $paidTo,
                lines: [
                    LedgerLine::debit($expenseAccount->id, $amount, $category['label']),
                    LedgerLine::credit($cashBank->id, $amount, 'Paid from '.$cashBank->name),
                ],
                source: $replaces,
            ),
            $category['label'],
            $amount,
        ];
    }

    /** @return array<string, mixed> */
    private function formProps(TenantManager $tenant): array
    {
        return [
            'categories' => array_map(
                fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'hint' => $c['hint'], 'icon' => $c['icon']],
                $this->categories(),
            ),
            'accounts' => Account::whereIn('control_type', ['cash', 'bank'])->where('is_group', false)
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'control_type']),
            'today' => now()->toDateString(),
            'baseCurrency' => $tenant->get()->base_currency,
        ];
    }

    /**
     * "+ Nayi Qism" on Nai Kharcha: the owner names a new kind of expense
     * (e.g. "Generator ka diesel") and it becomes an expense account 69xx.
     * JSON, so the half-filled kharcha form is not lost.
     */
    public function headStore(Request $request, TenantManager $tenant): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);
        $name = trim($validated['name']);

        $same = Account::where('type', 'expense')->where('is_group', false)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($same) {
            throw ValidationException::withMessages(['name' => "\"{$same->name}\" pehle se mojood hai."]);
        }

        $used = Account::whereBetween('code', [(string) self::HEAD_FIRST, (string) self::HEAD_LAST])
            ->pluck('code')->all();
        $code = null;
        for ($n = self::HEAD_FIRST; $n <= self::HEAD_LAST; $n++) {
            if (! in_array((string) $n, $used, true)) {
                $code = (string) $n;
                break;
            }
        }
        if ($code === null) {
            throw ValidationException::withMessages(['name' => 'Aur qismein nahi ban saktin — purani band qism dobara chalu karein.']);
        }

        $account = Account::create([
            'company_id' => $tenant->id(),
            'parent_id' => Account::where('code', '6000')->where('is_group', true)->value('id'),
            'code' => $code,
            'name' => $name,
            'type' => 'expense',
            'is_group' => false,
            'is_active' => true,
        ]);

        return response()->json([
            'key' => 'head-'.$account->id,
            'label' => $account->name,
            'hint' => null,
            'icon' => 'tag',
        ]);
    }
}
