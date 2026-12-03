<?php

namespace App\Domain\Ops;

use App\Domain\Proofs\ProofReader;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pemeriksaan kesehatan sistem untuk halaman monitoring & endpoint /health.
 * Setiap pemeriksaan: status ok | warning | critical, pesan singkat, dan saran perbaikan dalam bahasa sederhana.
 */
class SystemHealth
{
    /** @return list<array{key: string, group: string, label: string, status: string, value: string, hint: ?string}> */
    public function checks(): array
    {
        $c = [];
        $add = function (string $key, string $group, string $label, string $status, string $value, ?string $hint = null) use (&$c) {
            $c[] = compact('key', 'group', 'label', 'status', 'value', 'hint');
        };

        // ── Database ──
        try {
            $t = hrtime(true);
            DB::select('SELECT 1');
            $ms = round((hrtime(true) - $t) / 1e6, 1);
            $add('db', 'Server', 'Koneksi database', $ms > 200 ? 'warning' : 'ok', "Terhubung · {$ms} ms", $ms > 200 ? 'Database lambat merespons; periksa beban server database.' : null);
            $size = DB::selectOne('SELECT COALESCE(SUM(data_length + index_length), 0) AS s FROM information_schema.tables WHERE table_schema = DATABASE()')->s;
            $add('db_size', 'Server', 'Ukuran database', 'ok', $this->bytes((int) $size).' · MySQL '.DB::selectOne('SELECT VERSION() AS v')->v);
        } catch (Throwable $e) {
            $add('db', 'Server', 'Koneksi database', 'critical', 'Tidak terhubung', 'Periksa DB_HOST/DB_USERNAME/DB_PASSWORD dan pastikan MySQL berjalan.');
        }

        // ── Penyimpanan ──
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free !== false && $total) {
            $pct = $free / $total * 100;
            $add('disk', 'Server', 'Ruang disk tersisa', $pct < 5 ? 'critical' : ($pct < 15 ? 'warning' : 'ok'), $this->bytes((int) $free).' dari '.$this->bytes((int) $total).' ('.round($pct).'%)',
                $pct < 15 ? 'Ruang disk hampir habis; hapus file lama atau tambah kapasitas agar backup & upload tetap berjalan.' : null);
        }
        $writable = is_writable(storage_path('app')) && is_writable(storage_path('logs')) && is_writable(base_path('bootstrap/cache'));
        $add('storage', 'Server', 'Folder penyimpanan', $writable ? 'ok' : 'critical', $writable ? 'Bisa ditulis' : 'Tidak bisa ditulis',
            $writable ? null : 'Beri hak tulis untuk storage/ dan bootstrap/cache/ ke user web server.');

        // ── Backup ──
        $last = Backup::where('status', 'success')->latest('id')->first();
        $lastFailed = Backup::where('status', 'failed')->latest('id')->first();
        if (! $last) {
            $add('backup', 'Backup', 'Backup terakhir', 'critical', 'Belum pernah ada backup', 'Klik "Backup sekarang" dan pastikan scheduler berjalan agar backup harian otomatis.');
        } else {
            $age = $last->created_at->diffInHours(now());
            $late = $age > config('backup.max_age_hours');
            $add('backup', 'Backup', 'Backup terakhir', $late ? 'warning' : 'ok', $last->created_at->locale('id')->diffForHumans().' · '.$this->bytes($last->size),
                $late ? 'Backup otomatis harian tidak berjalan. Periksa cron scheduler di server.' : null);
        }
        if ($lastFailed && (! $last || $lastFailed->id > $last->id)) {
            $add('backup_failed', 'Backup', 'Backup gagal', 'critical', $lastFailed->created_at->format('d/m/Y H:i'), mb_substr((string) $lastFailed->error, 0, 200));
        }
        $verified = Backup::where('verify_status', 'passed')->latest('verified_at')->first();
        $add('backup_verify', 'Backup', 'Uji restore terakhir', ! $verified ? 'warning' : ($verified->verified_at->diffInDays(now()) > 14 ? 'warning' : 'ok'),
            $verified ? $verified->verified_at->locale('id')->diffForHumans() : 'Belum pernah diuji',
            ! $verified || $verified->verified_at->diffInDays(now()) > 14 ? 'Jalankan "Uji restore" agar yakin backup benar-benar bisa dipulihkan.' : null);
        $add('backup_key', 'Backup', 'Kunci enkripsi backup', config('backup.key') ? 'ok' : 'warning', config('backup.key') ? 'BACKUP_KEY terpasang' : 'Memakai turunan APP_KEY',
            config('backup.key') ? null : 'Buat kunci khusus (php artisan backup:key), simpan salinannya di luar server.');
        $add('backup_offsite', 'Backup', 'Salinan di luar server', config('backup.copy_disk') ? 'ok' : 'warning', config('backup.copy_disk') ? 'Disk '.config('backup.copy_disk') : 'Belum diatur',
            config('backup.copy_disk') ? null : 'Atur BACKUP_COPY_DISK (mis. S3) agar backup aman bila server rusak.');

        // ── Pembaca bukti transaksi ──
        $reader = app(ProofReader::class);
        $add('proof_reader', 'Proses latar', 'Pembaca bukti otomatis', $reader->available() ? 'ok' : 'warning',
            $reader->available() ? $reader->name() : 'Belum aktif (isi manual)',
            $reader->available() ? null : 'Isi GROQ_API_KEY atau ANTHROPIC_API_KEY agar foto bukti terbaca otomatis.');

        // ── Proses latar ──
        $beat = Cache::get('ops:scheduler_heartbeat');
        $beatAge = $beat ? Carbon::parse($beat)->diffInMinutes(now()) : null;
        $add('scheduler', 'Proses latar', 'Scheduler (cron)', $beatAge === null ? 'warning' : ($beatAge > 5 ? 'critical' : 'ok'),
            $beatAge === null ? 'Belum pernah berjalan' : 'Terakhir '.Carbon::parse($beat)->locale('id')->diffForHumans(),
            $beatAge === null || $beatAge > 5 ? 'Tambahkan cron: * * * * * php '.base_path('artisan').' schedule:run' : null);
        try {
            $failed = DB::table('failed_jobs')->count();
            $pending = DB::table('jobs')->count();
            $add('queue', 'Proses latar', 'Antrian pekerjaan', $failed > 0 ? 'warning' : 'ok', "{$pending} menunggu · {$failed} gagal", $failed > 0 ? 'Lihat detail dengan php artisan queue:failed.' : null);
        } catch (Throwable) {
        }

        // ── Konfigurasi & keamanan ──
        $prod = app()->isProduction();
        $add('env', 'Keamanan', 'Mode aplikasi', $prod ? 'ok' : 'warning', $prod ? 'Production' : 'Pengembangan ('.app()->environment().')', $prod ? null : 'Di server sungguhan set APP_ENV=production.');
        $add('debug', 'Keamanan', 'Mode debug', config('app.debug') ? ($prod ? 'critical' : 'warning') : 'ok', config('app.debug') ? 'Aktif' : 'Mati',
            config('app.debug') ? 'Matikan APP_DEBUG agar detail error tidak terlihat orang lain.' : null);
        $https = str_starts_with((string) config('app.url'), 'https://');
        $add('https', 'Keamanan', 'HTTPS', $https ? 'ok' : ($prod ? 'critical' : 'warning'), $https ? 'Aktif' : 'APP_URL tidak memakai https', $https ? null : 'Pasang sertifikat SSL dan ubah APP_URL ke https://.');
        $secure = config('session.secure') && config('session.encrypt');
        $add('session', 'Keamanan', 'Cookie sesi', $secure ? 'ok' : ($prod ? 'warning' : 'ok'), (config('session.secure') ? 'Secure' : 'Tidak secure').' · '.(config('session.encrypt') ? 'terenkripsi' : 'tidak terenkripsi'),
            $secure ? null : 'Di production set SESSION_SECURE_COOKIE=true dan SESSION_ENCRYPT=true.');
        $add('cache', 'Keamanan', 'Cache konfigurasi', app()->configurationIsCached() ? 'ok' : ($prod ? 'warning' : 'ok'), app()->configurationIsCached() ? 'Aktif' : 'Tidak aktif',
            app()->configurationIsCached() || ! $prod ? null : 'Jalankan php artisan optimize saat deploy agar aplikasi lebih cepat.');

        $failedLogins = AuditLog::withoutGlobalScopes()->whereIn('event', ['login_failed', 'login_2fa_failed', 'login_blocked'])->where('created_at', '>=', now()->subDay())->count();
        $add('failed_logins', 'Keamanan', 'Login gagal (24 jam)', $failedLogins > 50 ? 'critical' : ($failedLogins > 10 ? 'warning' : 'ok'), (string) $failedLogins,
            $failedLogins > 10 ? 'Banyak percobaan login gagal — periksa Audit Log, kemungkinan ada yang menebak password.' : null);
        $privileged = User::withoutGlobalScopes()->where('is_active', true)->whereNull('two_factor_confirmed_at')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'admin', 'owner', 'finance']))->count();
        $add('2fa', 'Keamanan', 'Akun penting tanpa 2FA', $privileged > 0 ? 'warning' : 'ok', (string) $privileged,
            $privileged > 0 ? 'Minta pemilik, admin & finance mengaktifkan verifikasi 2 langkah di menu Keamanan akun.' : null);

        $errors = $this->recentErrors();
        $add('errors', 'Server', 'Error aplikasi (24 jam)', $errors > 20 ? 'critical' : ($errors > 0 ? 'warning' : 'ok'), (string) $errors,
            $errors > 0 ? 'Lihat storage/logs/laravel.log untuk detailnya.' : null);
        $add('versions', 'Server', 'Versi', 'ok', 'PHP '.PHP_VERSION.' · Laravel '.app()->version());

        return $c;
    }

    public function overall(array $checks): string
    {
        $s = array_column($checks, 'status');

        return in_array('critical', $s, true) ? 'critical' : (in_array('warning', $s, true) ? 'warning' : 'ok');
    }

    /** Hitung baris ERROR/CRITICAL di log 24 jam terakhir (membaca maksimal 2 MB terakhir). */
    private function recentErrors(): int
    {
        $count = 0;
        $since = now()->subDay();
        $env = preg_quote(app()->environment(), '/'); // abaikan log dari lingkungan lain (mis. test)
        foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
            if (filemtime($file) < $since->getTimestamp()) {
                continue;
            }
            $fh = fopen($file, 'rb');
            $size = filesize($file);
            fseek($fh, max(0, $size - 2 * 1024 * 1024));
            while (($line = fgets($fh)) !== false) {
                if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\] '.$env.'\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', $line, $m)
                    && Carbon::parse($m[1])->greaterThanOrEqualTo($since)) {
                    $count++;
                }
            }
            fclose($fh);
        }

        return $count;
    }

    private function bytes(int $b): string
    {
        return app(BackupService::class)->human($b);
    }

    /** Status ringkas untuk endpoint publik /health (tanpa informasi sensitif). */
    public function probe(): array
    {
        $db = true;
        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $db = false;
        }
        $storage = is_writable(storage_path('app'));
        try {
            Storage::disk(config('backup.disk'))->exists('.');
        } catch (Throwable) {
            $storage = false;
        }

        return ['status' => $db && $storage ? 'ok' : 'fail', 'database' => $db, 'storage' => $storage, 'time' => now()->toIso8601String()];
    }
}
