<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Ledger\PostingException;
use App\Models\Account;
use App\Models\WageEntry;
use App\Models\WagePayment;
use App\Models\WageWorker;
use App\Payroll\WageException;
use App\Payroll\WageService;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WageController extends Controller
{
    public function index(): Response
    {
        $workers = WageWorker::query()
            ->withSum(['entries as earned' => fn ($q) => $q->whereNull('reversed_at')], 'amount')
            ->withSum(['payments as paid' => fn ($q) => $q->whereNull('reversed_at')], 'amount')
            ->orderBy('code')
            ->get()
            ->map(fn (WageWorker $w) => [
                'id' => $w->id,
                'code' => $w->code,
                'name' => $w->name,
                'phone' => $w->phone,
                'rate_per_kg' => $w->rate_per_kg !== null ? (float) $w->rate_per_kg : null,
                'is_active' => $w->is_active,
                'balance' => round((float) $w->earned - (float) $w->paid, 2),
            ]);

        return Inertia::render('hr/wages/index', [
            'workers' => $workers,
            'totalOwed' => round($workers->sum('balance'), 2),
        ]);
    }

    public function storeWorker(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('wage_workers', 'code')->where('company_id', $tenant->id())],
            'name' => ['required', 'string', 'max:255'],
            'cnic' => ['nullable', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
            'rate_per_kg' => ['nullable', 'numeric', 'gte:0'],
        ], [
            'code.unique' => 'Yeh code pehle se kisi mazdoor ka hai.',
            'rate_per_kg.*' => 'Rate number mein likhein (zero ya zyada).',
        ]);

        WageWorker::create($validated);

        return back()->with('success', "Mazdoor {$validated['name']} shamil ho gaya.");
    }

    /**
     * "Badlein" — fix a mazdoor's name, phone, CNIC or default rate. The code
     * never changes, and work already recorded keeps the rate it was saved with.
     */
    public function updateWorker(Request $request, WageWorker $worker): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'cnic' => ['nullable', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
            'rate_per_kg' => ['nullable', 'numeric', 'gte:0'],
            'is_active' => ['required', 'boolean'],
        ]);

        $worker->update($validated);

        return back()->with('success', "Mazdoor {$worker->name} ki maloomat save ho gayi.");
    }

    public function show(WageWorker $worker): Response
    {
        $worker->load(['entries.reversalJournal:id,number', 'payments.reversalJournal:id,number']);

        // Merge work + payments into one chronological wallet ledger with a running
        // balance. A row undone with "Galti? Wapas karein" stays visible (struck
        // through) but no longer counts.
        $items = collect();
        foreach ($worker->entries as $e) {
            $items->push([
                'id' => $e->id,
                'date' => $e->entry_date->toDateString(),
                'ts' => (string) $e->created_at,
                'number' => $e->number,
                'type' => 'work',
                'detail' => ($e->description ?: 'Kaam').' — '.rtrim(rtrim(number_format((float) $e->quantity, 2), '0'), '.').' × '.rtrim(rtrim(number_format((float) $e->rate, 2), '0'), '.'),
                'earned' => (float) $e->amount,
                'paid' => 0.0,
                'reversed_by' => $e->isReversed() ? ($e->reversalJournal?->number ?? '—') : null,
            ]);
        }
        foreach ($worker->payments as $p) {
            $items->push([
                'id' => $p->id,
                'date' => $p->payment_date->toDateString(),
                'ts' => (string) $p->created_at,
                'number' => $p->number,
                'type' => 'payment',
                'detail' => $p->reference ?: 'Paisa diya',
                'earned' => 0.0,
                'paid' => (float) $p->amount,
                'reversed_by' => $p->isReversed() ? ($p->reversalJournal?->number ?? '—') : null,
            ]);
        }

        $balance = 0.0;
        $rows = $items->sortBy([['date', 'asc'], ['ts', 'asc']])->values()->map(function ($r) use (&$balance) {
            if ($r['reversed_by'] === null) {
                $balance = round($balance + $r['earned'] - $r['paid'], 2);
            }

            return [
                'id' => $r['id'],
                'date' => $r['date'],
                'number' => $r['number'],
                'type' => $r['type'],
                'detail' => $r['detail'],
                'earned' => $r['earned'],
                'paid' => $r['paid'],
                'balance' => $balance,
                'reversed_by' => $r['reversed_by'],
            ];
        });

        return Inertia::render('hr/wages/show', [
            'worker' => [
                'id' => $worker->id,
                'code' => $worker->code,
                'name' => $worker->name,
                'phone' => $worker->phone,
                'cnic' => $worker->cnic,
                'rate_per_kg' => $worker->rate_per_kg !== null ? (float) $worker->rate_per_kg : null,
                'is_active' => (bool) $worker->is_active,
            ],
            'rows' => $rows,
            'totalEarned' => round((float) $worker->entries->filter(fn ($e) => ! $e->isReversed())->sum('amount'), 2),
            'totalPaid' => round((float) $worker->payments->filter(fn ($p) => ! $p->isReversed())->sum('amount'), 2),
            'balance' => $balance,
            'today' => now()->toDateString(),
            'accounts' => Account::whereIn('control_type', ['cash', 'bank'])->where('is_active', true)
                ->where('is_group', false)->orderBy('code')->get(['id', 'code', 'name', 'control_type']),
        ]);
    }

    public function recordWork(Request $request, WageWorker $worker, WageService $service): RedirectResponse
    {
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'rate' => ['required', 'numeric', 'gte:0'],
            'description' => ['nullable', 'string', 'max:255'],
        ], [
            'entry_date.*' => 'Tareekh likhein.',
            'quantity.*' => 'Kitna kaam hua (KG) — zero se zyada likhein.',
            'rate.*' => 'Rate likhein (zero ya zyada).',
        ]);

        try {
            $service->recordWork($worker, $validated);
        } catch (WageException|PostingException $e) {
            return back()->withErrors(['work' => $e->getMessage()]);
        }

        return back()->with('success', 'Kaam likh liya — raqam mazdoor ke hisaab mein jur gayi.');
    }

    /** "Galti? Wapas karein" on a work row. */
    public function reverseEntry(WageWorker $worker, WageEntry $entry, WageService $service): RedirectResponse
    {
        abort_unless((int) $entry->wage_worker_id === (int) $worker->id, 404);

        try {
            $service->reverseEntry($entry);
        } catch (WageException|PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Kaam {$entry->number} wapas ho gaya — raqam mazdoor ke hisaab se nikal gayi.");
    }

    /** "Galti? Wapas karein" on a payment row. */
    public function reversePayment(WageWorker $worker, WagePayment $payment, WageService $service): RedirectResponse
    {
        abort_unless((int) $payment->wage_worker_id === (int) $worker->id, 404);

        try {
            $service->reversePayment($payment);
        } catch (WageException|PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Adaigi {$payment->number} wapas ho gayi — paisa wapas khate mein aa gaya, mazdoor ka baqi barh gaya.");
    }

    public function pay(Request $request, WageWorker $worker, WageService $service, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())
                ->whereIn('control_type', ['cash', 'bank'])->where(fn ($q) => $q->where('is_group', false)->where('is_active', true))],
            'reference' => ['nullable', 'string', 'max:255'],
        ], [
            'payment_date.*' => 'Tareekh likhein.',
            'amount.*' => 'Raqam zero se zyada likhein.',
            'account_id.*' => 'Cash ya Bank chunein — kahan se paisa diya.',
        ]);

        $owed = $worker->walletBalance();

        try {
            $service->pay($worker, $validated);
        } catch (WageException|PostingException $e) {
            return back()->withErrors(['pay' => $e->getMessage()]);
        }

        // Paying more than is owed is allowed — the extra is an advance (peshgi)
        // that the next work entries use up. Say so, so it is never a surprise.
        $extra = round((float) $validated['amount'] - max(0.0, $owed), 2);
        if ($extra > 0.004) {
            return back()->with('success', 'Paisa de diya — Rs '.number_format($extra, 0).' peshgi (advance) mein gaya; agle kaam se kat jayega.');
        }

        return back()->with('success', 'Paisa de diya — mazdoor ka baqi kam ho gaya.');
    }
}
