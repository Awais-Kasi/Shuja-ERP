<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the active company for the authenticated user and binds it to the
 * tenant context for the rest of the request. Order: runs after the session
 * is started and before Inertia shares data.
 */
class SetCurrentCompany
{
    public function __construct(protected TenantManager $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            $companyId = $request->session()->get('current_company_id')
                ?? $user->default_company_id
                ?? $user->companies()->value('companies.id');

            $company = $companyId ? Company::find($companyId) : null;

            // Only bind if the user actually belongs to it (or is super admin).
            // A stale choice — a session or default company the user was later
            // removed from — falls back to their default company if that is still
            // theirs, else to the first company they belong to, so a login that is
            // still a member somewhere is never shut out.
            $isMember = fn (?Company $c) => $c && ($user->is_super_admin || $user->belongsToCompany($c->id));
            if (! $isMember($company)) {
                $default = $user->default_company_id ? Company::find($user->default_company_id) : null;
                $company = $isMember($default) ? $default
                    : ($user->is_super_admin ? null : $user->companies()->orderBy('companies.id')->first());
            }

            if ($company) {
                $this->tenant->set($company);
                $request->session()->put('current_company_id', $company->id);
            } else {
                $request->session()->forget('current_company_id');
            }
        }

        return $next($request);
    }
}
