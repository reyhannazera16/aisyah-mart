<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\SidebarConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengaturan sidebar per peran: area kerja (kasir / back office), menu back office yang
 * disembunyikan, dan isi sidebar kasir. Hanya tampilan — hak akses tetap diperiksa server.
 */
class SidebarController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('user.view');
        $configs = SidebarConfig::all()->keyBy('role_id');

        return Inertia::render('admin/sidebar', [
            'roles' => Role::with('permissions:id,name')->withCount('users')->where('name', '!=', 'super_admin')->orderBy('id')->get()
                ->map(fn (Role $r) => ['id' => $r->id, 'name' => $r->name, 'label' => $r->label, 'area' => $r->area, 'users_count' => $r->users_count,
                    'permissions' => $r->permissions->pluck('name'), 'hidden' => $configs->get($r->id)?->getAttribute('hidden') ?? [], 'kasir' => $configs->get($r->id)?->kasir]),
            'can' => ['manage' => $request->user()->can('user.manage')],
        ]);
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        Gate::authorize('user.manage');
        abort_if($role->name === 'super_admin', 403, 'Sidebar Super Administrator selalu lengkap.');
        if (! $request->user()->isSuperAdmin() && $role->name === 'admin') {
            abort(403, 'Hanya Super Administrator yang dapat mengubah peran Administrator.');
        }
        $data = $request->validate([
            'area' => ['required', Rule::in(['admin', 'kasir'])],
            'hidden' => ['present', 'array', 'max:300'], 'hidden.*' => ['string', 'max:200'],
            'kasir' => ['nullable', 'array', 'max:40'], 'kasir.*' => ['string', 'max:200'],
        ]);
        if ($role->name === 'admin' && $data['area'] === 'kasir') {
            return back()->with('error', 'Peran Administrator harus tetap di back office.');
        }
        $old = ['area' => $role->area];
        $role->forceFill(['area' => $data['area']])->save();
        SidebarConfig::updateOrCreate(['role_id' => $role->id], ['hidden' => array_values(array_unique($data['hidden'])),
            'kasir' => isset($data['kasir']) ? array_values(array_unique($data['kasir'])) : null, 'updated_by' => Auth::id()]);
        AuditLogger::log('updated', $role, "Sidebar peran {$role->label} diatur", $old, ['area' => $data['area'], 'hidden' => count($data['hidden']), 'kasir' => isset($data['kasir']) ? count($data['kasir']) : 'bawaan']);

        return back()->with('success', "Sidebar {$role->label} disimpan. Berlaku saat pengguna membuka halaman berikutnya.");
    }
}
