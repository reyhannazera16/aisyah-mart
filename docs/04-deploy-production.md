# Panduan Deploy Production — Aisyah Mart

Panduan ini untuk memasang Aisyah Mart di server sungguhan (VPS Linux, mis. Ubuntu 22.04/24.04). Ikuti berurutan.

## 1. Kebutuhan server

| Komponen | Versi |
|---|---|
| PHP | 8.2+ (disarankan 8.3) dengan ekstensi: bcmath, ctype, curl, dom, fileinfo, gd, mbstring, openssl, pdo_mysql, tokenizer, xml, zip, zlib |
| MySQL | 8.0+ (atau MariaDB 10.6+) |
| Web server | Nginx + PHP-FPM (atau Apache) |
| Node.js | 20+ (hanya untuk build aset; boleh di mesin lain) |
| Composer | 2.x |
| SSL | Wajib (mis. Let's Encrypt / certbot) |

Minimal 2 vCPU, 2 GB RAM, disk 20 GB+ (backup ikut memakan ruang).

## 2. Database & user (prinsip hak minimum)

Aplikasi memakai user MySQL **tanpa** hak global. Buat juga database kosong khusus **uji restore**:

```sql
CREATE DATABASE mart_bms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE mart_bms_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'mart_app'@'localhost' IDENTIFIED BY '<password-kuat>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER, CREATE TEMPORARY TABLES, LOCK TABLES ON mart_bms.* TO 'mart_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER ON mart_bms_restore_test.* TO 'mart_app'@'localhost';
FLUSH PRIVILEGES;
```

`mart_bms_restore_test` hanya dipakai sementara saat uji restore lalu dikosongkan lagi.

## 3. Pasang aplikasi

```bash
cd /var/www
git clone <repo> mart && cd mart
composer install --no-dev --optimize-autoloader
npm ci && npm run build          # atau build di mesin lain lalu salin public/build
cp .env.example .env
php artisan key:generate
php artisan backup:key           # salin hasilnya ke .env sebagai BACKUP_KEY
```

Isi `.env` (wajib untuk production):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://domain-anda
LOG_LEVEL=warning

DB_DATABASE=mart_bms
DB_USERNAME=mart_app
DB_PASSWORD=<password-kuat>

SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

BACKUP_KEY=base64:...            # dari php artisan backup:key
BACKUP_COPY_DISK=s3              # disarankan: salinan backup di luar server (isi AWS_* juga)
BACKUP_RESTORE_DATABASE=mart_bms_restore_test

GROQ_API_KEY=gsk_...                  # deteksi otomatis bukti transaksi (Groq) — atau:
ANTHROPIC_API_KEY=                    # Claude (dipakai bila GROQ_API_KEY kosong)

SEED_BUSINESS_NAME="Nama Toko"
SEED_ADMIN_EMAIL=owner@domain-anda
SEED_ADMIN_PASSWORD=             # kosongkan → password sementara acak ditampilkan sekali
```

> **Simpan `APP_KEY` dan `BACKUP_KEY` di tempat aman di luar server** (password manager / brankas). Tanpa `BACKUP_KEY`, file backup tidak bisa dibuka; tanpa `APP_KEY`, rahasia 2FA tidak bisa dibaca.

Lalu:

```bash
php artisan migrate --force
php artisan db:seed --force      # role & izin, bisnis, gudang utama, satuan, akun Super Admin (tanpa data dummy)
php artisan storage:link
php artisan optimize             # cache config, route, view
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

Login sebagai Super Admin, **segera ganti password dan aktifkan 2FA** (menu Keamanan akun).

## 4. Nginx (contoh)

```nginx
server {
    listen 443 ssl http2;
    server_name domain-anda;
    root /var/www/mart/public;
    index index.php;
    client_max_body_size 10M;      # lampiran & impor
    ssl_certificate     /etc/letsencrypt/live/domain-anda/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/domain-anda/privkey.pem;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
server { listen 80; server_name domain-anda; return 301 https://$host$request_uri; }
```

Di `php.ini` production: `expose_php = Off`, `display_errors = Off`, `memory_limit = 256M`, `max_execution_time = 120`.

## 5. Scheduler (wajib) & antrian

Satu baris cron untuk user web server (`crontab -u www-data -e`):

```cron
* * * * * cd /var/www/mart && php artisan schedule:run >> /dev/null 2>&1
```

Yang dijalankan otomatis:

| Jadwal | Tugas |
|---|---|
| tiap menit | detak scheduler (dipantau di Kesehatan Sistem) |
| harian 01:30 (`BACKUP_TIME`) | backup database terenkripsi |
| harian 03:00 | retensi backup (14 harian, 8 mingguan, 12 bulanan — bisa diatur) |
| Minggu 03:30 | uji restore backup terbaru ke database uji |
| harian | bersihkan token reset password kedaluwarsa |

Antrian (opsional, untuk email/pekerjaan latar di masa depan) — jalankan dengan Supervisor: `php artisan queue:work --tries=3 --max-time=3600`.

## 6. Bukti transaksi (deteksi otomatis)

- Menu **Bukti Transaksi**: unggah foto/gambar nota, struk, bukti transfer, dll. Semua format gambar diterima (JPG, PNG, WEBP, AVIF, GIF, BMP, HEIC/HEIF, TIFF). HEIC & TIFF dikonversi ke JPG di browser; bila server punya ekstensi **Imagick** (dengan libheif), server juga bisa membacanya langsung. File asli selalu diarsipkan.
- **Deteksi otomatis** memakai **Groq** bila `GROQ_API_KEY` diisi (default): model vision `qwen/qwen3.8-27b` membaca gambar, dan pembacaan kedua yang independen = Qwen menyalin teks nota lalu `openai/gpt-oss-120b` mengekstrak datanya (model bisa diganti lewat `GROQ_VISION_MODEL` / `GROQ_TEXT_MODEL`). Alternatif: **Claude** (`ANTHROPIC_API_KEY`, `PROOF_AI_PROVIDER=anthropic`). Gambar dikirim ke penyedia AI untuk dibaca — pastikan sesuai kebijakan privasi usaha Anda. Tanpa kunci, fitur tetap jalan dengan pengisian manual.
- **Batas paket gratis Groq**: 8.000 token/menit per model; satu bukti ±5.500 token Qwen + ±3.000 token GPT-OSS → sekitar **1 bukti per menit**. Unggahan sekaligus banyak tetap aman: antrian menunggu batas reset & mencoba ulang otomatis. Untuk volume besar, naikkan paket Groq.
- **Ketelitian**: setiap gambar dibaca dua kali (`PROOF_DOUBLE_READ=true`), hasilnya diperiksa (hitungan subtotal/diskon/pajak/total & rincian, tanggal, keyakinan ≥ `PROOF_MIN_CONFIDENCE` (90), keterbacaan, duplikat). Yang tidak lolos sempurna berstatus *Perlu dicek* dan **wajib diverifikasi manusia** sebelum bisa dipakai sebagai bukti transaksi.
- **Biaya**: kira-kira 2 panggilan API per gambar. Matikan baca ganda untuk menghemat (dengan risiko ketelitian lebih rendah).
- **Pemrosesan**: lewat antrian. Jalankan queue worker (`php artisan queue:work`) agar hasil keluar dalam hitungan detik; tanpa worker, scheduler memproses bukti tertunda setiap menit (`proofs:process`).
- **Wajib bukti** (Pengaturan → Kas → "Wajib lampirkan bukti transaksi", default aktif): biaya/pendapatan lain/transfer kas, penerimaan barang, pembayaran supplier, barang masuk/keluar saat diposting, dan pelunasan piutang non-tunai. Transaksi kasir (POS) dibuktikan oleh struk sistem. Lampiran PDF tetap diterima sebagai bukti untuk voucher & dokumen stok.
- Izin: `proof.view`, `proof.upload`, `proof.verify` (jalankan `php artisan db:seed --class=RbacSeeder --force` setelah update).

## 7. Backup & pemulihan

- **Isi backup**: seluruh database (semua bisnis) → SQL → gzip → **AES-256-GCM** per blok 1 MB (setiap blok diautentikasi; file yang diubah/terpotong/kunci salah pasti ditolak). Checksum SHA-256 dicatat.
- **Lokasi**: `storage/app/private/backups/` + salinan di `BACKUP_COPY_DISK` (bila diatur).
- **Menu**: *Sistem → Kesehatan Sistem* (hanya Super Admin / izin `backup.manage`): Backup sekarang, Uji restore, Unduh, Hapus. Semua tercatat di Audit Log.
- **Uji restore**: memulihkan backup ke database uji lalu mencocokkan jumlah baris tiap tabel. Lakukan minimal sebulan sekali secara manual selain jadwal mingguan.

Perintah CLI:

```bash
php artisan backup:run               # buat backup
php artisan backup:list              # daftar backup + ID
php artisan backup:verify [ID]       # uji restore (default: terbaru)
php artisan backup:restore ID        # PULIHKAN database utama
php artisan backup:import FILE       # daftarkan file backup dari luar
```

`backup:restore` sengaja **hanya** dari CLI: aplikasi otomatis masuk mode perawatan, backup pengaman kondisi saat ini dibuat lebih dulu, lalu database diganti. Jika restore keliru, pulihkan lagi dari backup pengaman tersebut (ID-nya ditampilkan). Setelah restore semua pengguna otomatis keluar (sesi tidak ikut dibackup) dan daftar backup tetap utuh.

**Pindah server / bencana**: pasang aplikasi baru (langkah 2–3) dengan `APP_KEY` dan `BACKUP_KEY` yang **sama** dengan server lama, jalankan `php artisan migrate --force`, lalu `php artisan backup:import /path/backup-xxx.sql.gz.enc` (file dari salinan luar server) dan `php artisan backup:restore <ID>` sesuai ID yang ditampilkan.

## 8. Monitoring

- **Halaman Kesehatan Sistem** (izin `system.monitor`: Super Admin, Admin, Owner): database, ruang disk, folder tulis, error 24 jam, backup terakhir & uji restore, kunci & salinan luar server, scheduler, antrian, mode debug, HTTPS, cookie sesi, cache config, login gagal 24 jam, akun penting tanpa 2FA — masing-masing dengan saran perbaikan.
- **Endpoint uptime**: `GET https://domain-anda/health` → `200 {"status":"ok",...}` atau `503` bila database/penyimpanan bermasalah. Pasang di UptimeRobot/BetterStack dll. (tanpa data sensitif). Laravel juga menyediakan `/up`.
- **Log**: `storage/logs/laravel.log` (atur rotasi harian: `LOG_STACK=daily`).
- **Performa**: `php artisan ops:benchmark` mengukur dashboard, laporan keuangan, dan 22 laporan pada data nyata per bisnis (batas 1,5 detik, neraca 3 detik). Jalankan setelah impor data besar atau sebelum go-live.

## 9. Keamanan yang sudah diterapkan

- Login: throttle 5 percobaan/menit per email+IP, penguncian akun, 2FA TOTP + kode pemulihan, audit login berhasil/gagal, logout semua perangkat.
- Password production: min. 10 karakter, huruf besar-kecil, angka, dan dicek ke daftar password bocor.
- RBAC 9 role + izin per aksi; data terisolasi per bisnis (global scope) dan diuji otomatis.
- Kolom HPP/laba/nilai stok disembunyikan (termasuk di export) bagi yang tidak berhak.
- Audit log append-only (tidak bisa diubah/dihapus dari aplikasi), bisa difilter & diexport CSV (aksi export juga tercatat).
- Header: HSTS (production), CSP `frame-ancestors/base-uri/form-action/object-src`, `X-Frame-Options`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, `no-store` untuk semua halaman setelah login, `X-Powered-By` dihapus.
- Idempotensi transaksi (klik ganda/jaringan putus tidak membuat transaksi dobel), throttle pada export & backup.
- Upload: validasi MIME + ekstensi + ukuran, disimpan di luar folder publik, diunduh lewat pengecekan izin.
- CSV export dilindungi dari formula injection.

**Uji keamanan otomatis** (`php artisan test`): akses tanpa login, izin per role, isolasi antar bisnis, 2FA, penguncian login, audit, enkripsi & manipulasi backup, header keamanan, endpoint kesehatan.

## 10. Update versi

```bash
php artisan backup:run               # selalu backup dulu
php artisan down --retry=60
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan db:seed --class=RbacSeeder --force   # sinkron izin baru
php artisan optimize
php artisan up
```

## 11. Checklist go-live

- [ ] `APP_DEBUG=false`, `APP_ENV=production`, HTTPS aktif
- [ ] `APP_KEY` & `BACKUP_KEY` tersimpan di luar server
- [ ] Cron scheduler berjalan (Kesehatan Sistem: Scheduler hijau)
- [ ] Backup pertama dibuat **dan** uji restore lolos
- [ ] `BACKUP_COPY_DISK` diatur
- [ ] Semua akun owner/admin/finance memakai 2FA
- [ ] `/health` dipantau layanan uptime
- [ ] `php artisan ops:benchmark` semua OK
- [ ] Halaman Kesehatan Sistem tanpa status merah
- [ ] `GROQ_API_KEY` (atau `ANTHROPIC_API_KEY`) terpasang & queue worker berjalan (uji unggah satu foto nota)
