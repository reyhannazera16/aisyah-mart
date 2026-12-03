# Migrasi data dari Beecloud

Impor master data dan **saldo awal per tanggal cutover** dari export Beecloud. Riwayat transaksi lama tidak diulang (agar stok, HPP & jurnal tidak dobel); file export disimpan sebagai arsip di `storage/app/private/beecloud-export/<tanggal>/`.

## 1. Export dari Beecloud (app.bee.id)

Simpan semua file ke satu folder dengan nama berikut:

| File | Menu Beecloud | Catatan |
|---|---|---|
| `produk.xlsx` | Produk → Lainnya → Ekspor/Impor → Ekspor ke XLS | |
| `harga.xlsx` | Produk → Daftar Harga → Ekspor/Impor → Ekspor ke XLS | |
| `pelanggan.xlsx` | Mitra Bisnis → Customer → Ekspor/Impor → Ekspor ke XLS | |
| `supplier.xlsx` | Mitra Bisnis → Supplier → Ekspor/Impor → Ekspor ke XLS | |
| `stok_semua.xlsx` | Laporan → Stok → Saldo Stok | Ikon kolom → **Pilih Semua** (agar ada HPP), semua gudang, tanggal cutover |
| `stok_expired.xlsx` | Laporan → Stok → Saldo Stok | Sama, tetapi pilih gudang **Expired** |
| `piutang.xlsx` | Laporan → Penjualan → Piutang → Daftar Penagihan | Rentang tanggal mulai **01/01/2015** s/d cutover |
| `hutang.xlsx` | Laporan → Pembelian → Hutang → Daftar Tagihan | Rentang tanggal mulai **01/01/2015** s/d cutover |
| `neraca.xlsx` | Laporan → Akuntansi → Neraca Saldo | Tanggal cutover |

## 2. Pratinjau lalu impor

```bash
php artisan backup:run                                   # selalu backup dulu
php artisan import:beecloud storage/app/private/beecloud-export/2026-11-30 --date=2026-11-30
php artisan import:beecloud storage/app/private/beecloud-export/2026-11-30 --date=2026-11-30 --name="AISYAH MART" --commit
```

Tanpa `--commit` hanya menampilkan pratinjau beserta angka pembanding neraca Beecloud. Laporan hasil disimpan sebagai `hasil-impor.json` di folder yang sama. Impor hanya bisa dijalankan sekali pada bisnis yang belum berisi transaksi; untuk mengulang, pulihkan backup sebelum impor (`php artisan backup:restore <ID>`).

## 3. Apa yang dibawa

- **Produk** (kode, nama, kategori, satuan & konversi, barcode per satuan, harga jual, stok min/max, PPN, supplier utama). Produk yang tidak ada di laporan stok (mis. biaya ADMIN) menjadi **jasa** (tanpa stok).
- **Pelanggan & supplier** dengan kode, tempo, kota, alamat, telepon. Pelanggan `CASH` = pelanggan umum (tidak dibuat).
- **Gudang**: "Toko Aisyah Mart" (gudang utama) dan "Expired".
- **Stok awal** per gudang dengan HPP Beecloud → nilai persediaan sama dengan Beecloud.
- **Kas & bank**: akun + saldo awal dari neraca (saldo minus tidak dibawa, muncul sebagai peringatan).
- **Piutang & hutang belum lunas** per faktur (nomor, tanggal, jatuh tempo, sisa) sebagai dokumen **saldo awal**: bisa dilunasi & tampil di umur piutang/hutang, tetapi bukan omzet/pembelian periode berjalan.
- **Aset tetap** (nilai buku) & **kewajiban lain** (deposit pelanggan, komisi) dari neraca.
- Selisih semua saldo di atas masuk ke akun **Ekuitas Saldo Awal**.

## 4. Hasil impor 30 November 2026 (Aisyah Mart)

| | Aisyah Mart | Neraca Beecloud | Selisih |
|---|---|---|---|
| Persediaan | 220.647.901 | 220.592.900 | +55.001 (pembulatan HPP di Beecloud) |
| Piutang | 81.666.303 | 81.666.303 | 0 |
| Kas & bank | 70.323.896 | 70.201.896 | +122.000 (Kas Kasir 01 minus tidak dibawa) |
| Hutang (+konsinyasi) | 1.089.177.815 | 1.088.079.313 | +1.098.502 (daftar tagihan per faktur Beecloud > saldo buku besarnya) |
| Aset tetap (nilai buku) | 40.782.553 | 40.782.553 | 0 |

Perlu ditindaklanjuti: 8 produk ber-HPP Rp0, saldo Kas Kasir 01 −122.000, selisih hutang 1.098.502, dan "HUTANG YAYASAN" (Rp1,04 M) yang tercatat sebagai faktur supplier — pertimbangkan memindahkannya ke pinjaman lewat jurnal umum.
