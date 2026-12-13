<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    /** A login holding both of these can run the company's logins and roles. */
    private const ADMIN_ABILITIES = ['user.manage', 'role.manage'];

    public function index(): Response
    {
        $roles = Role::withCount('users')->with('permissions:id,name')->orderBy('name')->get()
            ->map(fn (Role $r) => [
                'id' => $r->id, 'name' => $r->name, 'slug' => $r->slug, 'description' => $r->description,
                'is_system' => (bool) $r->is_system, 'users' => $r->users_count,
                'permissions' => $r->permissions->pluck('name')->all(),
            ]);

        // The permission catalogue grouped for the editor.
        $groups = Permission::orderBy('group')->orderBy('name')->get(['name', 'label', 'group'])
            ->groupBy('group')->map(fn ($rows, $group) => [
                'group' => $group,
                'permissions' => $rows->map(fn ($p) => ['name' => $p->name, 'label' => $p->label])->values(),
            ])->values();

        return Inertia::render('admin/roles/index', ['roles' => $roles, 'catalogue' => $groups]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

        if ($why = $this->grantRefusal($request->user(), $validated['permissions'] ?? [], $tenant->id())) {
            return back()->withErrors(['role' => $why])->withInput();
        }

        $slug = $this->uniqueSlug($validated['name'], $tenant->id());
        $role = Role::create([
            'company_id' => $tenant->id(), 'name' => $validated['name'], 'slug' => $slug,
            'description' => $validated['description'] ?? null, 'is_system' => false,
        ]);
        $role->permissions()->sync($this->permissionIds($validated['permissions'] ?? []));

        return back()->with('success', "Naya role {$role->name} ban gaya.");
    }

    public function update(Request $request, Role $role, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

        $old = $role->permissions()->pluck('name')->sort()->values()->all();
        $new = collect($validated['permissions'] ?? [])->unique()->sort()->values()->all();

        // The system role that holds every right (the Owner) keeps them all —
        // emptying it would lock the owner out of their own business.
        $holdsAll = Permission::query()->whereNotIn('name', $old)->doesntExist();
        if ($role->is_system && $holdsAll && array_diff($old, $new) !== []) {
            return back()->withErrors(['role' => "\"{$role->name}\" system ka maalik wala role hai — is ke ikhtiyar hamesha poore rehte hain, kam nahi ho sakte."]);
        }

        if ($why = $this->grantRefusal($request->user(), array_diff($new, $old), $tenant->id())) {
            return back()->withErrors(['role' => $why]);
        }
        $wasAdmin = array_diff(self::ADMIN_ABILITIES, $old) === [];
        $staysAdmin = array_diff(self::ADMIN_ABILITIES, $new) === [];
        if ($wasAdmin && ! $staysAdmin && $role->users()->exists() && ! $this->adminRemainsWithout($tenant->id(), $role->id)) {
            return back()->withErrors(['role' => 'Is role se "logins" aur "roles" ke ikhtiyar hatane ke baad kaarobar mein koi admin nahi bachega. Pehle kisi aur ko admin banayein.']);
        }

        $role->update(['name' => $validated['name'], 'description' => $validated['description'] ?? null]);
        $role->permissions()->sync($this->permissionIds($new));

        if ($old !== $new) {
            $this->auditPermissions($role, $old, $new);
        }

        return back()->with('success', 'Role save ho gaya.');
    }

    public function destroy(Role $role): RedirectResponse
    {
        if ($role->is_system) {
            return back()->withErrors(['role' => 'System ka role delete nahi ho sakta.']);
        }
        if ($role->users()->exists()) {
            return back()->withErrors(['role' => 'Pehle is role wale logins ko doosra role dein, phir delete karein.']);
        }
        $role->permissions()->detach();
        $role->delete();

        return back()->with('success', 'Role delete ho gaya.');
    }

    /**
     * A role manager may only hand out rights they hold themselves.
     *
     * @param  array<int, string>  $granted
     */
    private function grantRefusal(User $actor, array $granted, int $companyId): ?string
    {
        if ($actor->is_super_admin || $granted === []) {
            return null;
        }

        return array_diff($granted, $actor->permissionNamesIn($companyId)) === []
            ? null
            : 'Aap kisi role ko woh ikhtiyar nahi de sakte jo aap ke apne paas nahi.';
    }

    /** Is there still a login able to manage logins and roles if $roleId loses those rights? */
    private function adminRemainsWithout(int $companyId, int $roleId): bool
    {
        $members = DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->where('company_user.company_id', $companyId)
            ->get(['company_user.role_id', 'users.is_super_admin']);

        foreach ($members as $m) {
            if ($m->is_super_admin) {
                return true;
            }
            if (! $m->role_id || (int) $m->role_id === $roleId) {
                continue;
            }
            $held = DB::table('permission_role')->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('permission_role.role_id', $m->role_id)->whereIn('permissions.name', self::ADMIN_ABILITIES)->count();
            if ($held === count(self::ADMIN_ABILITIES)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Permission changes go through the pivot (not an Auditable model), so log them.
     *
     * @param  array<int, string>  $old
     * @param  array<int, string>  $new
     */
    private function auditPermissions(Role $role, array $old, array $new): void
    {
        $request = request();

        AuditLog::create([
            'company_id' => $role->company_id,
            'user_id' => Auth::id(),
            'event' => 'updated',
            'auditable_type' => $role->getMorphClass(),
            'auditable_id' => $role->id,
            'old_values' => ['permissions' => array_values(array_diff($old, $new))],
            'new_values' => ['permissions' => array_values(array_diff($new, $old))],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'url' => $request->fullUrl(),
        ]);
    }

    /** @param array<int, string> $names */
    private function permissionIds(array $names): array
    {
        return Permission::whereIn('name', $names)->pluck('id')->all();
    }

    private function uniqueSlug(string $name, int $companyId): string
    {
        $base = Str::slug($name) ?: 'role';
        $slug = $base;
        $i = 1;
        while (Role::where('company_id', $companyId)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return $slug;
    }
}
