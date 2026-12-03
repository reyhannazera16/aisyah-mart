# Arsitektur, ERD, dan Logika Bisnis — Aisyah Mart

## 1. Stack
| Lapisan | Teknologi |
|---|---|
| Backend | Laravel 12, PHP 8.3, MySQL 8 (Laragon), Redis opsional (fallback database queue/cache) |
| Frontend | React 19 + TypeScript via Inertia.js, Tailwind CSS 4, shadcn/ui, Lucide, Recharts |
| Auth | Session (cookie HttpOnly, SameSite=Lax, CSRF) untuk web; Sanctum token untuk API scanner/mobile; TOTP MFA |
| Dokumen | barryvdh/laravel-dompdf (PDF), maatwebsite/excel atau openspout (XLSX/CSV), picqer/php-barcode-generator, chillerlan/php-qrcode |
| Scanner | html5-qrcode / @zxing (kamera), USB scanner = keyboard wedge (input fokus + Enter) |

Alasan Inertia: satu codebase, routing & otorisasi tetap di backend (tidak ada logika izin hanya di frontend), CSRF bawaan. Endpoint `/api/v1/*` (Sanctum) tetap disediakan untuk scanner mobile & integrasi.

## 2. Struktur modular (domain)
```
app/
  Domain/
    Auth/            (login, MFA, sesi perangkat)
    Users/           (user, role, permission)
    Catalog/         (produk, varian, satuan, kategori, merek, harga)
    Inventory/       (StockLedgerService, HppEngine, transfer, opname, adjustment)
    Purchasing/      (PR, PO, goods receipt, purchase invoice, retur beli)
    Sales/           (SO, DO, invoice, retur jual, promosi)
    Pos/             (terminal, sesi kasir, checkout)
    Receipts/        (resi, status tracking, cetak, scan)
    Accounting/      (COA, jurnal, kas/bank, biaya, hutang/piutang, tutup buku)
    Reporting/       (query laporan, export)
    Audit/           (AuditLogger, observer)
    Settings/        (business_settings, penomoran)
  Http/Controllers   (tipis: validasi FormRequest → panggil Service → response)
  Policies/          (otorisasi per model)
```
Aturan: controller tidak berisi business logic; semua mutasi stok/keuangan lewat Service dalam `DB::transaction` dengan `lockForUpdate()`.

## 3. Prinsip integritas
1. **Inventory ledger adalah sumber kebenaran.** `warehouse_stocks.qty` hanya cache, diperbarui oleh `StockLedgerService` di transaksi yang sama dengan baris `stock_movements`. Tidak ada endpoint yang mengubah qty langsung.
2. **Uang = DECIMAL(18,2)**, qty = DECIMAL(18,4), HPP per unit = DECIMAL(18,4). Di PHP memakai `brick/math` BigDecimal.
3. **Posting tidak bisa dihapus.** Status: `draft → posted → void`. Void membuat movement & jurnal pembalik (reversal) dengan alasan + user + waktu.
4. **Idempotency**: setiap POST transaksi membawa header `Idempotency-Key`; disimpan di tabel `idempotency_keys` (unique per user) → request ganda mengembalikan respons pertama.
5. **Row locking**: `warehouse_stocks` (product_id, warehouse_id) dikunci `FOR UPDATE` saat posting; urutan kunci diurutkan berdasar product_id untuk mencegah deadlock.
6. **Stok negatif** ditolak kecuali setting `allow_negative_stock` (hanya Super Admin/Admin, diaudit).
7. **Kunci periode** (tutup buku): transaksi bertanggal ≤ `locked_until` ditolak.

## 4. HPP Engine
- Metode per bisnis: `moving_average` (default) atau `fifo`. Dipilih saat setup; perubahan hanya oleh Super Admin bila belum ada movement, diaudit.
- **Moving Average** (per produk per bisnis, bukan per gudang — transfer tidak mengubah HPP):
  `avg_baru = (qty_lama × avg_lama + qty_masuk × biaya_masuk) / (qty_lama + qty_masuk)`
  Biaya masuk = harga beli − diskon + alokasi biaya tambahan (ongkir dsb, proporsional nilai), tanpa PPN yang dapat dikreditkan.
  Keluar dicatat pada `avg` saat itu. Setiap perubahan → `product_cost_histories` (qty & HPP sebelum/sesudah, referensi).
- **FIFO**: setiap stock-in membuat `inventory_cost_layers` (qty_remaining, unit_cost). Stock-out mengonsumsi layer terlama; `stock_movement_layer_consumptions` mencatat pemakaian agar void/retur dapat mengembalikan ke layer yang sama.
- Retur penjualan: masuk kembali dengan HPP transaksi asal (bukan HPP saat ini). Retur pembelian: keluar dengan biaya pembelian asal.
- Opname: selisih + dinilai HPP saat itu (atau biaya input admin), selisih − dinilai HPP saat itu.

## 5. Jurnal otomatis (double entry)
| Kejadian | Debit | Kredit |
|---|---|---|
| Penerimaan barang (faktur beli) | Persediaan (+ PPN Masukan) | Hutang Usaha / Kas |
| Penjualan | Kas/Bank/Piutang | Penjualan (bruto), PPN Keluaran |
| Diskon penjualan | Diskon Penjualan | (mengurangi kas/piutang) |
| HPP penjualan | HPP | Persediaan |
| Retur penjualan | Retur Penjualan, PPN Keluaran; Persediaan | Kas/Piutang; HPP |
| Retur pembelian | Hutang/Kas | Persediaan, PPN Masukan |
| Biaya operasional | Beban xxx | Kas/Bank/Hutang |
| Pembayaran hutang | Hutang Usaha | Kas/Bank |
| Penerimaan piutang | Kas/Bank | Piutang Usaha |
| Opname/penyesuaian | Persediaan / Selisih Persediaan (beban) | sebaliknya |
| Pemakaian internal / rusak / hilang | Beban Pemakaian / Kerugian Persediaan | Persediaan |

PPN keluaran adalah **kewajiban**, bukan pendapatan. Laba rugi dibentuk dari saldo akun pendapatan & beban; cashflow dari `cash_transactions` (penjualan kredit tidak masuk kas sampai dibayar).

## 6. Rumus laporan
```
Penjualan Kotor      = Σ (qty × harga) faktur posted
Penjualan Bersih     = Penjualan Kotor − Diskon − Retur
Laba Kotor           = Penjualan Bersih − HPP (HPP penjualan − HPP retur)
Laba Operasional     = Laba Kotor − Beban Operasional − Beban Administrasi − Beban Lain
Net Profit           = Laba Operasional + Pendapatan Non-op − Beban Non-op
Nilai Persediaan     = Σ qty × HPP (moving avg) atau Σ layer.qty_remaining × unit_cost (FIFO)
```

## 7. RBAC
Role: super_admin, admin, owner, manager, finance, inventory_staff, purchasing_staff, cashier, auditor.
Permission granular `modul.aksi` (mis. `product.view`, `product.create`, `sale.void`, `stock.adjust.approve`, `report.profit.view`, `settings.manage`, `user.manage`, `audit.view`). Dicek via `Gate`/Policy di setiap route + `authorize()` di controller; daftar permission dikirim ke frontend hanya untuk menyembunyikan menu. Data dibatasi per `business_id` (global scope) untuk mencegah IDOR.

## 8. ERD (inti)
```mermaid
erDiagram
  businesses ||--o{ users : has
  businesses ||--o{ branches : has
  branches ||--o{ warehouses : has
  users }o--o{ roles : role_user
  roles }o--o{ permissions : permission_role
  product_categories ||--o{ products : groups
  brands ||--o{ products : brands
  products ||--o{ product_units : "satuan & konversi"
  products ||--o{ product_variants : has
  products ||--o{ product_prices : "level harga"
  products ||--o{ product_bundle_items : bundle
  products ||--o{ warehouse_stocks : stock
  warehouses ||--o{ warehouse_stocks : stock
  products ||--o{ stock_movements : ledger
  warehouses ||--o{ stock_movements : ledger
  products ||--o{ inventory_cost_layers : fifo
  products ||--o{ product_cost_histories : hpp
  suppliers ||--o{ purchase_orders : po
  purchase_orders ||--o{ purchase_order_items : lines
  purchase_orders ||--o{ goods_receipts : receive
  goods_receipts ||--o{ goods_receipt_items : lines
  suppliers ||--o{ purchase_invoices : invoice
  purchase_invoices ||--o{ purchase_invoice_items : lines
  purchase_invoices ||--o{ purchase_returns : retur
  customers ||--o{ sales : buys
  sales ||--o{ sale_items : lines
  sales ||--o{ sale_payments : payments
  sales ||--o{ sales_returns : retur
  sales ||--|| receipts : resi
  receipts ||--o{ receipt_status_logs : tracking
  pos_sessions ||--o{ sales : contains
  cash_accounts ||--o{ cash_transactions : mutasi
  expense_categories ||--o{ expenses : groups
  accounts ||--o{ journal_entry_lines : posts
  journal_entries ||--o{ journal_entry_lines : lines
  stock_transfers ||--o{ stock_transfer_items : lines
  stock_opnames ||--o{ stock_opname_items : lines
  users ||--o{ audit_logs : does
```
`stock_movements` memiliki `reference_type` + `reference_id` (polymorphic) ke dokumen sumber, `direction` (in/out), `qty`, `unit_cost`, `total_cost`, `balance_before`, `balance_after`, `reason`, `created_by`.

Tabel transaksi selalu punya: `id`, `business_id`, `number` (unik per bisnis), `date`, `status`, `created_by`, `posted_by`, `posted_at`, `voided_by`, `voided_at`, `void_reason`, timestamps. Soft delete hanya untuk master (produk, supplier, customer, gudang tanpa transaksi).

## 9. Alur bisnis utama
- **Pembelian**: PR (opsional) → PO (draft→approved) → Goods Receipt (boleh parsial; peringatan bila qty > sisa PO) → posting: stock-in + HPP + jurnal → Purchase Invoice (dari GR) → hutang → pembayaran (parsial) → lunas.
- **POS**: buka sesi kasir (modal awal) → scan/cari produk → promo & diskon → pembayaran (tunai/transfer/QRIS/campuran/sebagian→piutang) → posting atomik (sale, items dengan HPP, stock-out, jurnal, kas, resi) → cetak struk → tutup sesi (setor, setor buta opsional).
- **Transfer gudang**: diajukan → disetujui → dikirim (stock-out asal, status in_transit) → diterima (stock-in tujuan, qty diterima) → rekonsiliasi selisih (penyesuaian dengan alasan).
- **Opname**: snapshot stok sistem → input fisik → selisih & nilai → approve → movement penyesuaian.
- **Retur jual**: pilih faktur → qty ≤ terjual−diretur → kondisi (layak jual → stok kembali, rusak → tidak) → refund/kredit/kurangi piutang → jurnal pembalik.

## 10. Risiko keamanan & mitigasi
| Risiko | Mitigasi |
|---|---|
| SQLi | Eloquent/Query Builder binding, tidak ada raw input dalam SQL |
| XSS | React escaping, tidak ada `dangerouslySetInnerHTML`, CSP header |
| CSRF | Token Laravel + SameSite cookie |
| IDOR/BOLA | Global scope business_id + Policy per record |
| Privilege escalation | Permission dicek di server; perubahan role hanya `user.manage`, diaudit; super_admin tidak bisa diturunkan oleh non-super |
| Brute force | RateLimiter login 5/menit per email+IP, lockout, log gagal |
| Upload | whitelist mime & ekstensi, max size, simpan di disk private dengan nama acak, unduh via controller berizin |
| Session hijack | regenerate session saat login, secure cookie di production, daftar sesi & logout semua perangkat |
| Transaksi ganda | idempotency key + unique number + lock |
