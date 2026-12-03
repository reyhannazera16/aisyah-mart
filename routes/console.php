<?php

use App\Domain\Accounting\FixedAssetService;
use App\Domain\Finance\RecurringService;
use App\Domain\Import\BeecloudImporter;
use App\Domain\Ops\BackupService;
use App\Domain\Ops\PerformanceCheck;
use App\Domain\Proofs\ProofReaderException;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Models\Backup;
use App\Models\Business;
use App\Models\TransactionProof;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Operasional (Phase 6): backup, uji restore, retensi, cek performa
|--------------------------------------------------------------------------
| Scheduler wajib aktif di server:  * * * * * php /path/artisan schedule:run
*/

Artisan::command('backup:run {--scheduled}', function (BackupService $backups) {
    $b = $backups->run($this->option('scheduled') ? 'scheduled' : 'manual');
    if ($b->status !== 'success') {
        $this->error("Backup gagal: {$b->error}");

        return 1;
    }
    $this->info("Backup selesai: {$b->filename} ({$backups->human($b->size)}, {$b->tables} tabel, {$b->rows} baris, {$b->duration_ms} ms)");

    return 0;
})->purpose('Buat backup database terenkripsi');

Artisan::command('backup:verify {id?}', function (BackupService $backups) {
    $b = $this->argument('id') ? Backup::findOrFail($this->argument('id')) : Backup::where('status', 'success')->latest('id')->first();
    if (! $b) {
        $this->error('Belum ada backup yang berhasil.');

        return 1;
    }
    $b = $backups->verify($b);
    $b->verify_status === 'passed' ? $this->info($b->verify_message) : $this->error('Uji restore GAGAL: '.$b->verify_message);

    return $b->verify_status === 'passed' ? 0 : 1;
})->purpose('Uji restore backup ke database sementara (default: backup terbaru)');

Artisan::command('backup:prune', function (BackupService $backups) {
    $this->info('Backup lama dihapus: '.$backups->prune());
})->purpose('Terapkan aturan retensi backup');

Artisan::command('backup:list', function () {
    $this->table(['ID', 'Waktu', 'File', 'Ukuran', 'Status', 'Uji restore'], Backup::latest('id')->limit(30)->get()
        ->map(fn ($b) => [$b->id, $b->created_at, $b->filename, number_format($b->size / 1024, 0).' KB', $b->status, $b->verify_status ?? '-']));
})->purpose('Daftar backup');

Artisan::command('backup:restore {id} {--force}', function (BackupService $backups) {
    $b = Backup::where('status', 'success')->findOrFail($this->argument('id'));
    $this->warn("PERHATIAN: seluruh isi database '".config('database.connections.'.config('database.default').'.database')."' akan DIGANTI dengan backup {$b->filename} ({$b->created_at}).");
    $this->line('Sebelum restore, backup pengaman otomatis dibuat dari kondisi sekarang.');
    if (! $this->option('force') && ! $this->confirm('Lanjutkan restore?')) {
        return 1;
    }
    Artisan::call('down', ['--retry' => 60]);
    try {
        $safety = $backups->restore($b);
        $this->info("Restore selesai. Backup pengaman sebelum restore: {$safety->filename} (ID {$safety->id}).");
    } finally {
        Artisan::call('up');
    }

    return 0;
})->purpose('Pulihkan database dari backup (aplikasi masuk mode perawatan selama proses)');

Artisan::command('backup:import {file}', function () {
    $file = $this->argument('file');
    if (! is_file($file) || file_get_contents($file, false, null, 0, strlen(BackupService::MAGIC)) !== BackupService::MAGIC) {
        $this->error('Bukan file backup Aisyah Mart.');

        return 1;
    }
    $name = 'import-'.now()->format('Ymd-His').'-'.basename($file);
    $stream = fopen($file, 'rb');
    Storage::disk(config('backup.disk'))->put(config('backup.path').'/'.$name, $stream);
    is_resource($stream) && fclose($stream);
    $b = Backup::create(['filename' => $name, 'disk' => config('backup.disk'), 'status' => 'success', 'trigger' => 'imported',
        'size' => filesize($file), 'checksum' => hash_file('sha256', $file)]);
    $this->info("Terdaftar sebagai backup ID {$b->id}. Pulihkan dengan: php artisan backup:restore {$b->id}");

    return 0;
})->purpose('Daftarkan file backup dari luar (pindah server / bencana)');

Artisan::command('backup:key', function () {
    $key = 'base64:'.base64_encode(random_bytes(32));
    $this->line('Tambahkan ke .env lalu simpan salinannya di tempat aman di luar server:');
    $this->info("BACKUP_KEY={$key}");
    $this->warn('Backup lama yang dibuat dengan kunci sebelumnya hanya bisa dibuka dengan kunci lama tersebut.');
})->purpose('Buat kunci enkripsi backup baru');

Artisan::command('ops:benchmark {--from=} {--to=}', function (PerformanceCheck $check) {
    $rows = $check->run($this->option('from'), $this->option('to'));
    $this->table(['Bisnis', 'Pemeriksaan', 'Waktu (ms)', 'Baris', 'Status'], array_map(fn ($r) => [$r['business'], $r['name'], $r['ms'], $r['rows'], $r['ms'] > $r['limit'] ? 'LAMBAT' : 'OK'], $rows));
    $slow = array_filter($rows, fn ($r) => $r['ms'] > $r['limit']);
    $slow ? $this->warn(count($slow).' pemeriksaan melebihi batas waktu.') : $this->info('Semua di bawah batas waktu.');

    return $slow ? 1 : 0;
})->purpose('Ukur waktu dashboard & semua laporan pada data nyata');

Artisan::command('proofs:process {--limit=20}', function (ProofService $service) {
    // Cadangan bila queue worker tidak berjalan: proses bukti yang tertunda > 2 menit (atau macet saat dibaca > 10 menit).
    $rows = TransactionProof::withoutGlobalScopes()
        ->where(fn ($q) => $q->where('status', 'pending')->where('updated_at', '<', now()->subMinutes(2))
            ->orWhere(fn ($w) => $w->where('status', 'processing')->where('updated_at', '<', now()->subMinutes(10))))
        ->orderBy('id')->limit((int) $this->option('limit'))->get(['id', 'business_id']);
    foreach ($rows as $r) {
        CurrentBusiness::runAs($r->business_id, function () use ($service, $r) {
            $p = TransactionProof::find($r->id);
            $p->update(['status' => 'pending']);
            try {
                $service->detect($p);
            } catch (ProofReaderException) {
                // tetap pending; dicoba lagi pada putaran berikutnya
            }
        });
    }
    $this->info('Bukti diproses: '.$rows->count());
})->purpose('Proses bukti transaksi yang tertunda');

Artisan::command('import:beecloud {dir} {--date= : Tanggal cutover saldo awal (YYYY-MM-DD)} {--name= : Ganti nama bisnis & cabang} {--business= : ID bisnis (default: bisnis pertama)} {--commit : Jalankan impor; tanpa ini hanya pratinjau}', function () {
    $fmt = fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.');
    $businessId = (int) ($this->option('business') ?: Business::orderBy('id')->value('id'));
    $date = $this->option('date') ?: now()->toDateString();

    return CurrentBusiness::runAs($businessId, function () use ($fmt, $date) {
        $importer = app(BeecloudImporter::class)->load($this->argument('dir'));
        $plan = $importer->plan();
        $this->info('Pratinjau impor Beecloud — saldo awal per '.$date);
        $this->table(['Data', 'Jumlah / Nilai', 'Pembanding neraca Beecloud'], [
            ['Produk', $plan['products'].' ('.$plan['non_stock_products'].' non-stok/jasa)', ''],
            ['Kategori', $plan['categories'], ''],
            ['Pelanggan', $plan['customers'], ''],
            ['Supplier', $plan['suppliers'], ''],
            ['Stok awal', $plan['stock_items'].' produk · '.$plan['stock_qty'].' qty · '.$fmt($plan['stock_value']), 'Persediaan '.$fmt($plan['gl']['inventory'])],
            ['Piutang belum lunas', $plan['receivables']['count'].' faktur · '.$fmt($plan['receivables']['total']), 'Piutang usaha '.$fmt($plan['gl']['receivable'])],
            ['Hutang belum lunas', $plan['payables']['count'].' faktur · '.$fmt($plan['payables']['total']), 'Hutang usaha+konsinyasi '.$fmt($plan['gl']['payable'])],
            ['Kas & bank', collect($plan['cash'])->map(fn ($c) => $c['name'].' '.$fmt($c['balance']))->implode("\n"), ''],
            ['Aset tetap (nilai buku)', $fmt($plan['gl']['fixed_assets']), ''],
            ['Kewajiban lain', $fmt($plan['gl']['other_payable']), ''],
        ]);
        if (! $this->option('commit')) {
            $this->warn('Belum ada yang disimpan. Jalankan ulang dengan --commit untuk mengimpor.');

            return 0;
        }
        $res = $importer->import($date, null, $this->option('name') ?: null);
        $report = rtrim($this->argument('dir'), '/\\').'/hasil-impor.json';
        file_put_contents($report, json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->info("Impor selesai dalam {$res['seconds']} detik. Laporan: {$report}");
        foreach ($res['stock'] as $s) {
            $this->line("  Stok awal {$s['warehouse']}: {$s['number']} · {$s['items']} produk · ".$fmt($s['value']));
        }
        $this->line('  Piutang: '.$res['receivables']['count'].' faktur · '.$fmt($res['receivables']['total']));
        $this->line('  Hutang: '.$res['payables']['count'].' faktur · '.$fmt($res['payables']['total']));
        foreach ($res['warnings'] as $w) {
            $this->warn('  ! '.$w);
        }

        return 0;
    });
})->purpose('Impor master data & saldo awal dari file export Beecloud (pratinjau dulu, --commit untuk menyimpan)');

Artisan::command('assets:depreciate {period?} {--business=}', function (FixedAssetService $svc) {
    $period = $this->argument('period') ?: now()->subMonthNoOverflow()->format('Y-m');
    $ids = $this->option('business') ? [(int) $this->option('business')] : Business::pluck('id')->all();
    foreach ($ids as $id) {
        $r = CurrentBusiness::runAs($id, fn () => $svc->depreciate($period));
        $this->info("Bisnis {$id}: penyusutan s/d {$period} Rp".number_format((float) $r['amount'], 0, ',', '.')." ({$r['months']} bulan-aset)");
    }
})->purpose('Bukukan penyusutan aset tetap sampai bulan tertentu (default: bulan lalu)');

// ── Jadwal ──
Schedule::call(fn () => Cache::forever('ops:scheduler_heartbeat', now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat');
Schedule::command('backup:run --scheduled')->dailyAt(config('backup.schedule_at'))->withoutOverlapping()->onOneServer();
Schedule::command('backup:prune')->dailyAt('03:00');
Schedule::command('backup:verify')->weeklyOn(0, '03:30')->withoutOverlapping();
Schedule::command('auth:clear-resets')->daily();
Schedule::command('proofs:process')->everyMinute()->withoutOverlapping(10);
Schedule::command('assets:depreciate')->monthlyOn(1, '02:00');

Artisan::command('recurring:run {--business=} {--date=}', function (RecurringService $svc) {
    $date = $this->option('date') ?: now()->toDateString();
    $ids = $this->option('business') ? [(int) $this->option('business')] : Business::pluck('id')->all();
    foreach ($ids as $id) {
        $r = CurrentBusiness::runAs($id, fn () => $svc->runDue($date));
        $this->info("Bisnis {$id}: {$r['success']} transaksi dibuat, {$r['failed']} gagal");
    }
})->purpose('Buat transaksi berulang (sewa, gaji, langganan) yang jatuh tempo');
Schedule::command('recurring:run')->dailyAt('01:30')->withoutOverlapping()->onOneServer();
