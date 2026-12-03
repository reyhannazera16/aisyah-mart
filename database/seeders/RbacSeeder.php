<?php

namespace Database\Seeders;

use App\Domain\Users\PermissionResolver;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Sinkronisasi permission & role sistem dari config/rbac.php. Aman dijalankan ulang (idempotent).
 * Catatan: menjalankan ulang mengembalikan izin role sistem ke default.
 */
class RbacSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('rbac.permissions') as $module => $perms) {
            foreach ($perms as $name => $label) {
                Permission::updateOrCreate(['name' => $name], ['module' => $module, 'label' => $label]);
            }
        }

        $ids = Permission::pluck('id', 'name');
        foreach (config('rbac.roles') as $name => $def) {
            $role = Role::updateOrCreate(['name' => $name], ['label' => $def['label'], 'description' => $def['description'], 'is_system' => true]);
            if ($role->wasRecentlyCreated) {
                // area kerja hanya diisi saat peran baru dibuat; setelah itu diatur admin di Pengaturan Sidebar
                $role->forceFill(['area' => $def['area'] ?? 'admin'])->save();
            }
            $role->permissions()->sync($ids->only(PermissionResolver::resolve($def['permissions']))->values());
        }
    }
}
