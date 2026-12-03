<?php

namespace Tests\Feature;

use App\Domain\Ops\BackupService;
use App\Models\AuditLog;
use App\Models\Backup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OpsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['backup.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'backup.disk' => 'local', 'backup.copy_disk' => null]);
    }

    private function path(Backup $b): string
    {
        return config('backup.path').'/'.$b->filename;
    }

    public function test_backup_is_encrypted_and_restore_test_passes(): void
    {
        $admin = $this->userWithRole('super_admin');
        $b = app(BackupService::class)->run('manual', $admin->id);

        $this->assertSame('success', $b->status, (string) $b->error);
        $this->assertGreaterThan(10, $b->tables);
        $this->assertSame(1, $b->manifest['users']);
        $raw = Storage::disk('local')->get($this->path($b));
        $this->assertStringStartsWith("MBK1\n", $raw);
        $this->assertStringNotContainsString($admin->email, $raw, 'Isi backup tidak boleh terbaca tanpa kunci');
        $this->assertSame($b->checksum, hash('sha256', $raw));

        $v = app(BackupService::class)->verify($b);
        $this->assertSame('passed', $v->verify_status, (string) $v->verify_message);
        $this->assertTrue(AuditLog::where('event', 'backup_created')->exists());
        $this->assertTrue(AuditLog::where('event', 'backup_verified')->exists());
    }

    public function test_tampered_or_wrong_key_backup_fails_verification(): void
    {
        $this->userWithRole('super_admin');
        $b = app(BackupService::class)->run();
        $raw = Storage::disk('local')->get($this->path($b));
        $raw[40] = $raw[40] === 'a' ? 'b' : 'a';
        Storage::disk('local')->put($this->path($b), $raw);

        $this->assertSame('failed', app(BackupService::class)->verify($b)->verify_status, 'Checksum menangkap perubahan file');

        $b->update(['checksum' => null]); // tanpa checksum pun, tag GCM menolak blok yang diubah
        $this->assertStringContainsString('didekripsi', app(BackupService::class)->verify($b->fresh())->verify_message);

        $ok = app(BackupService::class)->run();
        config(['backup.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $this->assertStringContainsString('kunci salah', app(BackupService::class)->verify($ok)->verify_message);
    }

    public function test_retention_keeps_daily_weekly_monthly(): void
    {
        $make = function (int $daysAgo) {
            $b = Backup::create(['filename' => "b{$daysAgo}.enc", 'status' => 'success', 'size' => 1]);
            $b->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
            Storage::disk('local')->put(config('backup.path')."/b{$daysAgo}.enc", 'x');

            return $b;
        };
        foreach (range(0, 120) as $d) {
            $make($d);
        }
        config(['backup.keep_daily' => 7, 'backup.keep_weekly' => 4, 'backup.keep_monthly' => 3]);
        $removed = app(BackupService::class)->prune();

        $kept = Backup::where('status', 'success')->count();
        $this->assertSame(121 - $removed, $kept);
        $this->assertLessThanOrEqual(7 + 4 + 3, $kept);
        $this->assertGreaterThanOrEqual(7 + 4, $kept);
        $this->assertSame('success', Backup::where('filename', 'b0.enc')->value('status'), 'Backup terbaru selalu disimpan');
        foreach (Backup::all() as $b) {
            $b->status === 'success' ? Storage::disk('local')->assertExists($this->path($b)) : Storage::disk('local')->assertMissing($this->path($b));
        }
    }

    public function test_backup_permissions_and_system_page(): void
    {
        $this->actingAs($this->userWithRole('super_admin'));
        $this->get('/admin/system')->assertOk()->assertInertia(fn ($p) => $p->component('admin/system')->where('can.backup', true)->has('checks'));
        $this->post('/admin/system/backups')->assertRedirect()->assertSessionHas('success');
        $b = Backup::latest('id')->first();
        $this->get("/admin/system/backups/{$b->id}/download")->assertOk()->assertDownload($b->filename);
        $this->delete("/admin/system/backups/{$b->id}", ['confirm' => 'HAPUS'])->assertStatus(422); // satu-satunya backup

        // Admin bisnis: boleh memantau, tidak boleh mengelola backup (berisi data semua bisnis)
        $this->actingAs($this->userWithRole('admin'));
        $this->get('/admin/system')->assertOk()->assertInertia(fn ($p) => $p->where('can.backup', false)->where('backups', []));
        $this->post('/admin/system/backups')->assertForbidden();
        $this->get("/admin/system/backups/{$b->id}/download")->assertForbidden();

        $this->actingAs($this->userWithRole('cashier'));
        $this->get('/admin/system')->assertForbidden();
    }

    public function test_artisan_backup_commands(): void
    {
        $this->artisan('backup:run')->assertSuccessful();
        $this->artisan('backup:verify')->assertSuccessful();
        $this->artisan('backup:list')->assertSuccessful();
        $this->artisan('backup:prune')->assertSuccessful();
        $this->artisan('ops:benchmark')->assertSuccessful();

        // file dari luar (pindah server): didaftarkan lalu bisa diuji restore
        $src = Backup::where('status', 'success')->latest('id')->first();
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($tmp, Storage::disk('local')->get($this->path($src)));
        $this->artisan('backup:import', ['file' => $tmp])->assertSuccessful();
        $imported = Backup::where('trigger', 'imported')->first();
        $this->assertSame('passed', app(BackupService::class)->verify($imported)->verify_status);
        file_put_contents($tmp, 'bukan backup');
        $this->artisan('backup:import', ['file' => $tmp])->assertFailed();
        @unlink($tmp);
    }

    public function test_health_endpoint_and_security_headers(): void
    {
        $this->getJson('/health')->assertOk()->assertJson(['status' => 'ok', 'database' => true])->assertJsonMissingPath('version');

        $this->actingAs($this->userWithRole('admin'));
        $r = $this->get('/dashboard');
        $r->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringContainsString("frame-ancestors 'self'", $r->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_audit_log_export(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        $this->get('/admin/audit-logs')->assertInertia(fn ($p) => $p->where('can_export', true));
        $csv = $this->get('/admin/audit-logs/export');
        $csv->assertOk();
        $this->assertStringContainsString('Peristiwa', $csv->streamedContent());
        $this->assertTrue(AuditLog::where('event', 'export')->where('description', 'Export audit log')->exists());

        $this->actingAs($this->userWithRole('inventory_staff'));
        $this->get('/admin/audit-logs/export')->assertForbidden();
    }
}
