<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(TenantManager $tenant): Response
    {
        $companyId = $tenant->id();
        $roles = Role::orderBy('name')->get(['id', 'name']);
        $roleNames = $roles->pluck('name', 'id');

        $users = User::whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))
            ->with(['companies' => fn ($q) => $q->where('companies.id', $companyId)])
            ->orderBy('name')->get()
            ->map(function (User $u) use ($roleNames) {
                $roleId = $u->companies->first()?->pivot?->role_id;

                return [
                    'id' => $u->id, 'name' => $u->name, 'email' => $u->email,
                    'role_id' => $roleId, 'role' => $roleId ? ($roleNames[$roleId] ?? '—') : '—',
                    'is_super_admin' => (bool) $u->is_super_admin,
                    'verified' => $u->email_verified_at !== null,
                ];
            });

        return Inertia::render('admin/users/index', ['users' => $users, 'roles' => $roles]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', Password::defaults()],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('company_id', $tenant->id())],
        ]);

        $user = User::create([
            'name' => $validated['name'], 'email' => $validated['email'],
            'password' => $validated['password'], 'default_company_id' => $tenant->id(),
            'email_verified_at' => now(),
        ]);
        $user->companies()->syncWithoutDetaching([$tenant->id() => ['role_id' => $validated['role_id'], 'is_default' => true]]);

        return back()->with('success', "Naya login {$user->name} ban gaya.");
    }

    public function update(Request $request, User $user, TenantManager $tenant): RedirectResponse
    {
        $this->assertMember($user, $tenant);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('company_id', $tenant->id())],
        ]);

        $user->update(['name' => $validated['name'], 'email' => $validated['email']]);
        $user->companies()->updateExistingPivot($tenant->id(), ['role_id' => $validated['role_id']]);

        return back()->with('success', 'Login ki maloomat save ho gayi.');
    }

    public function resetPassword(Request $request, User $user, TenantManager $tenant): RedirectResponse
    {
        $this->assertMember($user, $tenant);
        $validated = $request->validate(['password' => ['required', Password::defaults()]]);
        $user->update(['password' => $validated['password']]);

        return back()->with('success', 'Naya password lag gaya.');
    }

    public function destroy(User $user, TenantManager $tenant): RedirectResponse
    {
        $this->assertMember($user, $tenant);
        if ($user->id === Auth::id()) {
            return back()->withErrors(['user' => 'Aap apna login khud kaarobar se nahi hata sakte.']);
        }
        $user->companies()->detach($tenant->id());

        // Don't leave them pointing at a company they no longer belong to: move
        // their default to another company they're still in (or none).
        if ((int) $user->default_company_id === (int) $tenant->id()) {
            $user->forceFill(['default_company_id' => $user->companies()->orderBy('companies.id')->value('companies.id')])->save();
        }

        return back()->with('success', 'Login kaarobar se hata diya.');
    }

    private function assertMember(User $user, TenantManager $tenant): void
    {
        abort_unless($user->belongsToCompany($tenant->id()), 404);
    }
}
