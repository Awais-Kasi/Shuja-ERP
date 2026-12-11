<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(): Response
    {
        $customers = Customer::query()
            ->orderBy('code')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'legal_name' => $c->legal_name,
                'tax_registration_no' => $c->tax_registration_no,
                'email' => $c->email,
                'phone' => $c->phone,
                'address' => $c->address,
                'payment_terms_days' => $c->payment_terms_days,
                'is_active' => (bool) $c->is_active,
            ]);

        return Inertia::render('sales/customers', ['customers' => $customers]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('customers', 'code')->where('company_id', $tenant->id())],
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'tax_registration_no' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:500'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        Customer::create($validated);

        return back()->with('success', "Naya gahak {$validated['name']} ban gaya.");
    }

    /**
     * "Badlein" — fix a gahak's name, phone, address etc. The code is never
     * changed here: quick screens generate codes, and the default "Cash Walk-in"
     * customer is found by its code 'CASH'.
     */
    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'tax_registration_no' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:500'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'is_active' => ['required', 'boolean'],
        ]);
        $validated['payment_terms_days'] = (int) ($validated['payment_terms_days'] ?? 0);

        if ($customer->code === 'CASH' && ! $validated['is_active']) {
            return back()->withErrors(['is_active' => 'Cash Walk-in gahak band nahi ho sakta — Nai Bikri mein yehi pehle se chuna hota hai.']);
        }

        $customer->update($validated);

        return back()->with('success', "Gahak {$customer->name} ki maloomat save ho gayi.");
    }

    /**
     * Inline create from Quick Sale (name + phone only) — returns JSON so the
     * half-filled sale is never lost. The code is auto-generated.
     */
    public function quickStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
        ]);

        $n = Customer::where('code', 'like', 'C-%')->count() + 1;
        do {
            $code = 'C-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $n++;
        } while (Customer::where('code', $code)->exists());

        $customer = Customer::create([
            'code' => $code,
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
        ]);

        return response()->json([
            'id' => $customer->id,
            'code' => $customer->code,
            'name' => $customer->name,
        ]);
    }
}
