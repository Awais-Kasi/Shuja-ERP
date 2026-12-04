<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SupplierController extends Controller
{
    public function index(): Response
    {
        $suppliers = Supplier::query()
            ->orderBy('code')
            ->get()
            ->map(fn (Supplier $s) => [
                'id' => $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'tax_registration_no' => $s->tax_registration_no,
                'phone' => $s->phone,
                'payment_terms_days' => $s->payment_terms_days,
                'is_active' => $s->is_active,
            ]);

        return Inertia::render('purchase/suppliers', ['suppliers' => $suppliers]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('suppliers', 'code')->where('company_id', $tenant->id())],
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'tax_registration_no' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:500'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        Supplier::create($validated);

        return back()->with('success', "Supplier {$validated['code']} created.");
    }

    /**
     * Inline create from Quick Purchase (name + phone only) — returns JSON so the
     * half-filled purchase is never lost. The code is auto-generated.
     */
    public function quickStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
        ]);

        $n = Supplier::where('code', 'like', 'S-%')->count() + 1;
        do {
            $code = 'S-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $n++;
        } while (Supplier::where('code', $code)->exists());

        $supplier = Supplier::create([
            'code' => $code,
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
        ]);

        return response()->json([
            'id' => $supplier->id,
            'code' => $supplier->code,
            'name' => $supplier->name,
        ]);
    }
}
