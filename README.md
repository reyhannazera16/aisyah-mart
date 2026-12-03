# Aisyah Mart — Business Management System

ERP + POS + Inventory + Akuntansi untuk usaha retail/distribusi. Konsep fitur mengacu ke Beecloud 3.0 (lihat `docs/01-analisis-beecloud.md`) dengan desain dan implementasi sendiri.

- **Backend**: Laravel 12, PHP 8.3, MySQL 8
- **Frontend**: React 19 + TypeScript (Inertia.js), Tailwind CSS 4, shadcn/ui, Lucide, Recharts
- **Dokumentasi**: `docs/01-analisis-beecloud.md`, `docs/02-arsitektur-erd-logika.md`, `docs/03-roadmap.md`

## Status

| Fase | Status |
|---|---|
| P1 Foundation — auth + 2FA, RBAC 9 role, audit log, master data, produk | ✅ selesai |
| P2 Inventory & HPP engine — ledger, moving average/FIFO, barang masuk/keluar, transfer, opname, kartu stok, analisa | ✅ selesai |
| P3 Penjualan & POS, pembelian (PO → terima → hutang), retur, resi & scan, cetak struk/label | ✅ selesai |
| P4 Akuntansi: COA, jurnal otomatis, kas & biaya, laba rugi, neraca, buku besar, PPN, tutup buku | ✅ selesai |
| P5 Dashboard & Pusat Laporan (22 laporan, drill-down, export CSV/XLSX/PDF/cetak) | ✅ selesai |
| P6 Backup terenkripsi + uji restore, Kesehatan Sistem, hardening, panduan deploy ([docs/04](docs/04-deploy-production.md)) | ✅ selesai |
| Modul lanjutan: uang muka, penawaran/SO/DO, permintaan pembelian, produksi & BOM, aset tetap & penyusutan, konsinyasi, laporan bonus | ✅ selesai |
| Keuangan lanjutan: proyek/departemen/tag + laba per proyek & departemen, transaksi berulang (`recurring:run` harian), cek/giro masuk & keluar, rekonsiliasi bank, nota potong kredit/debit | ✅ selesai |
| Operasional lanjutan: nomor seri per unit (IMEI/SN, lacak beli→jual→retur→transfer), permintaan barang antar gudang, aksi massal produk, persetujuan Sales Order + peran Staff Sales, 12 laporan tambahan termasuk neraca lajur | ✅ selesai |
| Aplikasi desktop kasir **Aisyah Mart (kasir desktop)** (Electron, folder `desktop/`): membuka kasir dari server, cetak struk langsung, laci kas, layar penuh, layar offline — lihat `desktop/README.md` | ✅ selesai |
| Kasir setara Bee POS: terminal kasir, tunda/antrian, kas masuk/keluar shift, riwayat + cetak ulang, poin member, barcode timbangan, layar pelanggan, semi-offline + sinkron | ✅ selesai |
| Scanner universal (keyboard/USB/Bluetooth, COM, HID POS, kamera), tampilan kasir responsif semua ukuran layar, tema terang (bawaan) & gelap | ✅ selesai |
| Pemisahan area kerja: peran Kasir & Kepala Kasir (area kasir: login langsung ke layar kasir, sidebar khusus kasir) vs peran back office (hanya sidebar back office; tidak tercampur dengan sidebar kasir) | ✅ selesai |
| Penyelarasan Beecloud (cek langsung app.bee.id): Monitor & Rekap Kasir (shift, filter terminal/tanggal, ekspor), Status Terminal + Akhiri, Penerimaan/Pembayaran multi-faktur, daftar Retur, Ukuran Kertas Label, Query Data tanpa SQL | ✅ selesai |
| Nama aplikasi **Aisyah Mart** (web & kasir desktop 1.3.0) + **aplikasi kasir Android** (`android/`, APK di `android/dist/`; printer thermal Bluetooth ESC/POS, scan kamera native ZXing, laci kas, dialog cetak Android, layar pelanggan dua layar) | ✅ selesai |
| Realtime antar perangkat (transaksi/stok/sesi tanpa muat ulang), QRIS dinamis dari QRIS statis toko (Pengaturan › QRIS), deteksi otomatis printer & scanner (desktop, Android Bluetooth/USB OTG, browser WebUSB), layar pelanggan otomatis bila ada 2 layar, installer desktop **.exe & .msi** 1.4.0, Android 1.2.0 | ✅ selesai |
| Pengaturan Sidebar per peran (Sistem › Pengguna › Pengaturan Sidebar): atur area kerja peran (kasir/back office), sembunyikan/tampilkan menu back office, susun isi & urutan sidebar kasir. Hanya tampilan — izin tetap dari Peran & Hak Akses | ✅ selesai |
| Bukti transaksi — unggah semua jenis gambar (termasuk HEIC), deteksi otomatis isi bukti (Claude), pemeriksaan & verifikasi, rekap harian, wajib bukti per transaksi | ✅ selesai |

Menu yang belum dibangun tampil sebagai **"Segera"** di sidebar dan tidak bisa diklik.

## Menjalankan di Laragon (Windows)

1. Pastikan MySQL Laragon berjalan.
2. Install dependensi:
   ```
   composer install
   npm install
   ```
3. Salin `.env.example` ke `.env`, isi `DB_*` dengan user database khusus aplikasi (jangan root), lalu:
   ```
   php artisan key:generate
   php artisan migrate --seed
   php artisan storage:link
   npm run build
   ```
   Seeder membuat bisnis, cabang & gudang utama, satuan, level harga, metode bayar, role & permission, serta akun Super Admin (`SEED_ADMIN_EMAIL` / `SEED_ADMIN_PASSWORD` di `.env`; bila password kosong, seeder mencetak password acak). **Ganti password setelah login pertama dan aktifkan 2FA.**
4. Buka lewat `http://mart.test` (klik *Reload* di Laragon agar virtual host terdaftar) atau `php artisan serve`.

Mode pengembangan dengan hot reload: `composer dev`.

## Pengujian

Test memakai database MySQL `mart_bms_test` (lihat `phpunit.xml`).

```
php artisan test
npx tsc --noEmit
npx eslint resources/js
```

## Prinsip yang dijaga

- Stok **hanya** berubah lewat inventory ledger (Phase 2) — `products.current_cost` tidak bisa diisi dari form.
- Semua data di-scope per bisnis (global scope) untuk mencegah IDOR.
- Setiap route dilindungi permission di backend; menu frontend hanya disembunyikan untuk kenyamanan.
- Perubahan data penting, harga, role, dan pengaturan dicatat di `audit_logs` (append-only).
- Transaksi yang sudah diposting tidak dihapus; pembatalan memakai reversal (Phase 2+).

## Server & rilis otomatis

### Pasang server (sekali saja)
Di server Ubuntu/Debian yang sudah terhubung ke GitHub Actions runner:

```bash
curl -fsSL https://raw.githubusercontent.com/reyhannazera16/aisyah-mart/main/setup.sh | sudo bash
```

`setup.sh` memasang PHP 8.3, Nginx, MariaDB, Composer, Node.js, membuat database + akun admin
(lihat `sudo cat /root/aisyah-mart-credentials.txt`), mendeteksi IP server dan port kosong
(mulai 8080), lalu mengaktifkan queue, scheduler, dan izin update untuk runner.
Di akhir ditampilkan alamat `http://IP:PORT` — arahkan Cloudflare Tunnel ke alamat itu.

Pilihan: `sudo DOMAIN=kasir.tokoanda.com PORT=8080 bash setup.sh` (aman dijalankan ulang).

### Update
Setiap push ke `main`, workflow **deploy** menjalankan `aisyah-mart-update` di server.
Skrip hanya bekerja bila ada commit baru; bila gagal, otomatis kembali ke versi sebelumnya.
Manual: `sudo aisyah-mart-update` (atau `--force`).

### Rilis aplikasi kasir
```bash
git tag v1.5.0 && git push origin v1.5.0
```
Workflow **release** membuat APK Android, installer Windows `.exe` & `.msi` di *Releases*,
dan image server di *Packages* (`ghcr.io/reyhannazera16/aisyah-mart`).
APK butuh secrets repo: `ANDROID_KEYSTORE_BASE64`, `ANDROID_KEYSTORE_PASSWORD`,
`ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD` (dari `android/keystore.properties`).
