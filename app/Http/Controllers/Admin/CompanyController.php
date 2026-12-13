<?php

namespace App\Http\Controllers\Admin;

use App\Companies\CompanyProvisioner;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Currency;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CompanyController extends Controller
{
    public function index(): Response
    {
        $user = Auth::user();
        $query = $user->is_super_admin ? Company::query() : Company::whereIn('id', $user->companies()->pluck('companies.id'));

        $companies = $query->orderBy('name')->get()->map(fn (Company $c) => [
            'id' => $c->id, 'name' => $c->name, 'legal_name' => $c->legal_name, 'code' => $c->code,
            'base_currency' => $c->base_currency, 'country' => $c->country, 'timezone' => $c->timezone,
            'fiscal_start_month' => $c->fiscal_start_month, 'tax_registration_no' => $c->tax_registration_no,
            'address' => $c->address, 'is_active' => (bool) $c->is_active,
        ]);

        return Inertia::render('admin/companies/index', [
            'companies' => $companies,
            'currencies' => Currency::where('is_active', true)->orderBy('code')->pluck('code'),
        ]);
    }

    public function store(Request $request, CompanyProvisioner $provisioner): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:20', Rule::unique('companies', 'code')],
            'base_currency' => ['required', 'string', 'size:3', Rule::exists('currencies', 'code')],
            'country' => ['nullable', 'string', 'max:2'],
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all'],
            'fiscal_start_month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $company = $provisioner->provision($validated, Auth::user());

        return back()->with('success', "Naya kaarobar {$company->name} ban gaya — khate, saal aur ikaiyan tayyar hain.");
    }

    public function update(Request $request, Company $company): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user->is_super_admin || $user->belongsToCompany($company->id), 404);
        // The right to edit a company is checked in THAT company — being an owner
        // somewhere else does not let a mere viewer here rename or switch it off.
        abort_unless($user->hasPermissionIn($company->id, 'company.manage'), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:2'],
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all'],
            'tax_registration_no' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ]);

        // Switching off ("Band") a company stops all work in it. Never let someone
        // switch off the last chaalu company they can get into — they could not
        // log in afterwards to switch it back on.
        if ($request->has('is_active') && ! $request->boolean('is_active') && $company->is_active && ! $user->is_super_admin) {
            $otherActive = $user->companies()->where('companies.id', '!=', $company->id)->where('companies.is_active', true)->exists();
            if (! $otherActive) {
                return back()->withErrors(['is_active' => 'Yeh aap ka akela chaalu kaarobar hai — band karne ke baad aap login nahi kar sakenge.']);
            }
        }

        // An empty time-zone box keeps the current one (the column cannot be empty).
        if (array_key_exists('timezone', $validated) && $validated['timezone'] === null) {
            unset($validated['timezone']);
        }

        $company->update($validated);

        return back()->with('success', 'Kaarobar ki maloomat save ho gayi.');
    }
}
