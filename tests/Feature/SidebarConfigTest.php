<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SidebarConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Admin mengatur area peran & menu sidebar per peran. */
class SidebarConfigTest extends TestCase
{
    use RefreshDatabase;

    private function role(string $name): Role
    {
        return Role::where('name', $name)->firstOrFail();
    }

    public function test_admin_configures_area_and_menus_per_role(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin)->get('/admin/sidebar')->assertOk()
            ->assertInertia(fn ($p) => $p->where('roles', fn ($roles) => collect($roles)->firstWhere('name', 'cashier')['area'] === 'kasir'
                && ! collect($roles)->contains('name', 'super_admin')));

        $inv = $this->role('inventory_staff');
        $this->put("/admin/sidebar/{$inv->id}", ['area' => 'admin', 'hidden' => ['Transaksi/Pembelian', 'Persediaan/Inventory/Analisa Stok'], 'kasir' => null])
            ->assertSessionHas('success');
        $staff = $this->userWithRole('inventory_staff');
        $this->actingAs($staff)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.sidebar.hidden', ['Transaksi/Pembelian', 'Persediaan/Inventory/Analisa Stok']));

        // peran kasir dipindah ke back office → login ke dashboard; susunan sidebar kasir khusus
        $cashierRole = $this->role('cashier');
        $this->actingAs($admin)->put("/admin/sidebar/{$cashierRole->id}", ['area' => 'admin', 'hidden' => [], 'kasir' => ['Kasir/Layar Kasir', 'Bantuan Kasir/Cek Harga & Stok']])
            ->assertSessionHas('success');
        $cashier = $this->userWithRole('cashier');
        $this->assertSame('admin', $cashier->fresh()->area());
        $this->post('/logout');
        $this->post('/login', ['email' => $cashier->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/pos')->assertInertia(fn ($p) => $p->where('auth.user.sidebar.kasir', ['Kasir/Layar Kasir', 'Bantuan Kasir/Cek Harga & Stok']));

        // dikembalikan ke area kasir
        $this->actingAs($admin)->put("/admin/sidebar/{$cashierRole->id}", ['area' => 'kasir', 'hidden' => [], 'kasir' => null]);
        $this->assertSame('kasir', $cashier->fresh()->area());
        $this->assertDatabaseHas('audit_logs', ['event' => 'updated', 'auditable_type' => $cashierRole->getMorphClass(), 'auditable_id' => $cashierRole->id]);
    }

    public function test_multi_role_merging_and_guards(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $a = $this->role('inventory_staff');
        $b = $this->role('purchasing_staff');
        SidebarConfig::create(['role_id' => $a->id, 'hidden' => ['X', 'Y'], 'kasir' => ['K1']]);
        SidebarConfig::create(['role_id' => $b->id, 'hidden' => ['Y', 'Z'], 'kasir' => ['K2', 'K1']]);
        $u = $this->userWithRole('inventory_staff');
        $u->roles()->attach($b->id);
        // disembunyikan hanya bila disembunyikan di semua perannya; menu kasir digabung
        $this->assertSame(['hidden' => ['Y'], 'kasir' => ['K1', 'K2']], SidebarConfig::resolveFor($u->fresh()));

        // peran Administrator hanya boleh diubah Super Admin, dan tetap di back office
        $this->put('/admin/sidebar/'.$this->role('admin')->id, ['area' => 'admin', 'hidden' => []])->assertForbidden();
        $this->actingAs($this->userWithRole('super_admin'))
            ->put('/admin/sidebar/'.$this->role('admin')->id, ['area' => 'kasir', 'hidden' => []])->assertSessionHas('error');
        $this->assertSame('admin', $this->role('admin')->fresh()->area);
        $this->put('/admin/sidebar/'.$this->role('super_admin')->id, ['area' => 'admin', 'hidden' => []])->assertForbidden();
        // peran tanpa izin kelola pengguna tidak bisa mengubah
        $this->actingAs($this->userWithRole('owner'))->put("/admin/sidebar/{$a->id}", ['area' => 'admin', 'hidden' => []])->assertForbidden();
        $this->actingAs($this->userWithRole('owner'))->get('/admin/sidebar')->assertOk()->assertInertia(fn ($p) => $p->where('can.manage', false));
        $this->actingAs($this->userWithRole('cashier'))->get('/admin/sidebar')->assertForbidden();
    }
}
