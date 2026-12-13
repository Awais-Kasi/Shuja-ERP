<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CompanyController extends Controller
{
    /**
     * Switch the active company for the current session.
     */
    public function switch(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'company_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $companyId = (int) $validated['company_id'];

        if ($user->is_super_admin || $user->belongsToCompany($companyId)) {
            // A switched-off kaarobar cannot be opened — saying "badal gaya" and
            // then silently landing somewhere else would only confuse.
            $company = Company::query()->find($companyId);
            if (! $company) {
                return back()->with('error', 'Yeh kaarobar nahi mila.');
            }
            if (! $company->is_active) {
                return back()->with('error', "Kaarobar \"{$company->name}\" band (switch off) hai — pehle Admin se chalu karwaein.");
            }

            $request->session()->put('current_company_id', $companyId);

            return back()->with('success', 'Kaarobar badal gaya.');
        }

        return back()->with('error', 'Aap is kaarobar mein shamil nahi hain.');
    }
}
