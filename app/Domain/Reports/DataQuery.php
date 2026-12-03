<?php

namespace App\Domain\Reports;

use App\Domain\Support\CurrentBusiness;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Query data bebas yang aman (pengganti "Query Lain-lain" Beecloud yang memakai SQL mentah).
 *
 * Pengguna memilih kumpulan data, kolom, filter, pengelompokan & ringkasan — tidak menulis SQL.
 * Semua ekspresi SQL berasal dari definisi di kelas ini; masukan pengguna hanya berupa kunci yang
 * dicocokkan ke daftar putih dan nilai filter yang di-bind sebagai parameter. Setiap query selalu
 * dibatasi ke bisnis aktif, dan kolom HPP/laba/nilai stok mengikuti izin seperti di laporan.
 */
class DataQuery
{
    public const OPS = ['=' => 'sama dengan', '!=' => 'tidak sama dengan', '>' => 'lebih dari', '>=' => 'minimal', '<' => 'kurang dari', '<=' => 'maksimal',
        'contains' => 'mengandung', 'starts' => 'diawali', 'empty' => 'kosong', 'not_empty' => 'tidak kosong'];

    public const AGGREGATES = ['sum' => 'Jumlah', 'avg' => 'Rata-rata', 'min' => 'Terkecil', 'max' => 'Terbesar', 'count' => 'Banyaknya'];

    public const MAX_ROWS = 5000;

    private const COST = 'product.view_cost';

    private const PROFIT = 'report.financial';

    /** @return array<string, array{label:string, perm:string, from:string, scope:string, joins:list<array>, columns:array<string, array>}> */
    private static function definitions(): array
    {
        $month = fn (string $c) => "DATE_FORMAT({$c}, '%Y-%m')";

        return [
            'sales' => ['label' => 'Penjualan (per faktur)', 'perm' => 'sale.view', 'from' => 'sales as t', 'scope' => 't.business_id',
                'joins' => [['customers as c', 'c.id', 't.customer_id'], ['warehouses as w', 'w.id', 't.warehouse_id'], ['branches as b', 'b.id', 't.branch_id'],
                    ['employees as e', 'e.id', 't.salesman_id'], ['channels as ch', 'ch.id', 't.channel_id'], ['users as u', 'u.id', 't.created_by']],
                'columns' => [
                    'number' => ['t.number', 'No. faktur', 'text'], 'date' => ['t.date', 'Waktu', 'datetime'], 'day' => ['DATE(t.date)', 'Tanggal', 'date'],
                    'month' => [$month('t.date'), 'Bulan', 'text'], 'hour' => ['HOUR(t.date)', 'Jam', 'int'], 'source' => ['t.source', 'Sumber (pos/invoice)', 'text'],
                    'customer' => ["COALESCE(c.name, 'Pelanggan umum')", 'Pelanggan', 'text'], 'warehouse' => ['w.name', 'Gudang', 'text'], 'branch' => ['b.name', 'Cabang', 'text'],
                    'salesman' => ['e.name', 'Salesman', 'text'], 'channel' => ['ch.name', 'Channel', 'text'], 'user' => ['u.name', 'Dibuat oleh', 'text'],
                    'gross' => ['t.gross_amount', 'Bruto', 'money'], 'discount' => ['t.discount_amount + t.line_discount', 'Diskon', 'money'], 'tax' => ['t.tax_amount', 'PPN', 'money'],
                    'total' => ['t.total', 'Total', 'money'], 'paid' => ['t.paid_amount', 'Dibayar', 'money'], 'balance_due' => ['t.balance_due', 'Sisa piutang', 'money'],
                    'cogs' => ['t.cogs_amount', 'HPP', 'money', self::PROFIT], 'profit' => ['t.gross_profit', 'Laba kotor', 'money', self::PROFIT],
                    'payment_status' => ['t.payment_status', 'Status bayar', 'text'], 'status' => ['t.status', 'Status', 'text'],
                ]],
            'sale_items' => ['label' => 'Penjualan (per barang)', 'perm' => 'sale.view', 'from' => 'sale_items as t', 'scope' => 's.business_id',
                'joins' => [['sales as s', 's.id', 't.sale_id', 'inner'], ['products as p', 'p.id', 't.product_id'], ['product_categories as pc', 'pc.id', 'p.category_id'],
                    ['brands as br', 'br.id', 'p.brand_id'], ['units as un', 'un.id', 't.unit_id'], ['customers as c', 'c.id', 's.customer_id'], ['warehouses as w', 'w.id', 's.warehouse_id']],
                'columns' => [
                    'number' => ['s.number', 'No. faktur', 'text'], 'date' => ['s.date', 'Waktu', 'datetime'], 'day' => ['DATE(s.date)', 'Tanggal', 'date'], 'month' => [$month('s.date'), 'Bulan', 'text'],
                    'sku' => ['p.sku', 'Kode produk', 'text'], 'product' => ["TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, '')))", 'Produk', 'text'],
                    'category' => ['pc.name', 'Kategori', 'text'], 'brand' => ['br.name', 'Merek', 'text'], 'unit' => ['un.code', 'Satuan', 'text'],
                    'customer' => ["COALESCE(c.name, 'Pelanggan umum')", 'Pelanggan', 'text'], 'warehouse' => ['w.name', 'Gudang', 'text'],
                    'qty' => ['t.qty', 'Qty', 'qty'], 'base_qty' => ['t.base_qty', 'Qty (satuan dasar)', 'qty'], 'price' => ['t.unit_price', 'Harga', 'money'],
                    'discount' => ['t.discount + t.promo_discount', 'Diskon', 'money'], 'subtotal' => ['t.subtotal', 'Subtotal', 'money'], 'net' => ['t.net_amount', 'Nilai (DPP)', 'money'],
                    'cogs' => ['t.cogs', 'HPP', 'money', self::PROFIT], 'profit' => ['t.net_amount - t.cogs', 'Laba kotor', 'money', self::PROFIT],
                    'returned_qty' => ['t.returned_qty', 'Qty diretur', 'qty'], 'status' => ['s.status', 'Status faktur', 'text'],
                ]],
            'products' => ['label' => 'Produk', 'perm' => 'product.view', 'from' => 'products as t', 'scope' => 't.business_id', 'where_null' => 't.deleted_at',
                'joins' => [['product_categories as pc', 'pc.id', 't.category_id'], ['brands as br', 'br.id', 't.brand_id'], ['units as un', 'un.id', 't.base_unit_id']],
                'columns' => [
                    'sku' => ['t.sku', 'Kode', 'text'], 'name' => ["TRIM(CONCAT(t.name, ' ', COALESCE(t.variant_name, '')))", 'Nama', 'text'], 'type' => ['t.type', 'Tipe', 'text'],
                    'category' => ['pc.name', 'Kategori', 'text'], 'brand' => ['br.name', 'Merek', 'text'], 'unit' => ['un.code', 'Satuan dasar', 'text'],
                    'price' => ['t.selling_price', 'Harga jual', 'money'], 'stock' => ['t.stock_qty', 'Stok', 'qty'], 'min_stock' => ['t.min_stock', 'Stok minimum', 'qty'],
                    'cost' => ['t.current_cost', 'HPP rata-rata', 'money', self::COST], 'last_purchase' => ['t.last_purchase_price', 'Harga beli terakhir', 'money', self::COST],
                    'stock_value' => ['t.stock_value', 'Nilai stok', 'money', self::COST], 'rack' => ['t.rack_location', 'Lokasi rak', 'text'],
                    'active' => ["IF(t.is_active, 'Ya', 'Tidak')", 'Aktif', 'text'], 'in_pos' => ["IF(t.show_in_pos, 'Ya', 'Tidak')", 'Tampil di kasir', 'text'],
                ]],
            'stock' => ['label' => 'Stok per gudang', 'perm' => 'inventory.view', 'from' => 'warehouse_stocks as t', 'scope' => 't.business_id',
                'joins' => [['products as p', 'p.id', 't.product_id', 'inner'], ['warehouses as w', 'w.id', 't.warehouse_id', 'inner'], ['product_categories as pc', 'pc.id', 'p.category_id']],
                'columns' => [
                    'warehouse' => ['w.name', 'Gudang', 'text'], 'sku' => ['p.sku', 'Kode produk', 'text'], 'product' => ["TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, '')))", 'Produk', 'text'],
                    'category' => ['pc.name', 'Kategori', 'text'], 'qty' => ['t.qty', 'Stok', 'qty'], 'min_stock' => ['t.min_stock', 'Stok minimum', 'qty'],
                    'rack' => ['t.rack_location', 'Lokasi rak', 'text'], 'value' => ['t.qty * p.current_cost', 'Nilai stok', 'money', self::COST],
                    'last_movement' => ['t.last_movement_at', 'Mutasi terakhir', 'datetime'],
                ]],
            'customers' => ['label' => 'Pelanggan', 'perm' => 'customer.view', 'from' => 'customers as t', 'scope' => 't.business_id', 'where_null' => 't.deleted_at',
                'joins' => [],
                'columns' => [
                    'code' => ['t.code', 'Kode', 'text'], 'name' => ['t.name', 'Nama', 'text'], 'phone' => ['t.phone', 'Telepon', 'text'], 'city' => ['t.city', 'Kota', 'text'],
                    'term_days' => ['t.term_days', 'Termin (hari)', 'int'], 'credit_limit' => ['t.credit_limit', 'Limit kredit', 'money'], 'points' => ['t.points', 'Poin', 'int'],
                    'receivable' => ["(SELECT COALESCE(SUM(x.balance_due), 0) FROM sales x WHERE x.customer_id = t.id AND x.status = 'posted')", 'Sisa piutang', 'money'],
                    'active' => ["IF(t.is_active, 'Ya', 'Tidak')", 'Aktif', 'text'],
                ]],
            'suppliers' => ['label' => 'Supplier', 'perm' => 'supplier.view', 'from' => 'suppliers as t', 'scope' => 't.business_id', 'where_null' => 't.deleted_at',
                'joins' => [],
                'columns' => [
                    'code' => ['t.code', 'Kode', 'text'], 'name' => ['t.name', 'Nama', 'text'], 'phone' => ['t.phone', 'Telepon', 'text'], 'city' => ['t.city', 'Kota', 'text'],
                    'term_days' => ['t.term_days', 'Termin (hari)', 'int'],
                    'payable' => ["(SELECT COALESCE(SUM(x.balance_due), 0) FROM purchase_invoices x WHERE x.supplier_id = t.id AND x.status = 'posted')", 'Sisa hutang', 'money'],
                    'active' => ["IF(t.is_active, 'Ya', 'Tidak')", 'Aktif', 'text'],
                ]],
            'purchases' => ['label' => 'Pembelian (per faktur)', 'perm' => 'purchase.view', 'from' => 'purchase_invoices as t', 'scope' => 't.business_id',
                'joins' => [['suppliers as sp', 'sp.id', 't.supplier_id']],
                'columns' => [
                    'number' => ['t.number', 'No. faktur', 'text'], 'supplier_invoice' => ['t.supplier_invoice_number', 'No. faktur supplier', 'text'], 'date' => ['t.date', 'Tanggal', 'date'],
                    'month' => [$month('t.date'), 'Bulan', 'text'], 'due_date' => ['t.due_date', 'Jatuh tempo', 'date'], 'supplier' => ['sp.name', 'Supplier', 'text'],
                    'subtotal' => ['t.subtotal', 'Subtotal', 'money'], 'tax' => ['t.tax_amount', 'PPN', 'money'], 'total' => ['t.total', 'Total', 'money'],
                    'paid' => ['t.paid_amount', 'Dibayar', 'money'], 'balance_due' => ['t.balance_due', 'Sisa hutang', 'money'],
                    'payment_status' => ['t.payment_status', 'Status bayar', 'text'], 'status' => ['t.status', 'Status', 'text'],
                ]],
            'cash' => ['label' => 'Mutasi kas & bank', 'perm' => 'finance.view', 'from' => 'cash_transactions as t', 'scope' => 't.business_id',
                'joins' => [['cash_accounts as ca', 'ca.id', 't.cash_account_id'], ['users as u', 'u.id', 't.created_by']],
                'columns' => [
                    'date' => ['t.date', 'Waktu', 'datetime'], 'day' => ['DATE(t.date)', 'Tanggal', 'date'], 'month' => [$month('t.date'), 'Bulan', 'text'],
                    'account' => ['ca.name', 'Akun kas/bank', 'text'], 'direction' => ["IF(t.direction = 'in', 'Masuk', 'Keluar')", 'Arah', 'text'], 'type' => ['t.type', 'Jenis', 'text'],
                    'reference' => ['t.reference_number', 'Referensi', 'text'], 'description' => ['t.description', 'Keterangan', 'text'],
                    'amount' => ['t.amount', 'Jumlah', 'money'], 'in' => ["IF(t.direction = 'in', t.amount, 0)", 'Masuk', 'money'], 'out' => ["IF(t.direction = 'out', t.amount, 0)", 'Keluar', 'money'],
                    'user' => ['u.name', 'Dicatat oleh', 'text'],
                ]],
            'journal' => ['label' => 'Jurnal (baris per akun)', 'perm' => self::PROFIT, 'from' => 'journal_entry_lines as t', 'scope' => 't.business_id',
                'joins' => [['journal_entries as je', 'je.id', 't.journal_entry_id', 'inner'], ['accounts as a', 'a.id', 't.account_id', 'inner']],
                'columns' => [
                    'number' => ['je.number', 'No. jurnal', 'text'], 'date' => ['t.date', 'Tanggal', 'date'], 'month' => [$month('t.date'), 'Bulan', 'text'],
                    'source' => ['je.source', 'Sumber', 'text'], 'reference' => ['je.reference_number', 'Referensi', 'text'], 'description' => ['je.description', 'Keterangan', 'text'],
                    'account_code' => ['a.code', 'Kode akun', 'text'], 'account' => ['a.name', 'Akun', 'text'], 'account_type' => ['a.type', 'Tipe akun', 'text'],
                    'debit' => ['t.debit', 'Debit', 'money'], 'credit' => ['t.credit', 'Kredit', 'money'], 'memo' => ['t.memo', 'Memo', 'text'],
                ]],
        ];
    }

    /** Kumpulan data & kolom yang boleh dipakai user ini (untuk pembangun query di layar). */
    public static function catalog(?User $user): array
    {
        $out = [];
        foreach (self::definitions() as $key => $d) {
            if ($user && ! $user->can($d['perm'])) {
                continue;
            }
            $cols = [];
            foreach ($d['columns'] as $ck => $c) {
                if (! isset($c[3]) || ! $user || $user->can($c[3])) {
                    $cols[] = ['key' => $ck, 'label' => $c[1], 'type' => $c[2]];
                }
            }
            $out[] = ['key' => $key, 'label' => $d['label'], 'columns' => $cols];
        }

        return $out;
    }

    /**
     * @param array{dataset:string, columns?:list<string>, filters?:list<array{column:string, op:string, value?:mixed}>, group?:list<string>,
     *     aggregates?:list<array{column:string, fn:string}>, sort?:?string, dir?:?string, limit?:?int} $q
     * @return array{columns: list<array>, rows: list<array>, totals: array, notes: list<string>, truncated: bool}
     */
    public function run(array $q, ?User $user): array
    {
        $def = self::definitions()[$q['dataset'] ?? ''] ?? throw ValidationException::withMessages(['dataset' => 'Pilih kumpulan data.']);
        if ($user && ! $user->can($def['perm'])) {
            throw ValidationException::withMessages(['dataset' => 'Anda tidak punya akses ke data ini.']);
        }
        $allowed = array_filter($def['columns'], fn ($c) => ! isset($c[3]) || ! $user || $user->can($c[3]));
        $col = fn (string $k, string $field = 'columns') => $allowed[$k] ?? throw ValidationException::withMessages([$field => "Kolom \"{$k}\" tidak tersedia."]);

        $b = DB::table($def['from']);
        foreach ($def['joins'] as $j) {
            ($j[3] ?? 'left') === 'inner' ? $b->join($j[0], $j[1], '=', $j[2]) : $b->leftJoin($j[0], $j[1], '=', $j[2]);
        }
        $b->where($def['scope'], CurrentBusiness::id());
        if (isset($def['where_null'])) {
            $b->whereNull($def['where_null']);
        }
        foreach (array_slice($q['filters'] ?? [], 0, 20) as $f) {
            $this->applyFilter($b, $col($f['column'] ?? '', 'filters')[0], (string) ($f['op'] ?? '='), $f['value'] ?? null);
        }

        $group = array_values(array_unique(array_filter($q['group'] ?? [])));
        $aggs = array_slice($q['aggregates'] ?? [], 0, 10);
        $columns = [];
        if ($group !== [] || $aggs !== []) {
            foreach ($group as $k) {
                $c = $col($k, 'group');
                $b->selectRaw("{$c[0]} as `{$k}`")->groupByRaw($c[0]);
                $columns[] = ['key' => $k, 'label' => $c[1], 'type' => $c[2]];
            }
            foreach ($aggs as $a) {
                $fn = $a['fn'] ?? '';
                if (! isset(self::AGGREGATES[$fn])) {
                    throw ValidationException::withMessages(['aggregates' => 'Ringkasan tidak dikenal.']);
                }
                if ($fn === 'count' && ($a['column'] ?? '') === '') {
                    $b->selectRaw('COUNT(*) as `count_all`');
                    $columns[] = ['key' => 'count_all', 'label' => 'Banyaknya baris', 'type' => 'int'];

                    continue;
                }
                $c = $col($a['column'] ?? '', 'aggregates');
                if ($fn !== 'count' && ! in_array($c[2], ['money', 'qty', 'int'], true) && ! in_array($fn, ['min', 'max'], true)) {
                    throw ValidationException::withMessages(['aggregates' => "\"{$c[1]}\" bukan angka, tidak bisa di{$this->verb($fn)}."]);
                }
                $alias = "{$fn}_{$a['column']}";
                $b->selectRaw(strtoupper($fn)."({$c[0]}) as `{$alias}`");
                $columns[] = ['key' => $alias, 'label' => self::AGGREGATES[$fn].' '.mb_strtolower($c[1]), 'type' => $fn === 'count' ? 'int' : $c[2]];
            }
        } else {
            $pick = array_values(array_unique(array_filter($q['columns'] ?? [])));
            if ($pick === []) {
                throw ValidationException::withMessages(['columns' => 'Pilih minimal satu kolom.']);
            }
            foreach (array_slice($pick, 0, 30) as $k) {
                $c = $col($k);
                $b->selectRaw("{$c[0]} as `{$k}`");
                $columns[] = ['key' => $k, 'label' => $c[1], 'type' => $c[2]];
            }
        }

        $sort = (string) ($q['sort'] ?? '');
        if ($sort !== '' && in_array($sort, array_column($columns, 'key'), true)) {
            $b->orderBy($sort, ($q['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc');
        }
        $limit = max(1, min((int) ($q['limit'] ?? 1000), self::MAX_ROWS));
        $rows = $b->limit($limit + 1)->get()->map(fn ($r) => (array) $r)->all();
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $totals = [];
        foreach ($columns as $c) {
            if (in_array($c['type'], ['money', 'qty'], true) && ! str_starts_with($c['key'], 'avg_') && ! str_starts_with($c['key'], 'min_') && ! str_starts_with($c['key'], 'max_')) {
                $totals[$c['key']] = (string) array_sum(array_map(fn ($r) => (float) ($r[$c['key']] ?? 0), $rows));
            }
        }
        if ($totals !== [] && $columns) {
            $totals[$columns[0]['key']] ??= 'Total';
        }

        return ['columns' => $columns, 'rows' => $rows, 'totals' => $totals, 'truncated' => $truncated,
            'notes' => $truncated ? ["Hanya {$limit} baris pertama yang ditampilkan — persempit dengan filter."] : []];
    }

    private function applyFilter(Builder $b, string $expr, string $op, mixed $value): void
    {
        $v = is_scalar($value) ? trim((string) $value) : '';
        $like = fn (string $s) => addcslashes($s, '%_\\');
        match ($op) {
            'empty' => $b->whereRaw("({$expr} IS NULL OR {$expr} = '')"),
            'not_empty' => $b->whereRaw("({$expr} IS NOT NULL AND {$expr} <> '')"),
            'contains' => $b->whereRaw("{$expr} LIKE ?", ['%'.$like($v).'%']),
            'starts' => $b->whereRaw("{$expr} LIKE ?", [$like($v).'%']),
            '=', '!=', '>', '>=', '<', '<=' => $b->whereRaw("{$expr} {$op} ?", [$v]),
            default => throw ValidationException::withMessages(['filters' => 'Operator filter tidak dikenal.']),
        };
    }

    private function verb(string $fn): string
    {
        return $fn === 'avg' ? 'rata-rata' : 'jumlahkan';
    }
}
