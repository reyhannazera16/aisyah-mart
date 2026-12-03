<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\PosSession;
use App\Models\Role;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pemisahan area kasir vs back office: peran, halaman awal, sidebar (prop area), pemantauan sesi. */
class RoleAreaTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_roles_land_on_pos_and_back_office_on_dashboard(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->post('/login', ['email' => $cashier->email, 'password' => 'password'])->assertRedirect('/pos');
        $this->get('/dashboard')->assertRedirect('/pos');
        $this->get('/')->assertRedirect('/pos');
        $this->get('/pos')->assertOk()->assertInertia(fn ($p) => $p->where('auth.user.area', 'kasir')->where('auth.user.home', '/pos'));
        $this->post('/logout');

        $supervisor = $this->userWithRole('cashier_supervisor');
        $this->assertSame('kasir', $supervisor->area());

        foreach (['admin', 'manager', 'owner', 'finance', 'inventory_staff', 'sales'] as $role) {
            $u = $this->userWithRole($role);
            $this->assertSame('admin', $u->area(), $role);
        }
        $manager = $this->userWithRole('manager');
        $this->post('/login', ['email' => $manager->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('auth.user.area', 'admin'));

        // kasir + peran back office → back office (bisa beralih ke mode kasir)
        $both = $this->userWithRole('cashier');
        $both->roles()->attach(Role::where('name', 'inventory_staff')->value('id'));
        $this->assertSame('admin', $both->fresh()->area());
    }

    public function test_supervisor_monitors_all_sessions_but_cashier_only_own(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $wh = Warehouse::create(['code' => 'TK', 'name' => 'Toko', 'is_default' => true]);
        $laci = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);

        $a = $this->userWithRole('cashier');
        $b = $this->userWithRole('cashier');
        $this->actingAs($a)->post('/pos/open', ['warehouse_id' => $wh->id, 'cash_account_id' => $laci->id, 'opening_cash' => 50000])->assertSessionHasNoErrors();
        $sessionA = PosSession::where('user_id', $a->id)->firstOrFail();

        $this->actingAs($b)->get("/pos/sessions/{$sessionA->id}")->assertForbidden();
        $this->actingAs($b)->get('/pos/sessions')->assertInertia(fn ($p) => $p->where('sessions.total', 0));

        $spv = $this->userWithRole('cashier_supervisor');
        $this->actingAs($spv)->get('/pos/sessions')->assertInertia(fn ($p) => $p->where('sessions.total', 1));
        $this->actingAs($spv)->get("/pos/sessions/{$sessionA->id}")->assertOk();
        // kepala kasir boleh menutup sesi kasir lain (mis. kasir pulang mendadak)
        $this->actingAs($spv)->post("/pos/sessions/{$sessionA->id}/close", ['counted_cash' => 50000])->assertRedirect();
        $this->assertSame('closed', $sessionA->fresh()->status);

        $this->actingAs($admin)->get('/admin/users')->assertInertia(fn ($p) => $p->where('roles', fn ($roles) => collect($roles)->firstWhere('name', 'cashier')['area'] === 'kasir'));
        $this->actingAs($admin)->get('/admin/roles')->assertOk();
    }
}
