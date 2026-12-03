<?php

namespace App\Domain\Catalog;

use App\Models;
use Illuminate\Validation\Rule;

/**
 * Definisi data master sederhana: satu controller + satu halaman frontend generik.
 * Setiap field: name, label, type (text|textarea|number|boolean|select), placeholder, help, rules, options.
 */
class MasterRegistry
{
    public static function all(): array
    {
        return [
            'units' => [
                'model' => Models\Unit::class, 'title' => 'Satuan', 'singular' => 'satuan', 'group' => 'Produk',
                'description' => 'Satuan barang seperti PCS, BOX, KG. Konversi antar satuan diatur di masing-masing produk.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'PCS', 'rules' => ['required', 'string', 'max:20', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Pieces', 'rules' => ['required', 'string', 'max:60']],
                ],
                'guard_delete' => [['products', 'base_unit_id'], ['product_units', 'unit_id']],
            ],
            'categories' => [
                'model' => Models\ProductCategory::class, 'title' => 'Kategori Produk', 'singular' => 'kategori', 'group' => 'Produk',
                'description' => 'Kelompok produk untuk filter laporan (contoh: Minuman, Sembako, ATK).',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'name', 'label' => 'Nama Kategori', 'type' => 'text', 'placeholder' => 'Minuman', 'rules' => ['required', 'string', 'max:100'], 'unique' => true],
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'MNM (opsional)', 'rules' => ['nullable', 'string', 'max:30']],
                    ['name' => 'parent_id', 'label' => 'Induk Kategori', 'type' => 'select', 'options' => 'categories', 'help' => 'Kosongkan jika kategori utama', 'rules' => ['nullable', 'integer']],
                    ['name' => 'description', 'label' => 'Keterangan', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:255']],
                ],
                'guard_delete' => [['products', 'category_id']],
            ],
            'brands' => [
                'model' => Models\Brand::class, 'title' => 'Merek', 'singular' => 'merek', 'group' => 'Produk',
                'description' => 'Merek produk, dipakai untuk analisa penjualan per merek.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['name'],
                'fields' => [
                    ['name' => 'name', 'label' => 'Nama Merek', 'type' => 'text', 'placeholder' => 'Indofood', 'rules' => ['required', 'string', 'max:100'], 'unique' => true],
                ],
                'guard_delete' => [['products', 'brand_id']],
            ],
            'price-levels' => [
                'model' => Models\PriceLevel::class, 'title' => 'Level Harga', 'singular' => 'level harga', 'group' => 'Produk',
                'description' => 'Tingkatan harga jual (Retail, Grosir, Member). Harga per level diatur di produk; level dipasang ke pelanggan.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'GROSIR', 'rules' => ['required', 'string', 'max:20', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Grosir', 'rules' => ['required', 'string', 'max:60']],
                    ['name' => 'is_default', 'label' => 'Jadikan default', 'type' => 'boolean', 'help' => 'Dipakai bila pelanggan belum punya level harga', 'rules' => ['boolean'], 'single_true' => true],
                ],
                'guard_delete' => [['product_prices', 'price_level_id'], ['customers', 'price_level_id']],
            ],
            'channels' => [
                'model' => Models\Channel::class, 'title' => 'Channel Penjualan', 'singular' => 'channel', 'group' => 'Penjualan',
                'description' => 'Sumber penjualan (Toko, WhatsApp, Shopee, Tokopedia) untuk analisa omzet per channel.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'SHOPEE', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Shopee', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [],
            ],
            'projects' => [
                'model' => Models\Project::class, 'title' => 'Proyek', 'singular' => 'proyek', 'group' => 'Keuangan',
                'description' => 'Tandai faktur, sales order, biaya, dan jurnal dengan proyek untuk melihat laba per proyek (Laporan → Laba per proyek).',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'PRJ-RENOV', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama Proyek', 'type' => 'text', 'placeholder' => 'Pengadaan ATK Sekolah', 'rules' => ['required', 'string', 'max:191']],
                    ['name' => 'customer_id', 'label' => 'Pelanggan', 'type' => 'select', 'options' => 'customers', 'help' => 'Opsional', 'rules' => ['nullable', 'integer']],
                    ['name' => 'start_date', 'label' => 'Mulai', 'type' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'end_date', 'label' => 'Selesai', 'type' => 'date', 'rules' => ['nullable', 'date', 'after_or_equal:start_date']],
                    ['name' => 'budget', 'label' => 'Anggaran biaya (Rp)', 'type' => 'number', 'money' => true, 'help' => 'Dibandingkan dengan biaya aktual di laporan', 'rules' => ['nullable', 'numeric', 'min:0', 'max:999999999999']],
                    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => 'project_statuses', 'default' => 'active', 'rules' => ['required', Rule::in(array_keys(Models\Project::STATUSES))]],
                    ['name' => 'description', 'label' => 'Keterangan', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:255']],
                ],
                'guard_delete' => [['sales', 'project_id'], ['sales_orders', 'project_id'], ['cash_vouchers', 'project_id'], ['journal_entries', 'project_id'], ['purchase_orders', 'project_id']],
            ],
            'departments' => [
                'model' => Models\Department::class, 'title' => 'Departemen', 'singular' => 'departemen', 'group' => 'Keuangan',
                'description' => 'Divisi/bagian usaha (Toko, Grosir, Online). Pendapatan & biaya bisa dipisah per departemen.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'GROSIR', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Divisi Grosir', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [['sales', 'department_id'], ['sales_orders', 'department_id'], ['cash_vouchers', 'department_id'], ['journal_entries', 'department_id'], ['purchase_orders', 'department_id']],
            ],
            'tags' => [
                'model' => Models\Tag::class, 'title' => 'Tag Transaksi', 'singular' => 'tag', 'group' => 'Keuangan',
                'description' => 'Label bebas pada transaksi (contoh: Ramadan, Event Bazar). Tag baru juga otomatis tersimpan saat diketik di form transaksi.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['name'],
                'fields' => [
                    ['name' => 'name', 'label' => 'Nama Tag', 'type' => 'text', 'placeholder' => 'Ramadan 2026', 'rules' => ['required', 'string', 'max:60'], 'unique' => true],
                ],
                'guard_delete' => [],
            ],
            'payment-methods' => [
                'model' => Models\PaymentMethod::class, 'title' => 'Metode Pembayaran', 'singular' => 'metode pembayaran', 'group' => 'Penjualan',
                'description' => 'Cara bayar di kasir & invoice. Metode non-tunai dapat diwajibkan mengisi nomor referensi.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'OVO', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'OVO', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'type', 'label' => 'Jenis', 'type' => 'select', 'options' => 'payment_types', 'rules' => ['required', Rule::in(['cash', 'bank_transfer', 'qris', 'card', 'ewallet', 'credit', 'other'])]],
                    ['name' => 'cash_account_id', 'label' => 'Masuk ke akun kas/bank', 'type' => 'select', 'options' => 'cash_accounts', 'help' => 'Uang dari metode ini tercatat di akun tersebut. Kosongkan untuk Tempo/Piutang.', 'rules' => ['nullable', 'integer']],
                    ['name' => 'requires_reference', 'label' => 'Wajib isi no. referensi', 'type' => 'boolean', 'rules' => ['boolean']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [],
            ],
            'cash-accounts' => [
                'model' => Models\CashAccount::class, 'title' => 'Akun Kas & Bank', 'singular' => 'akun kas', 'group' => 'Keuangan',
                'description' => 'Tempat uang disimpan: kas toko, laci kasir, rekening bank, e-wallet. Saldo hanya berubah lewat transaksi.',
                'view' => 'finance.view', 'manage' => 'settings.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'BCA', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Rekening BCA Toko', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'type', 'label' => 'Jenis', 'type' => 'select', 'options' => 'cash_types', 'rules' => ['required', Rule::in(['cash', 'bank', 'ewallet'])]],
                    ['name' => 'bank_name', 'label' => 'Nama bank', 'type' => 'text', 'placeholder' => 'BCA', 'rules' => ['nullable', 'string', 'max:60']],
                    ['name' => 'account_number', 'label' => 'No. rekening', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:40']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [['cash_transactions', 'cash_account_id']],
            ],
            'expense-categories' => [
                'model' => Models\ExpenseCategory::class, 'title' => 'Kategori Biaya', 'singular' => 'kategori biaya', 'group' => 'Keuangan',
                'description' => 'Jenis pengeluaran (gaji, listrik, sewa, …). Setiap kategori tercatat ke akun beban di bagan akun.',
                'view' => 'finance.view', 'manage' => 'finance.journal', 'search' => ['name'],
                'fields' => [
                    ['name' => 'name', 'label' => 'Nama kategori', 'type' => 'text', 'placeholder' => 'Iuran kebersihan', 'rules' => ['required', 'string', 'max:100'], 'unique' => true],
                    ['name' => 'account_id', 'label' => 'Akun beban', 'type' => 'select', 'options' => 'expense_accounts', 'rules' => ['required', 'integer']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [['cash_vouchers', 'expense_category_id']],
            ],
            'label-papers' => [
                'model' => Models\LabelPaper::class, 'title' => 'Ukuran Kertas Label', 'singular' => 'ukuran kertas', 'group' => 'Produk',
                'description' => 'Ukuran label barcode (roll printer label / A4) dan label rak harga. Dipakai di halaman Cetak Label Barcode.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => '001', 'rules' => ['required', 'string', 'max:20', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama ukuran', 'type' => 'text', 'placeholder' => 'SATO CG408 - Roll 3 kolom', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'type', 'label' => 'Tipe kertas', 'type' => 'select', 'options' => 'label_types', 'default' => 'barcode', 'rules' => ['required', 'in:barcode,shelf']],
                    ['name' => 'label_width', 'label' => 'Lebar 1 label (mm)', 'type' => 'number', 'placeholder' => '33', 'rules' => ['required', 'numeric', 'min:10', 'max:300']],
                    ['name' => 'label_height', 'label' => 'Tinggi 1 label (mm)', 'type' => 'number', 'placeholder' => '15', 'rules' => ['required', 'numeric', 'min:8', 'max:300']],
                    ['name' => 'columns', 'label' => 'Jumlah kolom', 'type' => 'number', 'placeholder' => '3', 'default' => 1, 'help' => 'Label per baris pada kertas', 'rules' => ['required', 'integer', 'min:1', 'max:10']],
                    ['name' => 'gap', 'label' => 'Jarak antar label (mm)', 'type' => 'number', 'default' => 1, 'rules' => ['required', 'numeric', 'min:0', 'max:20']],
                    ['name' => 'margin', 'label' => 'Margin kertas (mm)', 'type' => 'number', 'default' => 1, 'rules' => ['required', 'numeric', 'min:0', 'max:30']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
            ],
            'pos-terminals' => [
                'model' => Models\PosTerminal::class, 'title' => 'Terminal Kasir', 'singular' => 'terminal kasir', 'group' => 'Penjualan',
                'description' => 'Meja/komputer kasir per cabang. Saat buka kasir, gudang & laci kas mengikuti terminal; satu terminal hanya dipakai satu sesi.',
                'view' => 'master.view', 'manage' => 'master.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'KSR-01', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Kasir depan 1', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'branch_id', 'label' => 'Cabang', 'type' => 'select', 'options' => 'branches', 'rules' => ['nullable', 'integer']],
                    ['name' => 'warehouse_id', 'label' => 'Gudang (stok berkurang dari sini)', 'type' => 'select', 'options' => 'warehouses', 'rules' => ['required', 'integer']],
                    ['name' => 'cash_account_id', 'label' => 'Laci kas', 'type' => 'select', 'options' => 'cash_accounts', 'rules' => ['required', 'integer']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [['pos_sessions', 'pos_terminal_id']],
            ],
            'branches' => [
                'model' => Models\Branch::class, 'title' => 'Cabang', 'singular' => 'cabang', 'group' => 'Gudang',
                'description' => 'Outlet/cabang usaha. Setiap cabang dapat memiliki satu atau lebih gudang.',
                'view' => 'warehouse.view', 'manage' => 'warehouse.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'CBG01', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama Cabang', 'type' => 'text', 'placeholder' => 'Cabang Sudirman', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'address', 'label' => 'Alamat', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:255']],
                    ['name' => 'phone', 'label' => 'Telepon', 'type' => 'text', 'placeholder' => '0812xxxxxxx', 'rules' => ['nullable', 'string', 'max:30']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [['warehouses', 'branch_id'], ['users', 'branch_id']],
            ],
            'warehouses' => [
                'model' => Models\Warehouse::class, 'title' => 'Gudang', 'singular' => 'gudang', 'group' => 'Gudang',
                'where' => ['is_transit' => false], // gudang virtual transit dikelola sistem
                'description' => 'Lokasi penyimpanan stok. Gudang hanya dapat dihapus jika belum memiliki transaksi.',
                'view' => 'warehouse.view', 'manage' => 'warehouse.manage', 'search' => ['code', 'name'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'GD02', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama Gudang', 'type' => 'text', 'placeholder' => 'Gudang Belakang', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'branch_id', 'label' => 'Cabang', 'type' => 'select', 'options' => 'branches', 'rules' => ['nullable', 'integer']],
                    ['name' => 'address', 'label' => 'Alamat', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:255']],
                    ['name' => 'pic_name', 'label' => 'Penanggung Jawab', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:100']],
                    ['name' => 'is_default', 'label' => 'Gudang default', 'type' => 'boolean', 'rules' => ['boolean'], 'single_true' => true],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                // tabel stok ditambahkan pada Phase 2; pengecekan dilewati bila tabel belum ada
                'guard_delete' => [['stock_movements', 'warehouse_id']],
            ],
            'employees' => [
                'model' => Models\Employee::class, 'title' => 'Pegawai & Salesman', 'singular' => 'pegawai', 'group' => 'Kontak',
                'description' => 'Data pegawai. Tandai sebagai salesman untuk laporan penjualan per salesman.',
                'view' => 'employee.view', 'manage' => 'employee.manage', 'search' => ['code', 'name', 'phone'],
                'fields' => [
                    ['name' => 'code', 'label' => 'Kode', 'type' => 'text', 'placeholder' => 'PEG001', 'rules' => ['required', 'string', 'max:30', 'alpha_dash'], 'unique' => true, 'uppercase' => true],
                    ['name' => 'name', 'label' => 'Nama', 'type' => 'text', 'placeholder' => 'Budi Santoso', 'rules' => ['required', 'string', 'max:100']],
                    ['name' => 'phone', 'label' => 'Telepon', 'type' => 'text', 'placeholder' => '0812xxxxxxx', 'rules' => ['nullable', 'string', 'max:30']],
                    ['name' => 'address', 'label' => 'Alamat', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:255']],
                    ['name' => 'is_salesman', 'label' => 'Salesman', 'type' => 'boolean', 'rules' => ['boolean']],
                    ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
                ],
                'guard_delete' => [['customers', 'salesman_id']],
            ],
        ];
    }

    public static function get(string $key): array
    {
        $def = self::all()[$key] ?? abort(404);
        $def['key'] = $key;

        return $def;
    }
}
