import { type NavGroup } from '@/types';
import {
    Activity,
    ArrowLeftRight,
    BarChart3,
    BookOpenCheck,
    Boxes,
    Building2,
    Calculator,
    DatabaseZap,
    Factory,
    LayoutDashboard,
    Package,
    PackageMinus,
    PackagePlus,
    ReceiptText,
    ScanText,
    ScrollText,
    Settings,
    ShoppingBag,
    ShoppingCart,
    Truck,
    Users,
    UsersRound,
    Wallet,
} from 'lucide-react';

/**
 * Struktur menu utama (15 menu). Menu dengan `soon` sudah direncanakan di roadmap (Phase 2–5)
 * dan akan aktif ketika modulnya selesai — ditampilkan non-klik agar tidak ada tombol palsu.
 */
export const navigation: NavGroup[] = [
    {
        title: 'Utama',
        items: [{ title: 'Dashboard', url: '/dashboard', icon: LayoutDashboard, permission: 'dashboard.view' }],
    },
    {
        title: 'Transaksi',
        items: [
            {
                title: 'Penjualan',
                url: '/sales',
                icon: ShoppingCart,
                permission: ['sale.view', 'sale.pos'],
                children: [
                    { title: 'Kasir (POS)', url: '/pos', permission: 'sale.pos' },
                    { title: 'Daftar Penjualan', url: '/sales', permission: 'sale.view' },
                    { title: 'Buat Invoice', url: '/sales/create', permission: 'sale.create' },
                    { title: 'Penawaran', url: '/sales-docs/quotations', permission: 'sale.view' },
                    { title: 'Sales Order', url: '/sales-docs/orders', permission: 'sale.view' },
                    { title: 'Pengiriman (DO)', url: '/deliveries', permission: 'sale.view' },
                    { title: 'Sesi Kasir', url: '/pos/sessions', permission: 'sale.view' },
                    { title: 'Terminal Kasir', url: '/master/pos-terminals', permission: 'master.view' },
                    { title: 'Status Terminal', url: '/pos/terminals', permission: ['sale.pos_monitor', 'finance.view'] },
                    { title: 'Retur Penjualan', url: '/sales-returns', permission: 'sale.view' },
                    { title: 'Promosi', url: '/promotions', permission: 'sale.view' },
                ],
            },
            {
                title: 'Pembelian',
                url: '/purchases/orders',
                icon: ShoppingBag,
                permission: 'purchase.view',
                children: [
                    { title: 'Permintaan Pembelian', url: '/purchases/requests', permission: 'purchase.view' },
                    { title: 'Purchase Order', url: '/purchases/orders', permission: 'purchase.view' },
                    { title: 'Penerimaan Barang', url: '/purchases/receipts', permission: 'purchase.view' },
                    { title: 'Faktur & Hutang', url: '/purchases/invoices', permission: 'purchase.view' },
                    { title: 'Retur Pembelian', url: '/purchase-returns', permission: 'purchase.view' },
                    { title: 'Konsinyasi (Titipan)', url: '/purchases/consignments', permission: 'purchase.view' },
                ],
            },
            {
                title: 'Inventory',
                url: '/inventory',
                icon: ArrowLeftRight,
                permission: 'inventory.view',
                children: [
                    { title: 'Stok Barang', url: '/inventory', permission: 'inventory.view' },
                    { title: 'Barang Masuk', url: '/inventory/in', permission: 'inventory.view' },
                    { title: 'Barang Keluar', url: '/inventory/out', permission: 'inventory.view' },
                    { title: 'Transfer Gudang', url: '/inventory/transfers', permission: 'inventory.view' },
                    { title: 'Permintaan Barang', url: '/inventory/requests', permission: 'inventory.view' },
                    { title: 'Stock Opname', url: '/inventory/opnames', permission: 'inventory.view' },
                    { title: 'Riwayat Keluar-Masuk', url: '/inventory/movements', permission: 'inventory.view' },
                    { title: 'Analisa Stok', url: '/inventory/analysis', permission: 'inventory.view' },
                    { title: 'Nomor Seri', url: '/inventory/serials', permission: 'inventory.view' },
                    { title: 'Riwayat HPP', url: '/inventory/cost-history', permission: 'product.view_cost' },
                ],
            },
            { title: 'Bukti Transaksi', url: '/proofs', icon: ScanText, permission: 'proof.view' },
            {
                title: 'Produksi',
                url: '/production',
                icon: Factory,
                permission: 'production.view',
                children: [
                    { title: 'Produksi', url: '/production', permission: 'production.view' },
                    { title: 'Resep (BOM)', url: '/production/boms', permission: 'production.view' },
                ],
            },
            {
                title: 'Resi & Invoice',
                url: '/receipts',
                icon: ReceiptText,
                permission: 'receipt.view',
                children: [
                    { title: 'Daftar Resi', url: '/receipts', permission: 'receipt.view' },
                    { title: 'Scan Resi', url: '/receipts/scan', permission: 'receipt.view' },
                ],
            },
        ],
    },
    {
        title: 'Data Master',
        items: [
            {
                title: 'Produk',
                url: '/products',
                icon: Package,
                permission: 'product.view',
                children: [
                    { title: 'Daftar Produk', url: '/products', permission: 'product.view' },
                    { title: 'Kategori', url: '/master/categories', permission: 'master.view' },
                    { title: 'Merek', url: '/master/brands', permission: 'master.view' },
                    { title: 'Satuan', url: '/master/units', permission: 'master.view' },
                    { title: 'Level Harga', url: '/master/price-levels', permission: 'master.view' },
                    { title: 'Cetak Label Barcode', url: '/products-labels', permission: 'product.view' },
                    { title: 'Ukuran Kertas Label', url: '/master/label-papers', permission: 'master.view' },
                ],
            },
            {
                title: 'Gudang',
                url: '/master/warehouses',
                icon: Building2,
                permission: 'warehouse.view',
                children: [
                    { title: 'Gudang', url: '/master/warehouses', permission: 'warehouse.view' },
                    { title: 'Cabang', url: '/master/branches', permission: 'warehouse.view' },
                ],
            },
            { title: 'Supplier', url: '/partners/suppliers', icon: Truck, permission: 'supplier.view' },
            {
                title: 'Pelanggan',
                url: '/partners/customers',
                icon: UsersRound,
                permission: 'customer.view',
                children: [
                    { title: 'Daftar Pelanggan', url: '/partners/customers', permission: 'customer.view' },
                    { title: 'Pegawai & Salesman', url: '/master/employees', permission: 'employee.view' },
                    { title: 'Channel Penjualan', url: '/master/channels', permission: 'master.view' },
                    { title: 'Metode Pembayaran', url: '/master/payment-methods', permission: 'master.view' },
                ],
            },
        ],
    },
    {
        title: 'Keuangan & Analisa',
        items: [
            {
                title: 'Keuangan',
                url: '/finance',
                icon: Wallet,
                permission: 'finance.view',
                children: [
                    { title: 'Ringkasan Kas & Bank', url: '/finance', permission: 'finance.view' },
                    { title: 'Biaya & Kas Lainnya', url: '/finance/vouchers', permission: 'finance.view' },
                    { title: 'Penerimaan Piutang', url: '/finance/receipts', permission: 'finance.view' },
                    { title: 'Pembayaran Hutang', url: '/finance/payments', permission: 'finance.view' },
                    { title: 'Uang Muka (DP)', url: '/finance/down-payments', permission: 'finance.view' },
                    { title: 'Cek & Giro', url: '/finance/giros', permission: 'finance.view' },
                    { title: 'Nota Potong', url: '/finance/notes', permission: 'finance.view' },
                    { title: 'Transaksi Berulang', url: '/finance/recurring', permission: 'finance.view' },
                    { title: 'Rekonsiliasi Bank', url: '/finance/reconciliations', permission: 'finance.view' },
                    { title: 'Umur Piutang', url: '/finance/aging/receivable', permission: 'finance.view' },
                    { title: 'Umur Hutang', url: '/finance/aging/payable', permission: 'finance.view' },
                    { title: 'Akun Kas & Bank', url: '/master/cash-accounts', permission: 'finance.view' },
                    { title: 'Kategori Biaya', url: '/master/expense-categories', permission: 'finance.view' },
                    { title: 'Proyek', url: '/master/projects', permission: 'master.view' },
                    { title: 'Departemen', url: '/master/departments', permission: 'master.view' },
                    { title: 'Tag Transaksi', url: '/master/tags', permission: 'master.view' },
                ],
            },
            {
                title: 'Akuntansi',
                url: '/accounting/profit-loss',
                icon: BookOpenCheck,
                permission: ['report.financial', 'finance.view', 'asset.view'],
                children: [
                    { title: 'Laba Rugi', url: '/accounting/profit-loss', permission: 'report.financial' },
                    { title: 'Neraca', url: '/accounting/balance-sheet', permission: 'report.financial' },
                    { title: 'Arus Kas', url: '/accounting/cashflow', permission: 'report.financial' },
                    { title: 'Neraca Saldo', url: '/accounting/trial-balance', permission: 'report.financial' },
                    { title: 'Neraca Lajur', url: '/reports/ledger-worksheet', permission: 'report.financial' },
                    { title: 'Buku Besar', url: '/accounting/ledger', permission: 'report.financial' },
                    { title: 'Jurnal Umum', url: '/accounting/journals', permission: 'report.financial' },
                    { title: 'Laporan PPN', url: '/accounting/tax', permission: 'report.financial' },
                    { title: 'Aset Tetap', url: '/finance/assets', permission: 'asset.view' },
                    { title: 'Bagan Akun', url: '/accounting/accounts', permission: 'finance.view' },
                    { title: 'Tutup Buku', url: '/accounting/closing', permission: 'finance.view' },
                ],
            },
            {
                title: 'HPP & Profit',
                url: '/reports/sales-by-product',
                icon: Calculator,
                permission: ['report.financial', 'product.view_cost'],
                children: [
                    { title: 'Laba per Produk', url: '/reports/sales-by-product', permission: 'report.financial' },
                    { title: 'Laba per Faktur', url: '/reports/sales-by-invoice', permission: 'report.financial' },
                    { title: 'Laba per Kategori', url: '/reports/sales-by-category', permission: 'report.financial' },
                    { title: 'Laba per Proyek', url: '/reports/project-profit', permission: 'report.financial' },
                    { title: 'Laba per Departemen', url: '/reports/department-profit', permission: 'report.financial' },
                    { title: 'Nilai Persediaan', url: '/reports/stock-position', permission: 'product.view_cost' },
                    { title: 'Riwayat HPP', url: '/inventory/cost-history', permission: 'product.view_cost' },
                ],
            },
            { title: 'Laporan', url: '/reports', icon: BarChart3, permission: ['report.view', 'report.financial'] },
            { title: 'Query Data', url: '/query', icon: DatabaseZap, permission: 'report.query' },
        ],
    },
    {
        title: 'Sistem',
        items: [
            {
                title: 'Pengguna',
                url: '/admin/users',
                icon: Users,
                permission: 'user.view',
                children: [
                    { title: 'Daftar Pengguna', url: '/admin/users', permission: 'user.view' },
                    { title: 'Role & Hak Akses', url: '/admin/roles', permission: 'user.view' },
                    { title: 'Pengaturan Sidebar', url: '/admin/sidebar', permission: 'user.view' },
                ],
            },
            { title: 'Audit Log', url: '/admin/audit-logs', icon: ScrollText, permission: 'audit.view' },
            { title: 'Kesehatan Sistem', url: '/admin/system', icon: Activity, permission: 'system.monitor' },
            { title: 'Pengaturan', url: '/admin/settings', icon: Settings, permission: 'settings.view' },
        ],
    },
];

/**
 * Sidebar mode kasir: hanya menu yang dipakai saat melayani pembeli.
 * Dipakai hanya oleh peran area kasir (Kasir, Kepala Kasir); back office tidak pernah melihat sidebar ini.
 */
export const cashierNavigation: NavGroup[] = [
    {
        title: 'Kasir',
        items: [
            { title: 'Layar Kasir', url: '/pos', icon: ShoppingCart, permission: 'sale.pos' },
            { title: 'Transaksi Kasir', url: '/sales?source=pos', icon: ReceiptText, permission: 'sale.view' },
            { title: 'Sesi & Setoran', url: '/pos/sessions', icon: Wallet, permission: ['sale.view', 'sale.pos'] },
        ],
    },
    {
        title: 'Bantuan Kasir',
        items: [
            { title: 'Cek Harga & Stok', url: '/products', icon: Package, permission: 'product.view' },
            { title: 'Pelanggan & Member', url: '/partners/customers', icon: UsersRound, permission: 'customer.view' },
            { title: 'Resi Pengiriman', url: '/receipts', icon: Truck, permission: 'receipt.view' },
            { title: 'Bukti Transaksi', url: '/proofs', icon: ScanText, permission: 'proof.view' },
        ],
    },
];

export const quickActions = [
    { title: 'Buka Kasir (POS)', url: '/pos', icon: ShoppingCart, permission: 'sale.pos' },
    { title: 'Buat PO Pembelian', url: '/purchases/orders/create', icon: ShoppingBag, permission: 'purchase.create' },
    { title: 'Catat Barang Masuk', url: '/inventory/in/create', icon: PackagePlus, permission: 'inventory.stock_in' },
    { title: 'Catat Barang Keluar', url: '/inventory/out/create', icon: PackageMinus, permission: 'inventory.stock_out' },
    { title: 'Tambah Produk', url: '/products/create', icon: Boxes, permission: 'product.create' },
    { title: 'Tambah Supplier', url: '/partners/suppliers?new=1', icon: Truck, permission: 'supplier.manage' },
    { title: 'Tambah Pelanggan', url: '/partners/customers?new=1', icon: UsersRound, permission: 'customer.manage' },
    { title: 'Tambah Pengguna', url: '/admin/users?new=1', icon: Users, permission: 'user.manage' },
];
