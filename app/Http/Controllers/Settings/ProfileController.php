<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /** A login holding both of these can run a company's logins and roles. */
    private const ADMIN_ABILITIES = ['user.manage', 'role.manage'];

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return to_route('profile.edit')->with('success', 'Aap ki maloomat save ho gayi.');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        // The last login able to run a company's logins and roles must not vanish:
        // the business would be left with nobody who can manage it.
        if ($company = $this->companyLeftWithoutAdmin($user)) {
            return back()->withErrors([
                'password' => "Aap \"{$company}\" ke akelay admin hain — pehle kisi aur ko admin banayein, phir apna login khatam karein.",
            ]);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /** Name of a company in which $user is the only login holding user.manage + role.manage. */
    private function companyLeftWithoutAdmin(User $user): ?string
    {
        foreach ($user->companies()->get() as $company) {
            $mine = $user->permissionNamesIn($company->id);
            if (array_diff(self::ADMIN_ABILITIES, $mine) !== []) {
                continue; // not an admin there — leaving changes nothing
            }

            $otherAdmin = DB::table('company_user')
                ->join('users', 'users.id', '=', 'company_user.user_id')
                ->where('company_user.company_id', $company->id)
                ->where('company_user.user_id', '!=', $user->id)
                ->where(fn ($q) => $q->where('users.is_super_admin', true)
                    ->orWhereIn('company_user.role_id', fn ($r) => $r->from('permission_role')
                        ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                        ->whereIn('permissions.name', self::ADMIN_ABILITIES)
                        ->groupBy('permission_role.role_id')
                        ->havingRaw('COUNT(DISTINCT permissions.name) = ?', [count(self::ADMIN_ABILITIES)])
                        ->select('permission_role.role_id')))
                ->exists();

            if (! $otherAdmin) {
                return $company->name;
            }
        }

        return null;
    }
}
