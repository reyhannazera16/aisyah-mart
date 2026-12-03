<?php

/*
| Definisi permission (modul.aksi) dan role default.
| Semua route dilindungi middleware `can:<permission>`; frontend hanya memakai daftar ini untuk menyembunyikan menu.
*/

return [
    'permissions' => [
        'dashboard' => ['dashboard.view' => 'Lihat dashboard', 'dashboard.financial' => 'Lihat angka keuangan di dashboard'],
        'product' => ['product.view' => 'Lihat produk', 'product.create' => 'Tambah produk', 'product.update' => 'Ubah produk', 'product.delete' => 'Hapus/nonaktifkan produk', 'product.view_cost' => 'Lihat HPP & harga beli', 'product.update_price' => 'Ubah harga jual'],
        'master' => ['master.view' => 'Lihat data master', 'master.manage' => 'Kelola kategori, merek, satuan, level harga, channel, metode bayar, proyek, departemen, tag'],
        'warehouse' => ['warehouse.view' => 'Lihat gudang & cabang', 'warehouse.manage' => 'Kelola gudang & cabang'],
        'supplier' => ['supplier.view' => 'Lihat supplier', 'supplier.manage' => 'Kelola supplier'],
        'customer' => ['customer.view' => 'Lihat pelanggan', 'customer.manage' => 'Kelola pelanggan'],
        'employee' => ['employee.view' => 'Lihat pegawai/salesman', 'employee.manage' => 'Kelola pegawai/salesman'],
        'inventory' => ['inventory.view' => 'Lihat stok & kartu stok', 'inventory.stock_in' => 'Catat barang masuk', 'inventory.stock_out' => 'Catat barang keluar', 'inventory.transfer' => 'Buat transfer stok', 'inventory.transfer_approve' => 'Setujui transfer stok', 'inventory.opname' => 'Input stock opname', 'inventory.opname_approve' => 'Setujui stock opname', 'inventory.void' => 'Batalkan transaksi stok', 'inventory.allow_negative' => 'Izinkan stok negatif'],
        'purchase' => ['purchase.view' => 'Lihat pembelian', 'purchase.create' => 'Buat PO/penerimaan/faktur', 'purchase.approve' => 'Setujui PO', 'purchase.void' => 'Batalkan pembelian', 'purchase.return' => 'Retur pembelian', 'purchase.request' => 'Buat permintaan pembelian', 'purchase.consignment' => 'Kelola barang titipan (konsinyasi)'],
        'production' => ['production.view' => 'Lihat produksi & resep', 'production.manage' => 'Kelola resep & produksi'],
        'asset' => ['asset.view' => 'Lihat aset tetap', 'asset.manage' => 'Kelola aset tetap & penyusutan'],
        'sale' => ['sale.view' => 'Lihat penjualan', 'sale.create' => 'Buat penjualan', 'sale.pos' => 'Akses kasir POS', 'sale.discount' => 'Beri diskon manual', 'sale.void' => 'Batalkan penjualan', 'sale.return' => 'Retur penjualan', 'promo.manage' => 'Kelola promosi', 'sale.order' => 'Kelola penawaran, sales order & pengiriman', 'sale.approve' => 'Setujui Sales Order', 'sale.pos_cash' => 'Kas masuk/keluar di kasir', 'sale.pos_monitor' => 'Pantau & tutup semua sesi kasir'],
        'receipt' => ['receipt.view' => 'Lihat & scan resi', 'receipt.print' => 'Cetak resi/invoice', 'receipt.update_status' => 'Ubah status resi'],
        'finance' => ['finance.view' => 'Lihat kas/bank', 'finance.expense' => 'Catat biaya', 'finance.expense_approve' => 'Setujui biaya', 'finance.payment' => 'Catat pembayaran/penerimaan', 'finance.journal' => 'Jurnal umum', 'finance.close_period' => 'Tutup buku'],
        'report' => ['report.view' => 'Lihat laporan operasional', 'report.financial' => 'Lihat laporan keuangan & laba', 'report.export' => 'Export laporan', 'report.query' => 'Query data bebas (pilih tabel & kolom, tanpa SQL)'],
        'user' => ['user.view' => 'Lihat pengguna', 'user.manage' => 'Kelola pengguna & role'],
        'proof' => ['proof.view' => 'Lihat bukti transaksi', 'proof.upload' => 'Unggah bukti transaksi', 'proof.verify' => 'Verifikasi & tautkan bukti transaksi'],
        'audit' => ['audit.view' => 'Lihat audit log'],
        'settings' => ['settings.view' => 'Lihat pengaturan', 'settings.manage' => 'Ubah pengaturan', 'settings.costing' => 'Ubah metode HPP', 'backup.manage' => 'Kelola backup', 'system.monitor' => 'Lihat kesehatan sistem'],
    ],

    // '*' = semua permission
    'roles' => [
        'super_admin' => ['label' => 'Super Administrator', 'description' => 'Akses penuh termasuk konfigurasi kritis', 'permissions' => ['*']],
        'admin' => ['label' => 'Administrator', 'description' => 'Mengelola seluruh operasional', 'permissions' => ['*', '!settings.costing', '!backup.manage']],
        'owner' => ['label' => 'Owner', 'description' => 'Melihat seluruh laporan dan konfigurasi bisnis', 'permissions' => [
            'dashboard.*', 'product.view', 'product.view_cost', 'master.view', 'warehouse.view', 'supplier.view', 'customer.view', 'employee.view',
            'inventory.view', 'inventory.transfer_approve', 'inventory.opname_approve', 'purchase.view', 'purchase.approve', 'sale.view', 'sale.approve', 'receipt.view',
            'finance.view', 'finance.expense_approve', 'report.*', 'user.view', 'audit.view', 'settings.view', 'settings.manage', 'system.monitor', 'proof.*', 'production.view', 'asset.view', 'sale.pos_monitor',
        ]],
        'manager' => ['label' => 'Manager', 'description' => 'Mengawasi operasional & menyetujui transaksi', 'permissions' => [
            'dashboard.*', 'product.*', 'master.*', 'warehouse.*', 'supplier.*', 'customer.*', 'employee.view', 'inventory.*', '!inventory.allow_negative',
            'purchase.*', 'sale.*', 'receipt.*', 'finance.view', 'finance.expense', 'report.*', 'user.view', 'proof.*', 'production.*', 'asset.view',
        ]],
        'finance' => ['label' => 'Finance', 'description' => 'Mengelola transaksi keuangan', 'permissions' => [
            'dashboard.*', 'product.view', 'product.view_cost', 'supplier.view', 'customer.view', 'purchase.view', 'sale.view', 'receipt.view',
            'finance.*', '!finance.close_period', 'report.*', 'proof.*', 'asset.*', 'master.view', 'sale.pos_monitor',
        ]],
        'inventory_staff' => ['label' => 'Staff Inventory', 'description' => 'Mengelola barang dan stok', 'permissions' => [
            'dashboard.view', 'product.view', 'product.create', 'product.update', 'master.view', 'warehouse.view', 'supplier.view',
            'inventory.view', 'inventory.stock_in', 'inventory.stock_out', 'inventory.transfer', 'inventory.opname', 'receipt.view', 'report.view', 'proof.view', 'proof.upload', 'proof.verify', 'production.*', 'purchase.request',
        ]],
        'purchasing_staff' => ['label' => 'Staff Pembelian', 'description' => 'Mengelola pembelian dan supplier', 'permissions' => [
            'dashboard.view', 'product.view', 'product.view_cost', 'master.view', 'supplier.*', 'warehouse.view', 'inventory.view',
            'purchase.view', 'purchase.create', 'purchase.return', 'purchase.request', 'purchase.consignment', 'report.view', 'proof.view', 'proof.upload', 'proof.verify',
        ]],
        'sales' => ['label' => 'Staff Sales', 'description' => 'Membuat penawaran, Sales Order & faktur; SO besar menunggu persetujuan', 'permissions' => [
            'dashboard.view', 'product.view', 'customer.view', 'customer.manage', 'sale.view', 'sale.create', 'sale.order', 'receipt.view', 'inventory.view', 'proof.view', 'proof.upload',
        ]],
        // area "kasir": hanya bekerja di layar kasir (sidebar kasir, langsung masuk ke kasir saat login)
        'cashier_supervisor' => ['label' => 'Kepala Kasir', 'area' => 'kasir', 'description' => 'Mengawasi kasir: diskon, batal & retur transaksi, pantau dan tutup semua sesi kasir', 'permissions' => [
            'dashboard.view', 'product.view', 'customer.view', 'customer.manage', 'sale.view', 'sale.create', 'sale.pos', 'sale.pos_cash', 'sale.pos_monitor',
            'sale.discount', 'sale.void', 'sale.return', 'receipt.*', 'proof.view', 'proof.upload',
        ]],
        'cashier' => ['label' => 'Kasir', 'area' => 'kasir', 'description' => 'Melayani pembeli di layar kasir', 'permissions' => [
            'dashboard.view', 'product.view', 'customer.view', 'customer.manage', 'sale.view', 'sale.create', 'sale.pos', 'sale.pos_cash', 'receipt.view', 'receipt.print',
        ]],
        'auditor' => ['label' => 'Auditor / Viewer', 'description' => 'Hanya melihat laporan sesuai izin', 'permissions' => [
            'dashboard.*', 'product.view', 'product.view_cost', 'master.view', 'warehouse.view', 'supplier.view', 'customer.view', 'inventory.view',
            'purchase.view', 'sale.view', 'receipt.view', 'finance.view', 'report.view', 'report.financial', 'audit.view', 'proof.view', 'production.view', 'asset.view',
        ]],
    ],
];
