<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every business screen needs an active company. Without one the company
 * scope is inert, so a login that belongs to no company (and is not a super
 * admin) must never reach these routes: it is signed out with a plain
 * message instead of seeing or searching another company's records.
 *
 * Runs after SetCurrentCompany (see the priority list in bootstrap/app.php).
 */
class EnsureCompanyBound
{
    public function __construct(protected TenantManager $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->is_super_admin && ! $this->tenant->has()) {
            // Tell the two cases apart: a login with no kaarobar at all, and one
            // whose every kaarobar has been switched off.
            $allSwitchedOff = $user->companies()->exists();
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = $allSwitchedOff
                ? 'Aap ka kaarobar abhi band (switch off) hai. Admin se chalu karwaein.'
                : 'Aap ka login kisi kaarobar se nahi jura. Admin se rabta karein.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            return redirect()->route('login')->with('status', $message);
        }

        return $next($request);
    }
}
