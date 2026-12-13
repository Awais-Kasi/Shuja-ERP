<?php

namespace App\Http\Controllers\Banking;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerLine;
use App\Ledger\PostingEngine;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\Journal;
use App\Support\MoneyEntries;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Paisa ek khate se doosre mein" — cash deposited in the bank, cash drawn from
 * the bank, or money moved from one bank account to another. One plain voucher
 * (type 'transfer'): Dr the khata the money went into, Cr the one it left. It is
 * neither income nor kharcha, and Aaj ka Hisaab does not count it as cash in or
 * out (JournalFilters::withoutInternalMoves). Undo = the usual ulta voucher.
 */
class MoneyTransferController extends Controller
{
    /** The entry screen: from, to, amount — with what each khata holds now. */
    public function create(TenantManager $tenant): Response
    {
        $balances = MoneyAccountController::balances();

        return Inertia::render('transfer/create', [
            'accounts' => Account::query()
                ->whereIn('control_type', ['cash', 'bank'])
                ->where('is_group', false)->where('is_active', true)
                ->orderByRaw("CASE WHEN control_type = 'cash' THEN 0 ELSE 1 END")->orderBy('code')
                ->get(['id', 'code', 'name', 'control_type'])
                ->map(fn (Account $a) => [
                    'id' => $a->id,
                    'code' => $a->code,
                    'name' => $a->name,
                    'control_type' => $a->control_type,
                    'balance' => round((float) ($balances[$a->id] ?? 0), 2),
                ]),
            'today' => now()->toDateString(),
            'baseCurrency' => $tenant->get()?->base_currency ?? 'PKR',
        ]);
    }

    /** "Pichhli entries" — every transfer in the range, with "Wapas". */
    public function index(Request $request): Response
    {
        [$from, $to] = MoneyEntries::range($request);

        return Inertia::render('transfer/index', [
            'rows' => MoneyEntries::page('transfer', $from, $to),
            'total' => MoneyEntries::total('transfer', $from, $to),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function store(Request $request, PostingEngine $engine, TenantManager $tenant): RedirectResponse
    {
        $moneyAccount = fn () => Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
            ->whereIn('control_type', ['cash', 'bank'])
            ->where(fn ($q) => $q->where('is_group', false)->where('is_active', true));

        $validated = $request->validate([
            'from_account_id' => ['required', 'integer', $moneyAccount()],
            'to_account_id' => ['required', 'integer', 'different:from_account_id', $moneyAccount()],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'transfer_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'to_account_id.different' => 'Jahan se nikla aur jahan gaya, dono alag khate hone chahiye.',
        ], [
            'from_account_id' => 'Kahan se',
            'to_account_id' => 'Kahan mein',
            'amount' => 'Raqam',
            'transfer_date' => 'Tareekh',
        ]);

        $from = Account::findOrFail($validated['from_account_id']);
        $to = Account::findOrFail($validated['to_account_id']);
        $amount = round((float) $validated['amount'], 2);
        $what = self::describe($from, $to);
        $note = trim((string) ($validated['note'] ?? ''));

        try {
            $journal = $engine->post(new LedgerEntry(
                entryDate: $validated['transfer_date'],
                type: 'transfer',
                memo: $note !== '' ? "{$what} — {$note}" : $what,
                lines: [
                    LedgerLine::debit($to->id, $amount, "{$from->name} se aaya"),
                    LedgerLine::credit($from->id, $amount, "{$to->name} mein gaya"),
                ],
            ));
        } catch (PostingException $e) {
            return back()->withErrors(['posting' => $e->getMessage()])->withInput();
        }

        return back()->with('success', "{$what} — Rs ".number_format($amount, 0)." likh liya ({$journal->number}).");
    }

    public function reverse(Journal $journal, PostingEngine $engine): RedirectResponse
    {
        if ($journal->type !== 'transfer' || $journal->reverses_id !== null) {
            return back()->with('error', 'Yeh entry yahan se wapas nahi ho sakti.');
        }

        try {
            $reversal = $engine->reverse($journal);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "{$journal->number} wapas ho gaya — paisa pehle wale khate mein laut aaya (ulta voucher {$reversal->number}).");
    }

    /** "Cash bank mein jama", "Bank se cash nikala", "HBL se Meezan mein". */
    private static function describe(Account $from, Account $to): string
    {
        return match (true) {
            $from->control_type === 'cash' && $to->control_type === 'bank' => "Cash {$to->name} mein jama",
            $from->control_type === 'bank' && $to->control_type === 'cash' => "{$from->name} se cash nikala",
            default => "{$from->name} se {$to->name} mein",
        };
    }
}
