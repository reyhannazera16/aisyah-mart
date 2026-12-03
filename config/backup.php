<?php

return [
    /*
     * Kunci enkripsi backup (base64, 32 byte). Buat dengan: php artisan backup:key
     * Simpan salinannya di tempat aman di luar server — tanpa kunci ini backup TIDAK bisa dipulihkan.
     * Jika kosong, kunci diturunkan dari APP_KEY (tetap aman, tapi ikut hilang bila APP_KEY hilang).
     */
    'key' => env('BACKUP_KEY'),

    // Disk penyimpanan (lihat config/filesystems.php). Untuk salinan di luar server isi BACKUP_COPY_DISK, mis. "s3".
    'disk' => env('BACKUP_DISK', 'local'),
    'copy_disk' => env('BACKUP_COPY_DISK'),
    'path' => 'backups',

    // Jadwal & retensi: simpan semua backup harian N hari terakhir, lalu 1 per minggu, lalu 1 per bulan.
    'schedule_at' => env('BACKUP_TIME', '01:30'),
    'keep_daily' => (int) env('BACKUP_KEEP_DAILY', 14),
    'keep_weekly' => (int) env('BACKUP_KEEP_WEEKLY', 8),
    'keep_monthly' => (int) env('BACKUP_KEEP_MONTHLY', 12),

    // Database kosong khusus uji restore (default: <DB_DATABASE>_restore_test). Buat sekali dan beri hak ke user aplikasi.
    'restore_database' => env('BACKUP_RESTORE_DATABASE'),

    // Tabel yang hanya disalin strukturnya (isi sementara, tidak perlu dipulihkan).
    'structure_only' => ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'idempotency_keys'],

    // Backup dianggap terlambat (peringatan di halaman Kesehatan Sistem) bila lebih lama dari ini.
    'max_age_hours' => 26,
];
