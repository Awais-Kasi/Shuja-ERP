<?php

namespace App\Http\Controllers\Banking;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Bank aur Cash Khate" — the owner's own bank accounts (HBL, Meezan…) and cash
 * boxes, without touching the chart of accounts. Each one is a plain cash/bank
 * ledger account, so every screen that asks "Cash ya Bank?" can then ask
 * "kaunsa bank account?" and the ledger, day-book and bank reconciliation keep
 * working unchanged.
 *
 * New bank accounts are coded 1102NN next to the standard "1102 Bank Accounts"
 * (cash boxes 1101NN next to "1101 Cash in Hand"), under the same parent.
 */
class MoneyAccountController extends Controller
{
    /** The standard account each kind sits next to. */
    private const BASE_CODE = ['cash' => '1101', 'bank' => '1102'];

    /**
     * What each cash / bank khata holds now (posted vouchers), by account id.
     *
     * @return Collection<int, float|string>
     */
    public static function balances(): Collection
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.status', 'posted')
            ->whereIn('a.control_type', ['cash', 'bank'])
            ->where('a.company_id', app(TenantManager::class)->id())
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, SUM(l.base_debit - l.base_credit) as balance')
            ->pluck('balance', 'account_id');
    }

    public function index(): Response
    {
        $balances = self::balances();

        $accounts = Account::query()
            ->whereIn('control_type', ['cash', 'bank'])
            ->where('is_group', false)
            ->orderByRaw("CASE WHEN control_type = 'cash' THEN 0 ELSE 1 END")
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'control_type', 'description', 'is_active'])
            ->map(fn (Account $a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'kind' => $a->control_type,
                'account_no' => $a->description,
                'is_active' => (bool) $a->is_active,
                'balance' => round((float) ($balances[$a->id] ?? 0), 2),
            ]);

        return Inertia::render('bank-accounts/index', [
            'accounts' => $accounts,
            'totals' => [
                'cash' => round($accounts->where('kind', 'cash')->sum('balance'), 2),
                'bank' => round($accounts->where('kind', 'bank')->sum('balance'), 2),
            ],
        ]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $account = $this->create($this->validated($request), $tenant);

        return back()->with('success', "\"{$account->name}\" ban gaya — ab har jagah \"Cash ya Bank\" mein chuna ja sakta hai.");
    }

    /** The same, as JSON, for the "+ Naya bank account" button inside a half-filled form. */
    public function quickStore(Request $request, TenantManager $tenant): JsonResponse
    {
        $account = $this->create($this->validated($request), $tenant);

        return response()->json([
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'control_type' => $account->control_type,
        ]);
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        abort_unless(in_array($account->control_type, ['cash', 'bank'], true) && ! $account->is_group, 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'account_no' => ['nullable', 'string', 'max:60'],
            'is_active' => ['boolean'],
        ]);

        $active = $validated['is_active'] ?? true;

        if (! $active && $account->is_active) {
            $balance = round((float) DB::table('journal_lines as l')
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->where('j.status', 'posted')
                ->where('l.account_id', $account->id)
                ->sum(DB::raw('l.base_debit - l.base_credit')), 2);

            if (abs($balance) >= 0.005) {
                throw ValidationException::withMessages([
                    'is_active' => 'Is khate mein abhi Rs '.number_format($balance, 2).' hain — band karne se pehle paisa doosre khate mein dalein.',
                ]);
            }

            $othersOfKind = Account::where('control_type', $account->control_type)
                ->where('is_group', false)->where('is_active', true)
                ->whereKeyNot($account->id)->exists();

            if ($account->control_type === 'cash' && ! $othersOfKind) {
                throw ValidationException::withMessages([
                    'is_active' => 'Kam az kam ek Cash khata chalu rehna zaroori hai.',
                ]);
            }
        }

        $account->update([
            'name' => trim($validated['name']),
            'description' => ($validated['account_no'] ?? null) ?: null,
            'is_active' => $active,
        ]);

        return back()->with('success', "\"{$account->name}\" save ho gaya.");
    }

    /**
     * @return array{kind: string, name: string, account_no: ?string}
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'kind' => ['nullable', Rule::in(['cash', 'bank'])],
            'name' => ['required', 'string', 'max:120'],
            'account_no' => ['nullable', 'string', 'max:60'],
        ]);

        return [
            'kind' => $validated['kind'] ?? 'bank',
            'name' => trim($validated['name']),
            'account_no' => isset($validated['account_no']) ? trim($validated['account_no']) : null,
        ];
    }

    /** @param array{kind: string, name: string, account_no: ?string} $data */
    private function create(array $data, TenantManager $tenant): Account
    {
        $same = Account::whereIn('control_type', ['cash', 'bank'])
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
            ->first();
        if ($same) {
            throw ValidationException::withMessages(['name' => "\"{$same->name}\" naam ka khata pehle se mojood hai."]);
        }

        $base = self::BASE_CODE[$data['kind']];
        $sibling = Account::where('code', $base)->first();
        $parentId = $sibling?->parent_id ?? Account::where('code', '1100')->value('id');

        $used = Account::where('code', 'like', $base.'__')->pluck('code')->all();
        $code = null;
        for ($n = 1; $n <= 99; $n++) {
            $candidate = $base.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            if (! in_array($candidate, $used, true)) {
                $code = $candidate;
                break;
            }
        }
        if ($code === null) {
            throw ValidationException::withMessages(['name' => 'Is qism ke aur khate nahi ban sakte.']);
        }

        return Account::create([
            'company_id' => $tenant->id(),
            'parent_id' => $parentId,
            'code' => $code,
            'name' => $data['name'],
            'type' => 'asset',
            'is_group' => false,
            'control_type' => $data['kind'],
            'description' => $data['account_no'] ?: null,
            'is_active' => true,
        ]);
    }
}
