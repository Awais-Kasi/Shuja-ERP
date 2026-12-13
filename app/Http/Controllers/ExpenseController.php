<?php

namespace App\Http\Controllers;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\Journal;
use App\Support\MoneyEntries;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        $rows = MoneyEntries::page('expense', $from, $to)->through(fn (array $r) => $r + [
            'category' => $labels[$r['account_code']] ?? $r['account_name'],
            // The memo is "Category — paid to — note"; show only what the owner typed.
            'detail' => trim(implode(' — ', array_slice(explode(' — ', (string) $r['memo']), 1))) ?: null,
        ]);

        return Inertia::render('expense/index', [
            'rows' => $rows,
            'total' => MoneyEntries::total('expense', $from, $to),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** Undo one Nai Kharcha: the opposite (ulta) voucher puts the money back. */
    public function reverse(Journal $journal, PostingEngine $engine): RedirectResponse
    {
        if ($journal->type !== 'expense' || $journal->reverses_id !== null) {
            return back()->with('error', 'Yeh kharcha yahan se wapas nahi ho sakta.');
        }

        try {
            $reversal = $engine->reverse($journal);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Kharcha {$journal->number} wapas ho gaya — paisa wapas khate mein aa gaya (ulta voucher {$reversal->number}).");
    }

    public function create(TenantManager $tenant): Response
    {
        return Inertia::render('expense/create', [
            'categories' => array_map(
                fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'hint' => $c['hint'], 'icon' => $c['icon']],
                $this->categories(),
            ),
            'accounts' => Account::whereIn('control_type', ['cash', 'bank'])->where('is_group', false)
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'control_type']),
            'today' => now()->toDateString(),
            'baseCurrency' => $tenant->get()->base_currency,
        ]);
    }

    public function store(Request $request, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'category' => ['required', Rule::in(array_column($this->categories(), 'key'))],
            'amount' => ['required', 'numeric', 'gt:0'],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
            'expense_date' => ['required', 'date'],
            'paid_to' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $category = collect($this->categories())->firstWhere('key', $validated['category']);

        // Expense account (6xxx) and the chosen Cash/Bank account — both company-scoped.
        $expenseAccount = Account::where('code', $category['code'])->where('is_group', false)->first();
        if (! $expenseAccount) {
            return back()->withErrors(['category' => 'Is kharche ka khata nahi mila. Admin se kahein.'])->withInput();
        }
        $cashBank = Account::whereKey($validated['account_id'])->first();

        $amount = round((float) $validated['amount'], 2);
        $parts = array_filter([
            $category['label'],
            $validated['paid_to'] ?? null,
            $validated['note'] ?? null,
        ]);
        $memo = implode(' — ', $parts);

        try {
            $engine->post(new LedgerEntry(
                entryDate: $validated['expense_date'],
                type: 'expense',
                memo: $memo,
                reference: $validated['paid_to'] ?? null,
                lines: [
                    LedgerLine::debit($expenseAccount->id, $amount, $category['label']),
                    LedgerLine::credit($cashBank->id, $amount, 'Paid from '.$cashBank->name),
                ],
            ));
        } catch (PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        // Show it in Aaj ka Hisaab when the user may open that; otherwise stay
        // here (a 403 page would eat the toast and invite a second entry).
        return redirect()->route($request->user()?->can('accounting.report.view') ? 'day-book' : 'expense.create')
            ->with('success', "Kharcha likh liya — {$category['label']}, Rs ".number_format($amount, 0).'.');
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
