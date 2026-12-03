<?php

/*
| Nilai default pengaturan bisnis (diadopsi dari pengaturan Beecloud). Disimpan per bisnis di tabel business_settings.
| Setiap entri: [group, label, keterangan, tipe, default]
*/

return [
    // Umum
    'auto_number' => true,
    'price_includes_tax' => false,
    'use_channel' => false,
    'use_serial_number' => false,
    'require_salesman' => false,
    'require_channel' => false,
    'default_period_days_list' => 7,
    'default_period_days_report' => 30,
    'default_period_days_dashboard' => 30,
    'rounding_enabled' => false,
    'rounding_unit' => 100,
    'default_tax_rate' => 11,
    // Persediaan
    'allow_negative_stock' => false,
    'show_warehouse_per_line' => false,
    'inventory_approval' => true,
    'low_stock_alert' => true,
    // Kas
    'allow_negative_cash' => false,
    'expense_approval' => false,
    'expense_approval_threshold' => 1000000,
    // Bukti transaksi: wajib lampirkan bukti (foto/gambar) untuk transaksi yang dicatat manual
    'proof_required' => true,
    // Pembelian
    'purchase_approval' => false,
    'sales_order_approval' => false,
    'loyalty_enabled' => false,
    'loyalty_earn_per' => 10000,
    'loyalty_point_value' => 100,
    'loyalty_min_redeem' => 0,
    'scale_barcode_enabled' => false,
    'scale_barcode_prefix' => '20,21,22,23,24,25,26,27,28,29',
    'scale_barcode_plu_length' => 5,
    'scale_barcode_mode' => 'weight',
    'pos_offline_enabled' => true,
    'sales_order_approval_threshold' => 0,
    'purchase_allow_zero_price' => false,
    'supplier_default_term_type' => 'credit',
    'supplier_default_term_days' => 14,
    'payable_aging_ranges' => [30, 60, 90],
    // Penjualan
    'sale_allow_zero_price' => false,
    'customer_default_term_type' => 'cash',
    'customer_default_term_days' => 14,
    'receivable_aging_ranges' => [30, 60, 90],
    'confirm_manual_price_change' => true,
    // POS
    'pos_merge_same_item' => true,
    'pos_default_opening_cash' => 0,
    'pos_require_opening_cash' => true,
    'pos_blind_closing' => false,
    'pos_require_reference_non_cash' => true,
    'pos_auto_print' => true,
    // Struk
    'receipt_paper' => '80mm',
    'receipt_header' => '',
    'receipt_footer' => 'Terima kasih atas kunjungan Anda',
    'receipt_show_logo' => true,
    'receipt_show_qr' => true,
];
