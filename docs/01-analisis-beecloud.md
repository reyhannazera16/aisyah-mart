# Analisis Fitur Beecloud 3.0 → Pemetaan ke Aisyah Mart

Sumber: penelusuran langsung akun Beecloud 3.0 (app.bee.id), November 2026 — hanya membaca menu, tidak mengubah data.
Tujuan: memastikan semua fitur Beecloud tercakup di Aisyah Mart, ditambah fitur di master prompt yang tidak ada di Beecloud.

Legenda status: **P1–P6** = fase implementasi (lihat `03-roadmap.md`).

## 1. Struktur menu Beecloud

| Menu Beecloud | Sub-menu | Modul Aisyah Mart | Fase |
|---|---|---|---|
| Dashboard | Omzet, Nota, Qty terjual, Rata-rata transaksi, Piutang, Hutang, Customer aktif (vs bulan lalu %), Omzet bulan ini/per bulan/per hari, Omzet per cabang/channel/salesman/proyek, Rasio omzet-customer, 10 produk terlaris | Dashboard (+ HPP, laba kotor, net profit, beban, nilai persediaan, stok menipis) | P1 dasar, P5 lengkap |
| Laporan | Penjualan, Stok, Produksi, Pembelian, Kas/Bank, Akuntansi | Pusat Laporan | P5 |
| Penjualan | Penawaran, Order Penjualan (SO), Order Pengiriman, Pengiriman (DO), Penjualan (Faktur), Retur | Penjualan | P3 |
| Stok | Lihat Stok, Analisa Stok (rekomendasi order), Transfer Stok, Permintaan Barang, Penyesuaian Stok | Inventory | P2 |
| Pembelian | Permintaan (PR), Order Pembelian (PO), Penerimaan, Pembelian (Faktur), Retur | Pembelian | P3 |
| Produksi | Bill of Material, Produksi | Produksi (barang hasil produksi = sumber stock-in) | P3 (opsional) |
| Kas/Bank | Biaya, Pembayaran (hutang), Penerimaan (piutang), Lihat Kas, Transfer Kas, Uang Muka (DP), Penyesuaian Kas, Rekuring, Cek/Giro, Rekonsiliasi Bank, Nota Potong | Keuangan | P4 |
| Akuntansi | Jurnal Umum, Tutup Buku, Aset Tetap, Proyek | Akuntansi | P4 |
| Master | Produk (+Merek, Kategori, Daftar Harga, Aksi Massal), Mitra Bisnis (customer/supplier), Kas/Bank, Akun (COA), Gudang, Cabang, Channel, Lain-lain (Pegawai, Salesman, Level Harga, Proyek, Tag) | Master Data | P1 |
| Pengaturan | Umum, User & Hak Akses, Sinkronisasi, Lampiran, Cara Pembayaran, Saldo Awal, Plugin | Pengaturan | P1 / P6 |
| Promosi | Promosi (diskon produk, diskon harga, Beli X Gratis Y, prioritas, per cabang), Laporan promo | POS – Promosi | P3 |
| Kasir | Terminal Kasir per cabang, Monitor Kasir (sesi aktif, shift, saldo akhir), Rekap Kasir | POS – Sesi kasir | P3 |
| Cetak Barcode | Cetak label barcode, ukuran kertas label | Barcode | P3 |

## 2. Detail fitur penting yang diadopsi

### Produk (form Beecloud)
- Tab **Spesifikasi**: kode, nama, kategori, foto, tipe produk (barang jadi/jasa/bahan baku/paket), merek, **hingga 3 satuan dengan konversi**, **barcode per satuan**, satuan default pembelian/penjualan/stok, tag, keterangan, aktif, tampil di POS, flag is_stock/is_purchase/is_sale/is_manufacture, **PID/serial number** (opsional, termasuk di SO/PO).
- Tab **Supplier**: supplier per produk, periode order, lama pengiriman (lead time), supplier utama.
- Tab **Stok**: per gudang → lokasi rak, qty awal, HPP awal, stok min, stok max.
- Tab **Pajak**: pajak pembelian & penjualan (PPN), metode normal/termasuk.
- Tab **Harga Jual**: **level harga** (Retail, Grosir, Partai kecil, dst.) × harga & diskon per satuan.
- Tab **Akuntansi**: akun persediaan, HPP, penjualan, retur penjualan (default dari COA).

### Pengaturan sistem (dari Beecloud, diadopsi)
- Penomoran otomatis per jenis transaksi; customer/supplier/kas/level harga/pajak default.
- Toggle: channel, proyek, departemen, harga termasuk pajak, PID.
- Periode default daftar transaksi/laporan/dashboard; pembulatan desimal transaksi & laporan.
- Wajib entri sales/channel/cabang; pembulatan total (ratusan, batas 49).
- **Kas minus diizinkan/tidak**; **gudang default per modul** (pembelian, retur, stok, penjualan, produksi).
- **Approval** per modul (pembelian, penjualan, persediaan) + batas waktu approval.
- POS: modal awal, tambah qty jika item sama, entri sales, wajib trackno non-tunai, **setor buta**, auto print setoran tutup kasir.
- Termin default supplier/customer (kredit 14 hari), range aging hutang/piutang, larangan harga 0, konfirmasi perubahan harga manual.
- Kunci transaksi (lock period), riwayat aktivitas, privasi, keamanan.

### Laporan Beecloud (semua diadopsi)
- **Penjualan**: Rekap per faktur, Analisa per produk, Riwayat per produk, Detail per faktur, Analisa per hari, per jam, per salesman, per cabang, per customer, per channel, Rekap cara pembayaran, per kategori, per merek, Rekap diskon per produk, Rekap/Riwayat/Detail bonus, Ringkasan penjualan; juga laporan SO, DO, Retur, Piutang.
- **Stok**: Kartu stok, Saldo stok, Saldo per kategori, Detail transfer, Riwayat penyesuaian, Rekap keluar-masuk, Analisa stok opname, **Riwayat HPP produk** (sebelum/sesudah), Permintaan barang.
- **Pembelian**: Rekap per faktur, per produk, Riwayat per produk, Detail per faktur, Analisa per supplier; PR, PO, Penerimaan, Retur, Hutang.
- **Kas/Bank**: Kartu kas, Rekap arus kas, Hutang vs piutang (jatuh tempo), Saldo uang muka, Transfer kas, Detail biaya, Detail pembayaran, Detail penerimaan, Penyesuaian kas, Penerimaan per salesman.
- **Akuntansi**: Laba rugi, Buku besar, PPN masukan, PPN keluaran, Neraca saldo, Neraca lajur, Arus kas, Daftar aset tetap.

## 3. Tambahan dari master prompt (tidak ada / lebih lengkap dari Beecloud)
- Penjelasan bahasa awam di dashboard & laporan; perbandingan periode; drill-down grafik ke transaksi.
- HPP metode FIFO (selain Moving Average) dengan cost layers.
- Stock opname dengan alur persetujuan; transfer gudang 5 tahap dengan rekonsiliasi.
- Resi dengan pelacakan status (draft → selesai/diretur) + scan resi via kamera/USB.
- RBAC 9 role dengan permission granular di backend; audit log before/after; MFA TOTP.
- Idempotency key, row locking, backup terenkripsi & log backup.

## 4. Keputusan penyesuaian
- **Cabang** dan **Channel** (Beecloud) dimasukkan sebagai master — omzet per cabang/channel ada di dashboard.
- **Salesman & Pegawai** dimasukkan (laporan per salesman, penerimaan per salesman).
- **Level harga** dimasukkan ke harga jual produk dan ke customer.
- **Promosi** (diskon, Beli X Gratis Y, prioritas) dimasukkan ke POS.
- **Produksi/BOM** dan **Aset tetap** dijadwalkan setelah modul inti stabil (tetap masuk roadmap, tidak dihilangkan).

## 5. Cek ulang langsung app.bee.id (2 Desember 2026)

Menu web Beecloud dibaca ulang (hanya membaca). Semua menu di bagian 1 masih sama; tambahan yang terlihat: Pengaturan › Query Lain-lain, Billing (langganan Beecloud, tidak relevan), Cetak Barcode › Ukuran Kertas.

Menu Kasir Beecloud:
- **Terminal Kasir**: daftar per cabang + tab **Status** (terminal sedang dipakai, lisensi, terakhir download/upload, tombol **Akhiri** untuk melepas terminal).
- **Monitor Kasir**: tab **Sesi Aktif** / **Riwayat Sesi**, kolom no sesi, tanggal, terminal, cabang, **shift**, mulai, saldo akhir, antrian sinkron; tombol Ekspor.
- **Rekap Sesi Kasir**: filter terminal + rentang tanggal, kolom shift & sesi selesai, **Total Akhir**, Ekspor; detail sesi = rincian per cara pembayaran (+ surcharge).

Selisih Mart saat dicek — **sudah ditutup (2 Des 2026)**:
- Sesi Kasir: tab Sesi aktif / Riwayat sesi, filter terminal & tanggal, kolom terminal/cabang/**shift**, total, Ekspor (laporan *Rekap sesi kasir*).
- **Status terminal** (`/pos/terminals`): sedang dipakai, terakhir download/upload, tombol **Akhiri** (tutup sesi tertinggal dengan hitung uang laci).
- **Penerimaan piutang** & **Pembayaran hutang** banyak faktur dalam satu dokumen (`/finance/receipts`, `/finance/payments`).
- Daftar **Retur penjualan** & **Retur pembelian** tersendiri.
- **Ukuran Kertas Label** (master) + label rak harga di Cetak Label.
- **Query Data** (`/query`) pengganti Query Lain-lain: pilih data/kolom/filter/kelompok tanpa SQL mentah (aman: daftar putih kolom, dibatasi per bisnis & izin), simpan/muat, ekspor.
- Tersisa: sinkronisasi marketplace & plugin (butuh API).
