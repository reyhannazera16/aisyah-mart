<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    public const EVENTS = [
        'login' => 'Login', 'logout' => 'Logout', 'login_failed' => 'Login gagal', 'login_blocked' => 'Login ditolak', 'login_2fa_failed' => 'Kode 2FA salah',
        'created' => 'Dibuat', 'updated' => 'Diubah', 'deleted' => 'Dihapus', 'price_changed' => 'Perubahan harga', 'drawer_opened' => 'Laci kas dibuka manual',
        'roles_changed' => 'Perubahan role', 'role_permissions_changed' => 'Perubahan izin role', 'settings_changed' => 'Perubahan pengaturan',
        '2fa_enabled' => '2FA diaktifkan', '2fa_disabled' => '2FA dimatikan', '2fa_reset' => '2FA direset', 'sessions_revoked' => 'Logout semua perangkat',
        'export' => 'Export data', 'exported' => 'Export laporan', 'posted' => 'Transaksi diposting', 'voided' => 'Transaksi dibatalkan', 'payment' => 'Pembayaran',
        'cost_changed' => 'Perubahan HPP', 'backup_created' => 'Backup dibuat', 'backup_failed' => 'Backup gagal', 'backup_verified' => 'Uji restore',
        'backup_downloaded' => 'Backup diunduh', 'backup_deleted' => 'Backup dihapus', 'restored' => 'Database dipulihkan',
    ];

    public function index(Request $request): Response
    {
        Gate::authorize('audit.view');
        $f = $request->only(['user_id', 'event', 'from', 'to', 'q']);

        $logs = $this->query($f)
            ->latest('id')
            ->paginate(30)->withQueryString()
            ->through(fn (AuditLog $l) => [
                'id' => $l->id, 'created_at' => $l->created_at, 'user' => $l->user?->name, 'event' => $l->event,
                'event_label' => self::EVENTS[$l->event] ?? $l->event, 'subject' => $l->auditable_type ? class_basename($l->auditable_type).' #'.$l->auditable_id : null,
                'description' => $l->description, 'old_values' => $l->old_values, 'new_values' => $l->new_values, 'reason' => $l->reason,
                'ip_address' => $l->ip_address, 'user_agent' => $l->user_agent,
            ]);

        return Inertia::render('admin/audit-logs', [
            'logs' => $logs,
            'filters' => array_merge(['user_id' => '', 'event' => '', 'from' => '', 'to' => '', 'q' => ''], $f),
            'users' => User::orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['value' => (string) $u->id, 'label' => $u->name]),
            'can_export' => $request->user()->can('report.export'),
            'events' => collect(self::EVENTS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
        ]);
    }

    /** Export audit log (CSV) sesuai filter — untuk pemeriksaan auditor. Aksi export juga dicatat. */
    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('audit.view');
        abort_unless($request->user()->can('report.export'), 403);
        $f = $request->only(['user_id', 'event', 'from', 'to', 'q']);
        AuditLogger::log('export', null, 'Export audit log', null, ['filters' => array_filter($f)]);
        $query = $this->query($f)->latest('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, 'ï»¿');
            fputcsv($out, ['Waktu', 'Pengguna', 'Peristiwa', 'Objek', 'Keterangan', 'Alasan', 'Nilai lama', 'Nilai baru', 'IP'], ';');
            $safe = fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
            $query->chunk(1000, function ($logs) use ($out, $safe) {
                foreach ($logs as $l) {
                    fputcsv($out, array_map($safe, [$l->created_at?->format('Y-m-d H:i:s'), $l->user?->name ?? 'Sistem', self::EVENTS[$l->event] ?? $l->event,
                        $l->auditable_type ? class_basename($l->auditable_type).' #'.$l->auditable_id : '', $l->description, $l->reason,
                        $l->old_values ? json_encode($l->old_values, JSON_UNESCAPED_UNICODE) : '', $l->new_values ? json_encode($l->new_values, JSON_UNESCAPED_UNICODE) : '', $l->ip_address]), ';');
                }
            });
            fclose($out);
        }, 'audit-log-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function query(array $f): Builder
    {
        return AuditLog::query()->with('user:id,name')
            ->when($f['user_id'] ?? null, fn ($w, $v) => $w->where('user_id', $v))
            ->when($f['event'] ?? null, fn ($w, $v) => $w->where('event', $v))
            ->when($f['from'] ?? null, fn ($w, $v) => $w->where('created_at', '>=', $v.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($w, $v) => $w->where('created_at', '<=', $v.' 23:59:59'))
            ->when($f['q'] ?? null, fn ($w, $v) => $w->where(fn ($s) => $s->where('description', 'like', "%{$v}%")->orWhere('auditable_type', 'like', "%{$v}%")->orWhere('ip_address', $v)));
    }
}
