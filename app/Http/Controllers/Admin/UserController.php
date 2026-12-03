<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('user.view');
        $q = trim((string) $request->query('q', ''));

        $users = User::query()->with(['roles:id,name,label', 'branch:id,name'])
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->orderBy('name')->paginate(20)->withQueryString()
            ->through(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'is_active' => $u->is_active,
                'branch' => $u->branch?->name, 'branch_id' => $u->branch_id, 'roles' => $u->roles->map->only(['id', 'name', 'label']),
                'two_factor' => $u->hasTwoFactorEnabled(), 'last_login_at' => $u->last_login_at, 'last_login_ip' => $u->last_login_ip,
            ]);

        return Inertia::render('admin/users', [
            'users' => $users,
            'filters' => ['q' => $q],
            'roles' => $this->assignableRoles($request->user())->map(fn ($r) => $r->only(['id', 'name', 'label', 'description']) + ['area' => $r->area])->values(),
            'branches' => Branch::orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['value' => (string) $b->id, 'label' => $b->name]),
            'can' => ['manage' => $request->user()->can('user.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('user.manage');
        $data = $this->validated($request);

        DB::transaction(function () use ($data) {
            $user = new User(collect($data)->only(['name', 'email', 'phone', 'password', 'branch_id', 'is_active'])->all());
            $user->business_id = CurrentBusiness::id();
            $user->save();
            $user->roles()->sync($data['roles']);
            AuditLogger::log('roles_changed', $user, 'Role pengguna ditetapkan', null, ['roles' => Role::whereIn('id', $data['roles'])->pluck('name')]);
        });

        return back()->with('success', 'Pengguna berhasil ditambahkan.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('user.manage');
        $this->guardTarget($request->user(), $user);
        $data = $this->validated($request, $user);

        if ($user->id === $request->user()->id && ! $data['is_active']) {
            return back()->with('error', 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
        }

        DB::transaction(function () use ($user, $data) {
            $fields = collect($data)->only(['name', 'email', 'phone', 'branch_id', 'is_active'])->all();
            if (! empty($data['password'])) {
                $fields['password'] = $data['password'];
            }
            $user->update($fields);

            $old = $user->roles()->pluck('name')->all();
            $user->roles()->sync($data['roles']);
            $new = $user->roles()->pluck('name')->all();
            if ($old !== $new) {
                AuditLogger::log('roles_changed', $user, 'Hak akses pengguna diubah', ['roles' => $old], ['roles' => $new]);
            }

            if (! $user->is_active) {
                DB::table('sessions')->where('user_id', $user->id)->delete(); // putus semua sesi
                $user->tokens()->delete();
            }
        });

        return back()->with('success', 'Data pengguna berhasil diperbarui.');
    }

    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('user.manage');
        $this->guardTarget($request->user(), $user);
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        AuditLogger::log('2fa_reset', $user, 'Verifikasi 2 langkah direset oleh admin');

        return back()->with('success', 'Verifikasi 2 langkah pengguna telah direset.');
    }

    public function roles(Request $request): Response
    {
        Gate::authorize('user.view');

        return Inertia::render('admin/roles', [
            'roles' => Role::with('permissions:id,name')->withCount('users')->orderBy('id')->get()
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'label' => $r->label, 'description' => $r->description, 'users_count' => $r->users_count, 'permissions' => $r->permissions->pluck('name'),
                    'area' => $r->area])->sortBy(fn ($r) => $r['area'] === 'kasir' ? 1 : 0)->values(),
            'modules' => collect(config('rbac.permissions'))->map(fn ($perms, $module) => ['module' => $module, 'permissions' => collect($perms)->map(fn ($l, $n) => ['name' => $n, 'label' => $l])->values()])->values(),
            'can' => ['manage' => $request->user()->can('user.manage')],
        ]);
    }

    public function updateRole(Request $request, Role $role): RedirectResponse
    {
        Gate::authorize('user.manage');
        abort_if($role->name === 'super_admin', 403, 'Hak akses Super Administrator tidak dapat diubah.');
        if (! $request->user()->isSuperAdmin() && $role->name === 'admin') {
            abort(403, 'Hanya Super Administrator yang dapat mengubah role Administrator.');
        }

        $data = $request->validate(['permissions' => ['array'], 'permissions.*' => ['string', Rule::exists('permissions', 'name')]]);
        $old = $role->permissions()->pluck('name')->sort()->values()->all();
        $role->permissions()->sync(Permission::whereIn('name', $data['permissions'] ?? [])->pluck('id'));
        $new = $role->permissions()->pluck('name')->sort()->values()->all();
        AuditLogger::log('role_permissions_changed', $role, "Izin role {$role->label} diubah", ['permissions' => $old], ['permissions' => $new]);

        return back()->with('success', "Hak akses role {$role->label} berhasil disimpan.");
    }

    private function validated(Request $request, ?User $user = null): array
    {
        $assignable = $this->assignableRoles($request->user())->pluck('id')->all();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')->ignore($user?->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => [$user ? 'nullable' : 'required', 'confirmed', Password::defaults()],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('business_id', CurrentBusiness::id())],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['integer', Rule::in($assignable)],
            'is_active' => ['boolean'],
        ], [
            'roles.required' => 'Pilih minimal satu role.',
            'roles.*.in' => 'Anda tidak berwenang memberikan role tersebut.',
            'email.unique' => 'Email sudah terdaftar.',
            'password.required' => 'Password wajib diisi untuk pengguna baru.',
            'password.confirmed' => 'Konfirmasi password tidak sama.',
        ]);
        $data['is_active'] = $request->boolean('is_active', true);
        $data['email'] = strtolower($data['email']);

        return $data;
    }

    /** Mencegah eskalasi hak akses: hanya super admin yang dapat memberi/mengubah role super_admin & admin. */
    private function assignableRoles(User $actor)
    {
        return Role::orderBy('id')->get()->filter(fn ($r) => $actor->isSuperAdmin() || ! in_array($r->name, ['super_admin', 'admin'], true))->values();
    }

    private function guardTarget(User $actor, User $target): void
    {
        if (! $actor->isSuperAdmin() && $target->hasRole('super_admin', 'admin')) {
            abort(403, 'Anda tidak berwenang mengubah akun administrator.');
        }
    }
}
