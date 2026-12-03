<?php

namespace App\Domain\Ops;

use App\Domain\Audit\AuditLogger;
use App\Models\Backup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Backup database terenkripsi.
 *
 * Alur: dump SQL (PHP murni, tanpa mysqldump) → gzip → enkripsi AES-256-GCM per blok 1 MB → disk backup.
 * Setiap blok punya nonce & tag sendiri sehingga file rusak/diubah pasti ketahuan saat dibuka.
 * Uji restore memulihkan backup ke database sementara lalu mencocokkan jumlah baris setiap tabel.
 */
class BackupService
{
    public const MAGIC = "MBK1\n";

    private const CHUNK = 1048576;

    // ───────────────────────────── Backup ─────────────────────────────

    public function run(string $trigger = 'manual', ?int $userId = null): Backup
    {
        @set_time_limit(0);
        $started = microtime(true);
        $backup = Backup::create(['filename' => 'backup-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql.gz.enc',
            'disk' => config('backup.disk'), 'trigger' => $trigger, 'status' => 'running', 'created_by' => $userId]);

        $sqlGz = tempnam(sys_get_temp_dir(), 'mbk');
        $enc = tempnam(sys_get_temp_dir(), 'mbk');
        try {
            $manifest = $this->dump($sqlGz);
            $this->encryptFile($sqlGz, $enc);
            $path = config('backup.path').'/'.$backup->filename;
            $stream = fopen($enc, 'rb');
            Storage::disk($backup->disk)->put($path, $stream);
            is_resource($stream) && fclose($stream);
            if ($copy = config('backup.copy_disk')) {
                $stream = fopen($enc, 'rb');
                Storage::disk($copy)->put($path, $stream);
                is_resource($stream) && fclose($stream);
            }

            $backup->update([
                'status' => 'success', 'size' => filesize($enc), 'checksum' => hash_file('sha256', $enc),
                'tables' => count($manifest), 'rows' => array_sum($manifest), 'manifest' => $manifest,
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            ]);
            AuditLogger::log('backup_created', $backup, "Backup database {$backup->filename} (".$this->human($backup->size).')', null,
                ['trigger' => $trigger, 'tables' => $backup->tables, 'rows' => $backup->rows], null, $userId);
        } catch (Throwable $e) {
            $backup->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);
            AuditLogger::log('backup_failed', $backup, 'Backup gagal: '.mb_substr($e->getMessage(), 0, 200), null, null, null, $userId);
            report($e);
        } finally {
            @unlink($sqlGz);
            @unlink($enc);
        }

        return $backup->fresh();
    }

    /** Tulis dump SQL ber-gzip. Mengembalikan jumlah baris per tabel. */
    private function dump(string $target, ?string $connection = null): array
    {
        $pdo = DB::connection($connection)->getPdo();
        $gz = gzopen($target, 'wb6');
        $structureOnly = config('backup.structure_only');
        $manifest = [];
        gzwrite($gz, '-- Aisyah Mart backup '.now()->toIso8601String()."\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach (array_column($tables, 0) as $table) {
            $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
            gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n{$create};\n");
            if (in_array($table, $structureOnly, true)) {
                $manifest[$table] = 0;

                continue;
            }
            $count = 0;
            $batch = [];
            $stmt = $pdo->query("SELECT * FROM `{$table}`", PDO::FETCH_NUM);
            $stmt->setFetchMode(PDO::FETCH_NUM);
            $columns = null;
            foreach ($stmt as $row) {
                if ($columns === null) {
                    $columns = implode(', ', array_map(fn ($i) => '`'.$stmt->getColumnMeta($i)['name'].'`', array_keys($row)));
                }
                $batch[] = '('.implode(', ', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)).')';
                $count++;
                if (count($batch) >= 300) {
                    gzwrite($gz, "INSERT INTO `{$table}` ({$columns}) VALUES ".implode(', ', $batch).";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                gzwrite($gz, "INSERT INTO `{$table}` ({$columns}) VALUES ".implode(', ', $batch).";\n");
            }
            gzwrite($gz, "\n");
            $manifest[$table] = $count;
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);

        return $manifest;
    }

    // ───────────────────────────── Enkripsi ─────────────────────────────

    private function key(): string
    {
        $configured = config('backup.key');
        if ($configured) {
            $raw = base64_decode(str_starts_with($configured, 'base64:') ? substr($configured, 7) : $configured, true);
            if ($raw === false || strlen($raw) !== 32) {
                throw new RuntimeException('BACKUP_KEY tidak valid (harus base64 32 byte). Buat ulang dengan php artisan backup:key.');
            }

            return $raw;
        }
        $appKey = (string) config('app.key');
        $appKey = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7)) : $appKey;

        return hash_hkdf('sha256', $appKey, 32, 'mart-bms-backup-v1');
    }

    private function encryptFile(string $in, string $out): void
    {
        $key = $this->key();
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        fwrite($dst, self::MAGIC);
        $i = 0;
        while (! feof($src)) {
            $plain = fread($src, self::CHUNK);
            if ($plain === '' || $plain === false) {
                break;
            }
            $nonce = random_bytes(12);
            $tag = '';
            // nomor blok ikut diautentikasi → blok tidak bisa ditukar/dihapus tanpa ketahuan
            $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, pack('N', $i));
            fwrite($dst, pack('N', strlen($cipher)).$nonce.$tag.$cipher);
            $i++;
        }
        fwrite($dst, pack('N', 0).pack('N', $i)); // penanda akhir + jumlah blok (deteksi file terpotong)
        fclose($src);
        fclose($dst);
    }

    private function decryptFile(string $in, string $out): void
    {
        $key = $this->key();
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        try {
            if (fread($src, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('Bukan file backup Aisyah Mart.');
            }
            $i = 0;
            while (true) {
                $len = fread($src, 4);
                if (strlen($len) !== 4) {
                    throw new RuntimeException('File backup terpotong.');
                }
                $len = unpack('N', $len)[1];
                if ($len === 0) {
                    $blocks = unpack('N', (string) fread($src, 4))[1] ?? -1;
                    if ($blocks !== $i) {
                        throw new RuntimeException('Jumlah blok backup tidak cocok.');
                    }
                    break;
                }
                $nonce = fread($src, 12);
                $tag = fread($src, 16);
                $cipher = fread($src, $len);
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, pack('N', $i));
                if ($plain === false) {
                    throw new RuntimeException('Backup tidak bisa didekripsi: kunci salah atau file rusak/diubah.');
                }
                fwrite($dst, $plain);
                $i++;
            }
        } finally {
            fclose($src);
            fclose($dst);
        }
    }

    // ───────────────────────────── Restore ─────────────────────────────

    /** Ambil file backup → dekripsi → file .sql.gz sementara. Pemanggil wajib menghapusnya. */
    private function fetchPlain(Backup $backup): string
    {
        $disk = Storage::disk($backup->disk);
        $path = config('backup.path').'/'.$backup->filename;
        if (! $disk->exists($path)) {
            throw new RuntimeException('File backup tidak ditemukan di penyimpanan.');
        }
        $enc = tempnam(sys_get_temp_dir(), 'mbk');
        $plain = tempnam(sys_get_temp_dir(), 'mbk');
        $read = $disk->readStream($path);
        $write = fopen($enc, 'wb');
        stream_copy_to_stream($read, $write);
        fclose($write);
        is_resource($read) && fclose($read);
        try {
            if ($backup->checksum && ! hash_equals($backup->checksum, hash_file('sha256', $enc))) {
                throw new RuntimeException('Checksum backup tidak cocok — file berubah sejak dibuat.');
            }
            $this->decryptFile($enc, $plain);
        } catch (Throwable $e) {
            @unlink($plain);
            throw $e;
        } finally {
            @unlink($enc);
        }

        return $plain;
    }

    /** Jalankan isi backup ke sebuah koneksi database. */
    private function load(string $sqlGz, string $connection): void
    {
        $pdo = DB::connection($connection)->getPdo();
        $gz = gzopen($sqlGz, 'rb');
        $statement = '';
        while (($line = gzgets($gz)) !== false) {
            if ($statement === '' && (str_starts_with($line, '--') || trim($line) === '')) {
                continue;
            }
            $statement .= $line;
            // Nilai data di-escape (tanpa baris baru mentah), jadi akhir pernyataan = baris yang diakhiri ';'
            if (str_ends_with(rtrim($line), ';')) {
                $pdo->exec($statement);
                $statement = '';
            }
        }
        gzclose($gz);
    }

    /**
     * Uji restore: pulihkan ke database sementara, cocokkan jumlah baris per tabel dengan manifest, lalu hapus database itu.
     */
    public function verify(Backup $backup, ?int $userId = null): Backup
    {
        @set_time_limit(0);
        $base = config('database.default');
        // Database uji dibuat sekali oleh admin DB; user aplikasi cukup punya hak atas database itu (tanpa hak CREATE DATABASE).
        $db = config('backup.restore_database') ?: config("database.connections.{$base}.database").'_restore_test';
        $plain = null;
        try {
            if ($db === config("database.connections.{$base}.database")) {
                throw new RuntimeException('Database uji restore tidak boleh sama dengan database utama.');
            }
            $plain = $this->fetchPlain($backup);
            Config::set('database.connections.restore_test', array_merge(config("database.connections.{$base}"), ['database' => $db]));
            DB::purge('restore_test');
            $this->emptyDatabase('restore_test');
            $this->load($plain, 'restore_test');

            $diff = [];
            foreach ($backup->manifest ?? [] as $table => $expected) {
                $actual = (int) DB::connection('restore_test')->table($table)->count();
                if ($actual !== (int) $expected) {
                    $diff[] = "{$table}: {$actual} dari {$expected}";
                }
            }
            $restored = count(DB::connection('restore_test')->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
            $ok = $diff === [] && $restored > 0;
            $backup->update(['verify_status' => $ok ? 'passed' : 'failed', 'verified_at' => now(),
                'verify_message' => match (true) {
                    ! $ok && $diff !== [] => 'Jumlah baris berbeda — '.implode('; ', array_slice($diff, 0, 10)),
                    ! $ok => 'Backup kosong: tidak ada tabel yang terpulihkan.',
                    empty($backup->manifest) => "Berhasil dipulihkan ke database uji: {$restored} tabel (backup impor, tanpa pembanding jumlah baris).",
                    default => "Berhasil dipulihkan ke database uji: {$restored} tabel, ".number_format($backup->rows, 0, ',', '.').' baris cocok.',
                }]);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, '1044') || str_contains($msg, '1049')) {
                $msg = "Database uji \"{$db}\" belum ada atau user aplikasi tidak punya akses. Minta admin DB membuatnya (lihat docs/04-deploy-production.md). Detail: ".$msg;
            }
            $backup->update(['verify_status' => 'failed', 'verified_at' => now(), 'verify_message' => mb_substr($msg, 0, 1000)]);
        } finally {
            $plain && @unlink($plain);
            try {
                $this->emptyDatabase('restore_test'); // data bisnis tidak dibiarkan tergeletak di database uji
            } catch (Throwable) {
            }
            DB::purge('restore_test');
        }
        AuditLogger::log('backup_verified', $backup, "Uji restore {$backup->filename}: ".($backup->verify_status === 'passed' ? 'berhasil' : 'GAGAL'), null, ['message' => $backup->verify_message], null, $userId);

        return $backup->fresh();
    }

    private function emptyDatabase(string $connection): void
    {
        if (! config("database.connections.{$connection}")) {
            return;
        }
        $pdo = DB::connection($connection)->getPdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (array_column($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM), 0) as $t) {
            $pdo->exec("DROP TABLE IF EXISTS `{$t}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    /**
     * Pulihkan backup ke database utama (hanya lewat CLI). Sebelumnya dibuat backup pengaman otomatis.
     */
    public function restore(Backup $backup): Backup
    {
        @set_time_limit(0);
        $safety = $this->run('pre_restore');
        if ($safety->status !== 'success') {
            throw new RuntimeException('Backup pengaman sebelum restore gagal dibuat; restore dibatalkan. '.$safety->error);
        }
        $plain = $this->fetchPlain($backup);
        // Daftar backup menggambarkan file yang ada sekarang, bukan isi snapshot → dipertahankan setelah restore
        $catalog = DB::table('backups')->get()->map(fn ($r) => (array) $r)->all();
        try {
            $this->load($plain, config('database.default'));
        } finally {
            @unlink($plain);
        }
        DB::table('backups')->delete();
        foreach (array_chunk($catalog, 200) as $chunk) {
            DB::table('backups')->insert($chunk);
        }
        // log ditulis setelah restore agar tidak tertimpa isi tabel audit_logs dari backup
        AuditLogger::log('restored', null, "Database dipulihkan dari {$backup->filename}; backup pengaman: {$safety->filename}");

        return $safety;
    }

    // ───────────────────────────── Retensi ─────────────────────────────

    /**
     * Hapus backup lama: simpan semua dalam N hari, lalu satu per minggu (N minggu), lalu satu per bulan (N bulan).
     * Baris log tetap disimpan dengan status "pruned" sebagai riwayat.
     */
    public function prune(?Carbon $now = null): int
    {
        $now ??= now();
        $keep = [];
        $weeks = [];
        $months = [];
        $all = Backup::where('status', 'success')->orderByDesc('created_at')->get();
        foreach ($all as $b) {
            $age = $b->created_at->diffInDays($now);
            $week = $b->created_at->format('o-W');
            $month = $b->created_at->format('Y-m');
            if ($age < config('backup.keep_daily')) {
                $keep[] = $b->id;
            } elseif (! isset($weeks[$week]) && count($weeks) < config('backup.keep_weekly') && $age < config('backup.keep_daily') + 7 * config('backup.keep_weekly')) {
                $weeks[$week] = true;
                $keep[] = $b->id;
            } elseif (! isset($months[$month]) && count($months) < config('backup.keep_monthly')) {
                $months[$month] = true;
                $keep[] = $b->id;
            }
        }
        // backup terbaru yang lolos uji restore selalu disimpan
        if ($lastVerified = $all->firstWhere('verify_status', 'passed')) {
            $keep[] = $lastVerified->id;
        }
        $removed = 0;
        foreach ($all->whereNotIn('id', $keep) as $b) {
            $this->deleteFile($b);
            $b->update(['status' => 'pruned']);
            $removed++;
        }
        // file backup gagal tidak berguna
        Backup::where('status', 'failed')->where('created_at', '<', $now->copy()->subDays(30))->delete();

        return $removed;
    }

    public function delete(Backup $backup, ?int $userId = null): void
    {
        $this->deleteFile($backup);
        $backup->update(['status' => 'pruned']);
        AuditLogger::log('backup_deleted', $backup, "Backup {$backup->filename} dihapus", null, null, null, $userId);
    }

    private function deleteFile(Backup $b): void
    {
        $path = config('backup.path').'/'.$b->filename;
        Storage::disk($b->disk)->delete($path);
        if ($copy = config('backup.copy_disk')) {
            Storage::disk($copy)->delete($path);
        }
    }

    public function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $v = $bytes;
        while ($v >= 1024 && $i < 3) {
            $v /= 1024;
            $i++;
        }

        return number_format($v, $i ? 1 : 0, ',', '.').' '.$units[$i];
    }
}
