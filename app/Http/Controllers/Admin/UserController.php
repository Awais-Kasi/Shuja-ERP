<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Login wale" — the logins of the active company. Guard rails:
 *  - nobody hands out (or touches a login holding) more rights than they have;
 *  - a super admin's login, and the name / email / password of a login that is
 *    also in another company, are changed only by someone who manages that too;
 *  - nobody changes their own role, and the company always keeps an admin;
 *  - every change is written to the audit log.
 */
class UserController extends Controller
{
    /** A login holding both of these can run the company's logins and roles. */
    private const ADMIN_ABILITIES = ['user.manage', 'role.manage'];

    /** Admin rights — someone holding one of these the actor lacks outranks them. */
    private const POWER_ABILITIES = ['user.manage', 'role.manage', 'company.manage', 'settings.manage'];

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

        return Inertia::render('admin/users/index', ['users' => $users, 'roles' => $roles, 'me' => Auth::id()]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', Password::defaults()],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('company_id', $tenant->id())],
        ], [
            'role_id.required' => 'Role chunein.',
        ]);

        if ($why = $this->roleRefusal($request->user(), (int) $validated['role_id'], $tenant->id())) {
            return back()->withErrors(['role_id' => $why])->withInput();
        }

        $user = User::create([
            'name' => $validated['name'], 'email' => $validated['email'],
            'password' => $validated['password'], 'default_company_id' => $tenant->id(),
        ]);
        // Made by the admin, so already trusted (never mass-assigned).
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->companies()->syncWithoutDetaching([$tenant->id() => ['role_id' => $validated['role_id'], 'is_default' => true]]);

        $this->audit('created', $user, null, [
            'name' => $user->name, 'email' => $user->email, 'role' => $this->roleName((int) $validated['role_id']),
        ]);

        return back()->with('success', "Naya login {$user->name} ban gaya.");
    }

    public function update(Request $request, User $user, TenantManager $tenant): RedirectResponse
    {
        $this->assertMember($user, $tenant);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('company_id', $tenant->id())],
        ], [
            'role_id.required' => 'Role chunein.',
        ]);

        $actor = $request->user();
        $companyId = $tenant->id();
        $credentialsChange = $validated['name'] !== $user->name || $validated['email'] !== $user->email;

        if ($why = $this->refusal($actor, $user, $companyId, $credentialsChange)) {
            return back()->withErrors(['user' => $why]);
        }

        $oldRoleId = $this->roleIdIn($user, $companyId);
        $newRoleId = (int) $validated['role_id'];
        if ($newRoleId !== $oldRoleId) {
            if ($user->id === $actor->id && ! $actor->is_super_admin) {
                return back()->withErrors(['role_id' => 'Apna role khud nahi badal sakte — kisi doosre admin se badlwayein.']);
            }
            if ($why = $this->roleRefusal($actor, $newRoleId, $companyId)) {
                return back()->withErrors(['role_id' => $why]);
            }
            if (! $this->adminRemains($companyId, $user->id, $newRoleId)) {
                return back()->withErrors(['role_id' => 'Is ke baad kaarobar mein koi admin (login aur role sambhalne wala) nahi bachega. Pehle kisi aur ko admin banayein.']);
            }
        }

        $old = ['name' => $user->name, 'email' => $user->email, 'role' => $this->roleName($oldRoleId)];
        $user->update(['name' => $validated['name'], 'email' => $validated['email']]);
        $user->companies()->updateExistingPivot($companyId, ['role_id' => $newRoleId]);
        $new = ['name' => $user->name, 'email' => $user->email, 'role' => $this->roleName($newRoleId)];

        $changedOld = array_diff_assoc($old, $new);
        if ($changedOld !== []) {
            $this->audit('updated', $user, $changedOld, array_intersect_key($new, $changedOld));
        }

        return back()->with('success', 'Login ki maloomat save ho gayi.');
    }

    public function resetPassword(Request $request, User $user, TenantManager $tenant): RedirectResponse
    {
        $this->assertMember($user, $tenant);
        $validated = $request->validate(['password' => ['required', Password::defaults()]]);

        if ($why = $this->refusal($request->user(), $user, $tenant->id(), true)) {
            return back()->withErrors(['user' => $why]);
        }

        // A new remember-token too, so a "yaad rakhein" cookie on a lost phone stops
        // working; other open sessions end on their next click (AuthenticateSession).
        $user->forceFill(['password' => $validated['password'], 'remember_token' => Str::random(60)])->save();
        $this->audit('updated', $user, ['password' => '••••'], ['password' => 'naya password lagaya']);

        return back()->with('success', "{$user->name} ka naya password lag gaya.");
    }

    public function destroy(Request $request, User $user, TenantManager $tenant): RedirectResponse
    {
        $this->assertMember($user, $tenant);
        $companyId = $tenant->id();
        if ($user->id === Auth::id()) {
            return back()->withErrors(['user' => 'Aap apna login khud kaarobar se nahi hata sakte.']);
        }
        if ($why = $this->refusal($request->user(), $user, $companyId, false)) {
            return back()->withErrors(['user' => $why]);
        }
        if (! $this->adminRemains($companyId, $user->id, null)) {
            return back()->withErrors(['user' => 'Yeh is kaarobar ka akela admin hai — pehle kisi aur ko admin banayein, phir hatayein.']);
        }

        $roleName = $this->roleName($this->roleIdIn($user, $companyId));
        $user->companies()->detach($companyId);

        // Don't leave them pointing at a company they no longer belong to: move
        // their default to another company they're still in (or none).
        if ((int) $user->default_company_id === (int) $companyId) {
            $user->forceFill(['default_company_id' => $user->companies()->orderBy('companies.id')->value('companies.id')])->save();
        }

        $this->audit('deleted', $user, ['name' => $user->name, 'email' => $user->email, 'role' => $roleName], null);

        return back()->with('success', 'Login kaarobar se hata diya.');
    }

    private function assertMember(User $user, TenantManager $tenant): void
    {
        abort_unless($user->belongsToCompany($tenant->id()), 404);
    }

    /**
     * Why $actor may not change $target (null = allowed). $credentials: the
     * change touches the login itself (name, email or password), which is shared
     * by every company the login belongs to.
     */
    private function refusal(User $actor, User $target, int $companyId, bool $credentials): ?string
    {
        if ($actor->is_super_admin || $actor->id === $target->id) {
            return null;
        }
        if ($target->is_super_admin) {
            return 'Super admin ka login sirf super admin hi badal sakta hai.';
        }

        $mine = $actor->permissionNamesIn($companyId);
        $theirs = $target->permissionNamesIn($companyId);
        // Their password / email: whoever sets it can sign in as them, so they
        // may hold nothing the actor doesn't. Their role or membership: nobody
        // demotes or removes someone holding admin rights they don't have.
        $guarded = $credentials ? $theirs : array_intersect($theirs, self::POWER_ABILITIES);
        if (! $this->covers($mine, $guarded)) {
            return 'Is login ke paas aap se zyada ikhtiyar hain — isay aap nahi badal sakte.';
        }
        if ($credentials) {
            $others = $target->companies()->where('companies.id', '!=', $companyId)->pluck('companies.id');
            foreach ($others as $other) {
                if (! $actor->hasPermissionIn((int) $other, 'user.manage')) {
                    return 'Yeh login kisi doosre kaarobar mein bhi chalta hai — is ka naam, email ya password wahan ka admin hi badal sakta hai.';
                }
            }
        }

        return null;
    }

    /** May $actor hand out this role? Never one with rights they don't hold themselves. */
    private function roleRefusal(User $actor, int $roleId, int $companyId): ?string
    {
        if ($actor->is_super_admin) {
            return null;
        }

        $rolePermissions = Role::query()->withoutGlobalScopes()->find($roleId)?->permissions()->pluck('name')->all() ?? [];

        return $this->covers($actor->permissionNamesIn($companyId), $rolePermissions)
            ? null
            : 'Aap kisi ko apne se zyada ikhtiyar wala role nahi de sakte.';
    }

    /**
     * @param  array<int, string>  $mine
     * @param  array<int, string>  $theirs
     */
    private function covers(array $mine, array $theirs): bool
    {
        return array_diff($theirs, $mine) === [];
    }

    /**
     * After giving $changedUserId the role $newRoleId (null = removed from the
     * company), does the company still have a login able to manage logins and
     * roles? Only a change that takes away the LAST such login is refused.
     */
    private function adminRemains(int $companyId, int $changedUserId, ?int $newRoleId): bool
    {
        $members = DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->where('company_user.company_id', $companyId)
            ->get(['company_user.user_id', 'company_user.role_id', 'users.is_super_admin']);

        $isAdmin = function (?int $roleId, bool $super): bool {
            if ($roleId === null) {
                return false;
            }
            if ($super) {
                return true;
            }

            return DB::table('permission_role')->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('permission_role.role_id', $roleId)->whereIn('permissions.name', self::ADMIN_ABILITIES)
                ->count() === count(self::ADMIN_ABILITIES);
        };

        $before = $after = 0;
        foreach ($members as $m) {
            $current = $m->role_id ? (int) $m->role_id : null;
            $next = (int) $m->user_id === $changedUserId ? $newRoleId : $current;
            $before += $isAdmin($current, (bool) $m->is_super_admin) ? 1 : 0;
            $after += $isAdmin($next, (bool) $m->is_super_admin) ? 1 : 0;
        }

        return $before === 0 || $after > 0;
    }

    private function roleIdIn(User $user, int $companyId): int
    {
        return (int) $user->companies()->where('companies.id', $companyId)->first()?->getRelationValue('pivot')?->role_id;
    }

    private function roleName(?int $roleId): ?string
    {
        return $roleId ? Role::query()->withoutGlobalScopes()->whereKey($roleId)->value('name') : null;
    }

    /**
     * Logins are not Auditable models (and roles change through the pivot), so
     * write the security trail by hand.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function audit(string $event, User $target, ?array $old, ?array $new): void
    {
        $request = request();

        AuditLog::create([
            'company_id' => app(TenantManager::class)->id(),
            'user_id' => Auth::id(),
            'event' => $event,
            'auditable_type' => $target->getMorphClass(),
            'auditable_id' => $target->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'url' => $request->fullUrl(),
        ]);
    }
}
