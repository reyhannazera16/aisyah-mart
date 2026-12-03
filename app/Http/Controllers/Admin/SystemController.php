<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Ops\BackupService;
use App\Domain\Ops\SystemHealth;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kesehatan sistem & backup. Monitoring: izin system.monitor. Aksi backup: izin backup.manage (Super Admin).
 * Restore ke database utama sengaja hanya lewat CLI (php artisan backup:restore) agar tidak bisa terpicu dari browser.
 */
class SystemController extends Controller
{
    public function __construct(private BackupService $backups, private SystemHealth $health) {}

    public function index(Request $request): Response
    {
        Gate::authorize('system.monitor');
        $checks = $this->health->checks();
        $manage = $request->user()->can('backup.manage');

        return Inertia::render('admin/system', [
            'checks' => $checks,
            'overall' => $this->health->overall($checks),
            'backups' => $manage ? Backup::with('creator:id,name')->latest('id')->limit(40)->get()->map(fn (Backup $b) => [
                'id' => $b->id, 'filename' => $b->filename, 'created_at' => $b->created_at, 'size' => $this->backups->human($b->size), 'status' => $b->status, 'trigger' => $b->trigger,
                'tables' => $b->tables, 'rows' => $b->rows, 'duration_ms' => $b->duration_ms, 'error' => $b->error, 'creator' => $b->creator?->name,
                'verify_status' => $b->verify_status, 'verify_message' => $b->verify_message, 'verified_at' => $b->verified_at,
            ]) : [],
            'policy' => [
                'schedule_at' => config('backup.schedule_at'), 'keep_daily' => config('backup.keep_daily'), 'keep_weekly' => config('backup.keep_weekly'),
                'keep_monthly' => config('backup.keep_monthly'), 'copy_disk' => config('backup.copy_disk'),
            ],
            'can' => ['backup' => $manage],
        ]);
    }

    public function runBackup(Request $request): RedirectResponse
    {
        Gate::authorize('backup.manage');
        $b = $this->backups->run('manual', $request->user()->id);

        return back()->with($b->status === 'success' ? 'success' : 'error', $b->status === 'success'
            ? "Backup selesai ({$this->backups->human($b->size)}, {$b->tables} tabel). Disarankan langsung uji restore."
            : 'Backup gagal: '.$b->error);
    }

    public function verify(Request $request, Backup $backup): RedirectResponse
    {
        Gate::authorize('backup.manage');
        abort_unless($backup->status === 'success', 422, 'Backup ini tidak tersedia.');
        $b = $this->backups->verify($backup, $request->user()->id);

        return back()->with($b->verify_status === 'passed' ? 'success' : 'error', $b->verify_status === 'passed' ? $b->verify_message : 'Uji restore gagal: '.$b->verify_message);
    }

    public function download(Request $request, Backup $backup): StreamedResponse
    {
        Gate::authorize('backup.manage');
        abort_unless($backup->status === 'success', 404);
        $path = config('backup.path').'/'.$backup->filename;
        abort_unless(Storage::disk($backup->disk)->exists($path), 404);
        AuditLogger::log('backup_downloaded', $backup, "Backup {$backup->filename} diunduh");

        return Storage::disk($backup->disk)->download($path, $backup->filename, ['Content-Type' => 'application/octet-stream']);
    }

    public function destroy(Request $request, Backup $backup): RedirectResponse
    {
        Gate::authorize('backup.manage');
        abort_unless($backup->status === 'success', 422);
        abort_if(Backup::where('status', 'success')->count() <= 1, 422, 'Backup terakhir yang tersisa tidak boleh dihapus.');
        $request->validate(['confirm' => ['required', 'in:HAPUS']], ['confirm.in' => 'Ketik HAPUS untuk konfirmasi.']);
        $this->backups->delete($backup, $request->user()->id);

        return back()->with('success', 'Backup dihapus.');
    }

    /** Endpoint pemantauan uptime (tanpa login, tanpa informasi sensitif). */
    public function health(): JsonResponse
    {
        $p = $this->health->probe();

        return response()->json($p, $p['status'] === 'ok' ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
