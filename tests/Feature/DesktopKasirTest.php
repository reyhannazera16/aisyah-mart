<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Endpoint yang dipakai aplikasi desktop Aisyah Mart. */
class DesktopKasirTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_drawer_open_is_audited(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier)->withHeader('User-Agent', 'Mozilla/5.0 Electron MartKasir/1.0.0')
            ->postJson('/pos/drawer-opened')->assertOk()->assertJson(['ok' => true]);
        $log = AuditLog::where('event', 'drawer_opened')->firstOrFail();
        $this->assertSame($cashier->id, $log->user_id);
        $this->assertStringContainsString('MartKasir', json_encode($log->new_values));

        $this->actingAs($this->userWithRole('inventory_staff'))->postJson('/pos/drawer-opened')->assertForbidden();
    }

    public function test_pos_page_loads_for_desktop_user_agent(): void
    {
        $this->actingAs($this->userWithRole('cashier'))->withHeader('User-Agent', 'Mozilla/5.0 Electron MartKasir/1.0.0')
            ->get('/pos')->assertOk();
        $this->post('/logout');
        $this->get('/pos')->assertRedirect('/login'); // belum login → halaman login, lalu kembali ke kasir
    }
}
