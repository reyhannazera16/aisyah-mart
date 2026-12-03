<?php

namespace App\Domain\Reports;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Department;
use App\Models\Project;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Pusat laporan: definisi semua laporan operasional (mengikuti daftar laporan Beecloud) dan cara menjalankannya.
 *
 * Hasil setiap laporan berbentuk tabel seragam — kolom, baris, total, grafik opsional, dan tautan drill-down —
 * sehingga satu halaman & satu exporter (CSV/XLSX/PDF/cetak) bisa melayani semuanya.
 *
 * Angka penjualan diambil dari baris faktur yang diposting dikurangi retur pada tanggal retur,
 * jadi totalnya sama dengan "penjualan bersih" & "HPP" di Laba Rugi (di luar PPN).
 */
class ReportCatalog
{
    public const GROUPS = ['control' => 'Pengawasan', 'sales' => 'Penjualan', 'purchase' => 'Pembelian', 'stock' => 'Persediaan', 'finance' => 'Keuangan'];

    /** Kolom yang butuh izin khusus: HPP/laba → report.financial, nilai stok → product.view_cost. */
    private const PROFIT = 'report.financial';

    private const COST = 'product.view_cost';

    public static function definitions(): array
    {
        $salesFilters = ['period', 'branch', 'warehouse', 'customer', 'salesman', 'channel', 'category', 'brand'];
        $dim = fn (string $title, string $description, string $chart = 'bar', array $extra = []) => array_merge([
            'group' => 'sales', 'title' => $title, 'description' => $description, 'permission' => 'report.view', 'filters' => $salesFilters, 'chart' => $chart,
        ], $extra);

        return [
            'anomalies' => ['group' => 'control', 'title' => 'Transaksi janggal', 'description' => 'Semua kejadian yang perlu dicek dalam satu daftar: pembatalan, diskon besar, jual di bawah modal, laci dibuka manual, selisih laci, retur, barang hilang/rusak, selisih opname, stok minus, transaksi larut malam.', 'permission' => 'audit.view', 'filters' => ['period', 'branch'], 'chart' => null],
            'container-balance' => ['group' => 'control', 'title' => 'Saldo tabung & galon (tukar wadah)', 'description' => 'Jumlah wadah isi + kosong per jenis (gas LPG, galon), wadah dari pembeli, diserahkan ke agen, dan terjual tanpa tukar.', 'permission' => 'report.view', 'filters' => ['period', 'warehouse'], 'chart' => null],
            'sales-summary' => ['group' => 'sales', 'title' => 'Ringkasan penjualan', 'description' => 'Omzet, diskon, retur, HPP dan laba kotor dalam satu periode, dibanding periode sebelumnya.', 'permission' => 'report.view', 'filters' => ['period', 'branch', 'warehouse'], 'chart' => null],
            'sales-by-invoice' => ['group' => 'sales', 'title' => 'Rekap penjualan per faktur', 'description' => 'Setiap transaksi beserta pembayaran, sisa piutang, HPP dan laba.', 'permission' => 'report.view', 'filters' => ['period', 'branch', 'warehouse', 'customer', 'salesman', 'channel'], 'chart' => null],
            'sales-by-product' => $dim('Analisa penjualan per produk', 'Produk paling laku, omzet, HPP, laba dan margin per produk.', 'bar', ['filters' => [...$salesFilters, 'product']]),
            'sales-by-day' => $dim('Penjualan per hari', 'Tren omzet & laba harian — klik tanggal untuk melihat transaksinya.', 'line'),
            'sales-by-hour' => $dim('Penjualan per jam', 'Jam ramai toko, berguna untuk mengatur shift kasir.', 'bar'),
            'sales-by-weekday' => $dim('Penjualan per hari dalam seminggu', 'Hari paling ramai (Senin–Minggu).', 'bar'),
            'sales-by-category' => $dim('Penjualan per kategori', 'Kontribusi setiap kategori produk.', 'bar'),
            'sales-by-brand' => $dim('Penjualan per merek', 'Kontribusi setiap merek.', 'bar'),
            'sales-by-customer' => $dim('Penjualan per pelanggan', 'Pelanggan dengan belanja terbesar.', 'bar'),
            'sales-by-salesman' => $dim('Penjualan per salesman', 'Kinerja salesman / pegawai penjualan.', 'bar'),
            'sales-by-branch' => $dim('Penjualan per cabang', 'Perbandingan omzet antar cabang.', 'bar'),
            'sales-by-channel' => $dim('Penjualan per channel', 'Toko, online, marketplace, dan channel lain.', 'bar'),
            'sales-by-payment' => ['group' => 'sales', 'title' => 'Rekap cara pembayaran', 'description' => 'Uang diterima per metode bayar (tunai, transfer, QRIS…), termasuk pelunasan piutang.', 'permission' => 'report.view', 'filters' => ['period', 'branch'], 'chart' => 'bar'],
            'sales-discounts' => ['group' => 'sales', 'title' => 'Rekap diskon per produk', 'description' => 'Diskon manual, promo, dan diskon transaksi yang diberikan per produk.', 'permission' => 'report.view', 'filters' => ['period', 'branch', 'warehouse', 'category'], 'chart' => null],
            'sales-bonus' => ['group' => 'sales', 'title' => 'Rekap bonus per produk', 'description' => 'Barang gratis dari promo "beli X gratis Y": jumlah, nilai jual, dan modalnya.', 'permission' => 'report.view', 'filters' => ['period', 'branch', 'warehouse', 'category'], 'chart' => null],
            'sales-returns' => ['group' => 'sales', 'title' => 'Retur penjualan', 'description' => 'Daftar retur, alasan, dan cara penyelesaiannya.', 'permission' => 'report.view', 'filters' => ['period', 'customer'], 'chart' => null],
            'pos-sessions' => ['group' => 'sales', 'title' => 'Rekap sesi kasir', 'description' => 'Setiap sesi/shift kasir: terminal, cabang, jam buka-tutup, omzet, uang diterima, dan selisih laci.', 'permission' => 'report.view', 'filters' => ['period', 'terminal'], 'chart' => null],
            'sales-product-history' => ['group' => 'sales', 'title' => 'Riwayat penjualan per produk', 'description' => 'Setiap penjualan satu produk: kapan, ke siapa, berapa, dan harga berapa.', 'permission' => 'report.view', 'filters' => ['period', 'product', 'customer'], 'chart' => null, 'requires' => 'product'],

            'purchase-by-invoice' => ['group' => 'purchase', 'title' => 'Rekap faktur pembelian', 'description' => 'Faktur dari supplier beserta pembayaran dan sisa hutang.', 'permission' => 'report.view', 'filters' => ['period', 'supplier'], 'chart' => null],
            'purchase-by-supplier' => ['group' => 'purchase', 'title' => 'Pembelian per supplier', 'description' => 'Total belanja, pembayaran dan hutang per supplier.', 'permission' => 'report.view', 'filters' => ['period'], 'chart' => 'bar'],
            'purchase-by-product' => ['group' => 'purchase', 'title' => 'Pembelian per produk', 'description' => 'Jumlah diterima dan harga rata-rata per produk.', 'permission' => 'report.view', 'filters' => ['period', 'supplier', 'warehouse', 'category', 'brand'], 'chart' => null],

            'stock-position' => ['group' => 'stock', 'title' => 'Posisi stok & nilai persediaan', 'description' => 'Stok saat ini per produk, HPP rata-rata dan nilai persediaan.', 'permission' => 'report.view', 'filters' => ['warehouse', 'category', 'brand'], 'chart' => null, 'no_period' => true],
            'stock-movement' => ['group' => 'stock', 'title' => 'Mutasi stok per produk', 'description' => 'Stok awal, masuk, keluar dan stok akhir dalam periode.', 'permission' => 'report.view', 'filters' => ['period', 'warehouse', 'category', 'brand'], 'chart' => null],

            'project-profit' => ['group' => 'finance', 'title' => 'Laba per proyek', 'description' => 'Pendapatan, HPP, biaya dan laba bersih tiap proyek, dibandingkan anggaran.', 'permission' => 'report.financial', 'filters' => ['period'], 'chart' => 'bar'],
            'department-profit' => ['group' => 'finance', 'title' => 'Laba per departemen', 'description' => 'Pendapatan, HPP, biaya dan laba bersih tiap departemen/divisi.', 'permission' => 'report.financial', 'filters' => ['period'], 'chart' => 'bar'],
            'cash-detail' => ['group' => 'finance', 'title' => 'Detail mutasi kas & bank', 'description' => 'Setiap uang masuk/keluar per akun: penerimaan, pembayaran, biaya, transfer, giro cair.', 'permission' => 'report.financial', 'filters' => ['period', 'cash_account'], 'chart' => null],
            'receipts-by-salesman' => ['group' => 'finance', 'title' => 'Penerimaan per salesman', 'description' => 'Uang yang diterima dari faktur tiap salesman (tunai & pelunasan piutang).', 'permission' => 'report.financial', 'filters' => ['period'], 'chart' => 'bar'],
            'down-payment-balance' => ['group' => 'finance', 'title' => 'Saldo uang muka', 'description' => 'Sisa uang muka pelanggan & supplier yang belum dipakai.', 'permission' => 'report.financial', 'filters' => ['customer', 'supplier'], 'chart' => null, 'no_period' => true],
            'ledger-worksheet' => ['group' => 'finance', 'title' => 'Neraca lajur', 'description' => 'Neraca saldo → laba rugi → neraca dalam satu lembar kerja per akun.', 'permission' => 'report.financial', 'filters' => ['period'], 'chart' => null],
            'purchase-product-history' => ['group' => 'purchase', 'title' => 'Riwayat harga beli per produk', 'description' => 'Setiap penerimaan satu produk: dari supplier mana, berapa, harga & HPP per unit.', 'permission' => 'report.view', 'filters' => ['period', 'product', 'supplier'], 'chart' => null, 'requires' => 'product'],
            'purchase-orders' => ['group' => 'purchase', 'title' => 'Rekap order pembelian (PO)', 'description' => 'Status PO, nilai, dan berapa persen barang sudah diterima.', 'permission' => 'report.view', 'filters' => ['period', 'supplier'], 'chart' => null],
            'sales-orders' => ['group' => 'sales', 'title' => 'Rekap penawaran & sales order', 'description' => 'Status penawaran/SO, nilai, dan progres pengiriman.', 'permission' => 'report.view', 'filters' => ['period', 'customer'], 'chart' => null],
            'stock-by-category' => ['group' => 'stock', 'title' => 'Saldo stok per kategori', 'description' => 'Jumlah produk, qty dan nilai persediaan per kategori.', 'permission' => 'report.view', 'filters' => ['warehouse'], 'chart' => 'bar', 'no_period' => true],
            'stock-adjustments' => ['group' => 'stock', 'title' => 'Riwayat penyesuaian stok', 'description' => 'Barang rusak, hilang, pemakaian internal, penyesuaian & selisih opname/transfer.', 'permission' => 'report.view', 'filters' => ['period', 'warehouse', 'category'], 'chart' => null],
            'stock-transfers' => ['group' => 'stock', 'title' => 'Detail transfer stok', 'description' => 'Barang yang dipindah antar gudang: diminta, dikirim, diterima, selisih.', 'permission' => 'report.view', 'filters' => ['period', 'warehouse'], 'chart' => null],
            'opname-analysis' => ['group' => 'stock', 'title' => 'Analisa stock opname', 'description' => 'Selisih stok sistem vs fisik per produk dari opname yang disetujui.', 'permission' => 'report.view', 'filters' => ['period', 'warehouse', 'category'], 'chart' => null],
            'productions' => ['group' => 'stock', 'title' => 'Rekap produksi', 'description' => 'Hasil produksi, biaya bahan & overhead, HPP per unit.', 'permission' => 'report.view', 'filters' => ['period', 'warehouse'], 'chart' => null],
            'expense-by-category' => ['group' => 'finance', 'title' => 'Biaya per kategori', 'description' => 'Pengeluaran operasional (listrik, gaji, sewa…) per kategori.', 'permission' => 'report.financial', 'filters' => ['period'], 'chart' => 'bar'],
        ];
    }

    public static function definition(string $key): array
    {
        return self::definitions()[$key] ?? throw new InvalidArgumentException("Laporan {$key} tidak dikenal");
    }

    /**
     * Jalankan laporan. Mengembalikan kolom yang boleh dilihat user, baris, total, dan meta grafik.
     *
     * @return array{columns: array, rows: array, totals: array, chart: ?array, notes: array}
     */
    public function run(string $key, array $f, ?User $user): array
    {
        $f = $this->normalize($f);
        $result = match ($key) {
            'sales-summary' => $this->salesSummary($f),
            'sales-by-invoice' => $this->salesByInvoice($f),
            'sales-by-product' => $this->salesByDimension($f, 'product'),
            'sales-by-day' => $this->salesByDimension($f, 'day'),
            'sales-by-hour' => $this->salesByDimension($f, 'hour'),
            'sales-by-weekday' => $this->salesByDimension($f, 'weekday'),
            'sales-by-category' => $this->salesByDimension($f, 'category'),
            'sales-by-brand' => $this->salesByDimension($f, 'brand'),
            'sales-by-customer' => $this->salesByDimension($f, 'customer'),
            'sales-by-salesman' => $this->salesByDimension($f, 'salesman'),
            'sales-by-branch' => $this->salesByDimension($f, 'branch'),
            'sales-by-channel' => $this->salesByDimension($f, 'channel'),
            'sales-by-payment' => $this->salesByPayment($f),
            'sales-discounts' => $this->salesDiscounts($f),
            'sales-returns' => $this->salesReturns($f),
            'pos-sessions' => $this->posSessions($f),
            'sales-bonus' => $this->salesBonus($f),
            'sales-product-history' => $this->productHistory($f),
            'purchase-by-invoice' => $this->purchaseByInvoice($f),
            'purchase-by-supplier' => $this->purchaseBySupplier($f),
            'purchase-by-product' => $this->purchaseByProduct($f),
            'stock-position' => $this->stockPosition($f),
            'stock-movement' => $this->stockMovement($f),
            'expense-by-category' => $this->expenseByCategory($f),
            'cash-detail' => $this->cashDetail($f),
            'receipts-by-salesman' => $this->receiptsBySalesman($f),
            'down-payment-balance' => $this->downPaymentBalance($f),
            'ledger-worksheet' => $this->worksheet($f),
            'purchase-product-history' => $this->purchaseProductHistory($f),
            'purchase-orders' => $this->purchaseOrders($f),
            'sales-orders' => $this->salesOrders($f),
            'stock-by-category' => $this->stockByCategory($f),
            'stock-adjustments' => $this->stockAdjustments($f),
            'stock-transfers' => $this->stockTransfers($f),
            'anomalies' => app(AnomalyReport::class)->run($f),
            'container-balance' => app(AnomalyReport::class)->containers($f),
            'opname-analysis' => $this->opnameAnalysis($f),
            'productions' => $this->productionsReport($f),
            'project-profit' => $this->segmentProfit($f, 'project'),
            'department-profit' => $this->segmentProfit($f, 'department'),
            default => throw new InvalidArgumentException("Laporan {$key} tidak dikenal"),
        };

        // Sembunyikan kolom HPP/laba/nilai stok bila user tidak berhak — termasuk dari total & export.
        $hidden = collect($result['columns'])->filter(fn ($c) => $user && isset($c['perm']) && ! $user->can($c['perm']))->pluck('key')->all();
        $strip = fn (array $row) => array_diff_key($row, array_flip($hidden));

        return [
            'columns' => array_values(array_filter($result['columns'], fn ($c) => ! in_array($c['key'], $hidden, true))),
            'rows' => array_map($strip, $result['rows']),
            'totals' => $strip($result['totals'] ?? []),
            'chart' => isset($result['chart']['y']) && in_array($result['chart']['y'], $hidden, true) ? null : ($result['chart'] ?? null),
            'notes' => $result['notes'] ?? [],
        ];
    }

    // ───────────────────────────── Penjualan ─────────────────────────────

    /**
     * Baris penjualan "bersih": item faktur diposting (positif, tanggal faktur) + item retur (negatif, tanggal retur).
     * Diskon per baris = harga × qty − DPP (sudah termasuk alokasi diskon transaksi).
     */
    private function salesLines(array $f): Builder
    {
        $bid = CurrentBusiness::id();
        [$from, $to] = [$f['from'].' 00:00:00', $f['to'].' 23:59:59'];
        $discount = 'GREATEST(i.qty * i.unit_price - CASE WHEN s.price_includes_tax THEN i.net_amount + i.tax_amount ELSE i.net_amount END, 0)';

        $sales = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->where('s.business_id', $bid)->where('s.status', 'posted')->whereBetween('s.date', [$from, $to])
            ->selectRaw("s.id as sale_id, s.date, s.customer_id, s.salesman_id, s.branch_id, s.channel_id, s.warehouse_id, i.product_id,
                i.base_qty as qty, i.net_amount + {$discount} as gross, {$discount} as discount, i.discount as manual_discount, i.promo_discount,
                0 as returns, i.net_amount as net, i.cogs as cogs, 1 as is_sale");

        $returns = DB::table('sales_return_items as ri')->join('sales_returns as r', 'r.id', '=', 'ri.sales_return_id')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.business_id', $bid)->whereBetween('r.date', [$from, $to])
            ->selectRaw('s.id as sale_id, r.date, s.customer_id, s.salesman_id, s.branch_id, s.channel_id, s.warehouse_id, ri.product_id,
                -ri.qty as qty, 0 as gross, 0 as discount, 0 as manual_discount, 0 as promo_discount,
                ri.net_amount as returns, -ri.net_amount as net, -ri.cogs as cogs, 0 as is_sale');

        $q = DB::query()->fromSub($sales->unionAll($returns), 'l')->join('products as p', 'p.id', '=', 'l.product_id');
        foreach (['branch' => 'l.branch_id', 'warehouse' => 'l.warehouse_id', 'customer' => 'l.customer_id', 'salesman' => 'l.salesman_id', 'channel' => 'l.channel_id',
            'category' => 'p.category_id', 'brand' => 'p.brand_id', 'product' => 'l.product_id'] as $k => $col) {
            if ($f[$k]) {
                $q->where($col, $f[$k]);
            }
        }

        return $q;
    }

    private function salesMeasures(): string
    {
        return 'COUNT(DISTINCT CASE WHEN l.is_sale = 1 THEN l.sale_id END) as trx, SUM(l.qty) as qty, SUM(l.gross) as gross, SUM(l.discount) as discount,
            SUM(l.returns) as returns, SUM(l.net) as net, SUM(l.cogs) as cogs, SUM(l.net) - SUM(l.cogs) as profit';
    }

    private function salesColumns(string $label): array
    {
        return array_values(array_filter([
            ['key' => 'label', 'label' => $label, 'type' => 'text'],
            ['key' => 'trx', 'label' => 'Transaksi', 'type' => 'int'],
            ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'],
            ['key' => 'gross', 'label' => 'Penjualan kotor', 'type' => 'money'],
            ['key' => 'discount', 'label' => 'Diskon', 'type' => 'money'],
            ['key' => 'returns', 'label' => 'Retur', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Penjualan bersih', 'type' => 'money'],
            ['key' => 'cogs', 'label' => 'HPP', 'type' => 'money', 'perm' => self::PROFIT],
            ['key' => 'profit', 'label' => 'Laba kotor', 'type' => 'money', 'perm' => self::PROFIT],
            ['key' => 'margin', 'label' => 'Margin', 'type' => 'pct', 'perm' => self::PROFIT],
            ['key' => 'share', 'label' => 'Kontribusi', 'type' => 'pct'],
        ]));
    }

    private function salesByDimension(array $f, string $dim): array
    {
        $q = $this->salesLines($f);
        $drill = null;
        switch ($dim) {
            case 'product':
                $q->selectRaw("l.product_id as k, TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, ''))) as label, p.sku as sub")->groupBy('l.product_id', 'p.name', 'p.variant_name', 'p.sku');
                $label = 'Produk';
                $drill = fn ($r) => "/reports/sales-product-history?product={$r->k}&from={$f['from']}&to={$f['to']}";
                break;
            case 'day':
                $q->selectRaw('DATE(l.date) as k, DATE(l.date) as label')->groupByRaw('DATE(l.date)');
                $label = 'Tanggal';
                $drill = fn ($r) => "/reports/sales-by-invoice?from={$r->k}&to={$r->k}";
                break;
            case 'hour':
                $q->selectRaw('HOUR(l.date) as k, HOUR(l.date) as label')->groupByRaw('HOUR(l.date)');
                $label = 'Jam';
                break;
            case 'weekday':
                $q->selectRaw('WEEKDAY(l.date) as k, WEEKDAY(l.date) as label')->groupByRaw('WEEKDAY(l.date)');
                $label = 'Hari';
                break;
            default:
                [$table, $col, $empty, $label, $param] = match ($dim) {
                    'category' => ['product_categories', 'p.category_id', 'Tanpa kategori', 'Kategori', 'category'],
                    'brand' => ['brands', 'p.brand_id', 'Tanpa merek', 'Merek', 'brand'],
                    'customer' => ['customers', 'l.customer_id', 'Pelanggan umum', 'Pelanggan', 'customer'],
                    'salesman' => ['employees', 'l.salesman_id', 'Tanpa salesman', 'Salesman', 'salesman'],
                    'branch' => ['branches', 'l.branch_id', 'Tanpa cabang', 'Cabang', 'branch'],
                    'channel' => ['channels', 'l.channel_id', 'Tanpa channel', 'Channel', 'channel'],
                };
                $q->leftJoin("{$table} as d", 'd.id', '=', $col)->selectRaw("{$col} as k, COALESCE(d.name, ?) as label", [$empty])->groupBy($col, 'd.name');
                $drill = fn ($r) => $r->k ? '/reports/'.($dim === 'category' || $dim === 'brand' ? 'sales-by-product' : 'sales-by-invoice')."?{$param}={$r->k}&from={$f['from']}&to={$f['to']}" : null;
        }
        $q->selectRaw($this->salesMeasures());

        $order = in_array($dim, ['day', 'hour', 'weekday'], true) ? 'k' : 'net';
        $rows = $q->orderBy($order, $order === 'k' ? 'asc' : 'desc')->get();
        $days = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
        $totals = $this->sumRows($rows, ['trx', 'qty', 'gross', 'discount', 'returns', 'net', 'cogs', 'profit']);
        // transaksi unik tidak bisa dijumlahkan per baris (satu faktur bisa berisi banyak produk/kategori)
        $totals['trx'] = (string) (clone $this->salesLines($f))->selectRaw('COUNT(DISTINCT CASE WHEN l.is_sale = 1 THEN l.sale_id END) as c')->value('c');

        $out = $rows->map(fn ($r) => [
            'label' => match ($dim) {
                'weekday' => $days[(int) $r->label], 'hour' => sprintf('%02d:00–%02d:59', $r->label, $r->label), default => $r->label
            }, 'sub' => $r->sub ?? null,
            'trx' => (int) $r->trx, 'qty' => $this->d($r->qty, 4), 'gross' => $this->d($r->gross), 'discount' => $this->d($r->discount), 'returns' => $this->d($r->returns),
            'net' => $this->d($r->net), 'cogs' => $this->d($r->cogs), 'profit' => $this->d($r->profit),
            'margin' => $this->pct($r->profit, $r->net), 'share' => $this->pct($r->net, $totals['net']),
            '_link' => $drill ? $drill($r) : null,
        ])->all();
        $totals['label'] = 'Total';
        $totals['margin'] = $this->pct($totals['profit'], $totals['net']);
        $totals['share'] = $rows->isEmpty() ? null : '100.00';

        $columns = $this->salesColumns($label);
        if ($dim !== 'product') {
            $columns = array_values(array_filter($columns, fn ($c) => $c['key'] !== 'qty' || in_array($dim, ['category', 'brand'], true)));
        }

        return [
            'columns' => $columns, 'rows' => $out, 'totals' => $totals,
            'chart' => ['type' => in_array($dim, ['day'], true) ? 'line' : 'bar', 'x' => 'label', 'y' => 'net', 'y2' => 'profit', 'limit' => $dim === 'product' || $dim === 'customer' ? 12 : 31],
            'notes' => ['Penjualan bersih = penjualan kotor − diskon − retur, belum termasuk PPN. Retur dihitung pada tanggal retur.'],
        ];
    }

    private function salesSummary(array $f): array
    {
        $now = $this->summaryFor($f);
        $days = (int) round((strtotime($f['to']) - strtotime($f['from'])) / 86400) + 1;
        $prevTo = date('Y-m-d', strtotime($f['from'].' -1 day'));
        $prev = $this->summaryFor(array_merge($f, ['from' => date('Y-m-d', strtotime($prevTo.' -'.($days - 1).' days')), 'to' => $prevTo]));

        $metrics = [
            ['trx', 'Jumlah transaksi', 'int', null], ['gross', 'Penjualan kotor', 'money', null], ['discount', 'Diskon', 'money', null],
            ['returns', 'Retur', 'money', null], ['net', 'Penjualan bersih', 'money', null], ['tax', 'PPN keluaran', 'money', null],
            ['cogs', 'HPP', 'money', self::PROFIT], ['profit', 'Laba kotor', 'money', self::PROFIT], ['margin', 'Margin laba kotor', 'pct', self::PROFIT],
            ['avg', 'Rata-rata per transaksi', 'money', null], ['qty', 'Total qty terjual', 'qty', null],
            ['received', 'Uang diterima', 'money', null], ['receivable', 'Piutang baru', 'money', null],
        ];
        // Laporan ringkas berbentuk baris metrik; kolom berizin diterapkan per baris lewat filter di bawah.
        $user = auth()->user();
        $rows = collect($metrics)->filter(fn ($m) => ! $m[3] || ! $user || $user->can($m[3]))->map(fn ($m) => [
            'label' => $m[1], 'now' => $now[$m[0]], 'prev' => $prev[$m[0]], 'change' => $m[2] === 'pct' ? null : $this->pct(Dec::sub($now[$m[0]], $prev[$m[0]], 4), $prev[$m[0]], true), '_type' => $m[2],
        ])->values()->all();

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Ukuran', 'type' => 'text'],
                ['key' => 'now', 'label' => $this->periodLabel($f['from'], $f['to']), 'type' => 'auto'],
                ['key' => 'prev', 'label' => 'Periode sebelumnya', 'type' => 'auto'],
                ['key' => 'change', 'label' => 'Perubahan', 'type' => 'change'],
            ],
            'rows' => $rows, 'totals' => [],
            'notes' => ['Periode sebelumnya = rentang hari yang sama tepat sebelum periode yang dipilih.'],
        ];
    }

    /** Angka ringkasan satu periode (dipakai juga oleh dashboard). */
    public function summaryFor(array $f): array
    {
        $f = $this->normalize($f);
        $r = $this->salesLines($f)->selectRaw($this->salesMeasures())->first();
        $bid = CurrentBusiness::id();
        $header = DB::table('sales')->where('business_id', $bid)->where('status', 'posted')->where('is_opening', false)->whereBetween('date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['branch'], fn ($q, $v) => $q->where('branch_id', $v))->when($f['warehouse'], fn ($q, $v) => $q->where('warehouse_id', $v))
            ->selectRaw('COALESCE(SUM(tax_amount), 0) as tax, COALESCE(SUM(paid_amount), 0) as paid, COALESCE(SUM(total - paid_amount), 0) as receivable')->first();
        $received = DB::table('sale_payments as sp')->join('sales as s', 's.id', '=', 'sp.sale_id')->where('sp.business_id', $bid)->where('sp.is_void', false)->where('s.status', 'posted')
            ->whereBetween('sp.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['branch'], fn ($q, $v) => $q->where('s.branch_id', $v))->when($f['warehouse'], fn ($q, $v) => $q->where('s.warehouse_id', $v))
            ->leftJoin('payment_methods as m', 'm.id', '=', 'sp.payment_method_id')->where(fn ($q) => $q->whereNull('m.type')->orWhere('m.type', '!=', 'credit'))->sum('sp.amount');

        $net = $this->d($r->net ?? 0);
        $trx = (int) ($r->trx ?? 0);

        return [
            'trx' => (string) $trx, 'qty' => $this->d($r->qty ?? 0, 4), 'gross' => $this->d($r->gross ?? 0), 'discount' => $this->d($r->discount ?? 0), 'returns' => $this->d($r->returns ?? 0),
            'net' => $net, 'tax' => $this->d($header->tax), 'cogs' => $this->d($r->cogs ?? 0), 'profit' => $this->d($r->profit ?? 0),
            'margin' => $this->pct($r->profit ?? 0, $net) ?? '0.00', 'avg' => $trx ? Dec::div($net, (string) $trx, 2) : '0.00',
            'received' => $this->d($received), 'receivable' => $this->d(max(0, (float) $header->receivable)),
        ];
    }

    private function salesByInvoice(array $f): array
    {
        $q = DB::table('sales as s')->where('s.business_id', CurrentBusiness::id())->where('s.status', 'posted')->where('s.is_opening', false)
            ->whereBetween('s.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')->leftJoin('employees as e', 'e.id', '=', 's.salesman_id')
            ->select('s.id', 's.number', 's.date', 's.source', 's.net_amount', 's.tax_amount', 's.total', 's.paid_amount', 's.balance_due', 's.returned_amount', 's.cogs_amount', 's.gross_profit', 's.payment_status')
            ->selectRaw("COALESCE(c.name, 'Pelanggan umum') as customer, e.name as salesman");
        foreach (['branch' => 's.branch_id', 'warehouse' => 's.warehouse_id', 'customer' => 's.customer_id', 'salesman' => 's.salesman_id', 'channel' => 's.channel_id'] as $k => $col) {
            if ($f[$k]) {
                $q->where($col, $f[$k]);
            }
        }
        $rows = $q->orderBy('s.date')->orderBy('s.id')->limit(5000)->get();
        $status = ['paid' => 'Lunas', 'partial' => 'Sebagian', 'unpaid' => 'Belum bayar'];

        return [
            'columns' => [
                ['key' => 'number', 'label' => 'No. faktur', 'type' => 'text'], ['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'],
                ['key' => 'customer', 'label' => 'Pelanggan', 'type' => 'text'], ['key' => 'salesman', 'label' => 'Salesman', 'type' => 'text'],
                ['key' => 'net', 'label' => 'Penjualan (DPP)', 'type' => 'money'], ['key' => 'tax', 'label' => 'PPN', 'type' => 'money'],
                ['key' => 'total', 'label' => 'Total tagihan', 'type' => 'money'], ['key' => 'paid', 'label' => 'Dibayar', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Sisa piutang', 'type' => 'money'], ['key' => 'status', 'label' => 'Status bayar', 'type' => 'text'],
                ['key' => 'cogs', 'label' => 'HPP', 'type' => 'money', 'perm' => self::PROFIT], ['key' => 'profit', 'label' => 'Laba kotor', 'type' => 'money', 'perm' => self::PROFIT],
            ],
            'rows' => $rows->map(fn ($s) => [
                'number' => $s->number, 'date' => $s->date, 'customer' => $s->customer, 'salesman' => $s->salesman, 'net' => $s->net_amount, 'tax' => $s->tax_amount,
                'total' => $s->total, 'paid' => $s->paid_amount, 'balance' => $s->balance_due, 'status' => $status[$s->payment_status] ?? $s->payment_status,
                'cogs' => $s->cogs_amount, 'profit' => $s->gross_profit, '_link' => "/sales/{$s->id}",
            ])->all(),
            'totals' => array_merge(['number' => $rows->count().' faktur'], $this->sumRows($rows, ['net_amount' => 'net', 'tax_amount' => 'tax', 'total' => 'total', 'paid_amount' => 'paid', 'balance_due' => 'balance', 'cogs_amount' => 'cogs', 'gross_profit' => 'profit'])),
            'notes' => ['Angka per faktur sebelum retur. Laba per faktur tidak dikurangi retur yang terjadi kemudian; lihat laporan Retur penjualan.'],
        ];
    }

    private function salesByPayment(array $f): array
    {
        $rows = DB::table('sale_payments as sp')->join('sales as s', 's.id', '=', 'sp.sale_id')->leftJoin('payment_methods as m', 'm.id', '=', 'sp.payment_method_id')
            ->where('sp.business_id', CurrentBusiness::id())->where('sp.is_void', false)->where('s.status', 'posted')
            ->whereBetween('sp.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['branch'], fn ($q, $v) => $q->where('s.branch_id', $v))
            ->groupBy('sp.payment_method_id', 'm.name', 'm.type')
            ->selectRaw("COALESCE(m.name, 'Lainnya') as label, m.type, COUNT(*) as cnt,
                SUM(CASE WHEN sp.kind = 'sale' THEN sp.amount ELSE 0 END) as at_sale, SUM(CASE WHEN sp.kind = 'receivable' THEN sp.amount ELSE 0 END) as collected, SUM(sp.amount) as amount")
            ->orderByDesc('amount')->get();
        $total = $this->d($rows->sum('amount'));

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Metode bayar', 'type' => 'text'], ['key' => 'cnt', 'label' => 'Jumlah pembayaran', 'type' => 'int'],
                ['key' => 'at_sale', 'label' => 'Saat transaksi', 'type' => 'money'], ['key' => 'collected', 'label' => 'Pelunasan piutang', 'type' => 'money'],
                ['key' => 'amount', 'label' => 'Total', 'type' => 'money'], ['key' => 'share', 'label' => 'Porsi', 'type' => 'pct'],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label.($r->type === 'credit' ? ' (tempo)' : ''), 'cnt' => (int) $r->cnt, 'at_sale' => $this->d($r->at_sale),
                'collected' => $this->d($r->collected), 'amount' => $this->d($r->amount), 'share' => $this->pct($r->amount, $total)])->all(),
            'totals' => ['label' => 'Total', 'cnt' => (int) $rows->sum('cnt'), 'at_sale' => $this->d($rows->sum('at_sale')), 'collected' => $this->d($rows->sum('collected')), 'amount' => $total, 'share' => $rows->isEmpty() ? null : '100.00'],
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => 'amount', 'limit' => 20],
            'notes' => ['Tunai dicatat setelah dikurangi kembalian. Sesuai tanggal uang diterima, bukan tanggal faktur.'],
        ];
    }

    private function salesDiscounts(array $f): array
    {
        $q = $this->salesLines($f)->where('l.is_sale', 1)
            ->selectRaw("l.product_id as k, TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, ''))) as label, p.sku as sub, SUM(l.qty) as qty, SUM(l.gross) as gross,
                SUM(l.manual_discount) as manual, SUM(l.promo_discount) as promo, SUM(l.discount) - SUM(l.manual_discount) - SUM(l.promo_discount) as trx_discount, SUM(l.discount) as discount")
            ->groupBy('l.product_id', 'p.name', 'p.variant_name', 'p.sku')->havingRaw('SUM(l.discount) > 0')->orderByDesc('discount');
        $rows = $q->get();

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Produk', 'type' => 'text'], ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'], ['key' => 'gross', 'label' => 'Penjualan kotor', 'type' => 'money'],
                ['key' => 'manual', 'label' => 'Diskon manual', 'type' => 'money'], ['key' => 'promo', 'label' => 'Diskon promo', 'type' => 'money'],
                ['key' => 'trx_discount', 'label' => 'Diskon transaksi', 'type' => 'money'], ['key' => 'discount', 'label' => 'Total diskon', 'type' => 'money'],
                ['key' => 'rate', 'label' => '% dari kotor', 'type' => 'pct'],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'sub' => $r->sub, 'qty' => $this->d($r->qty, 4), 'gross' => $this->d($r->gross), 'manual' => $this->d($r->manual),
                'promo' => $this->d($r->promo), 'trx_discount' => $this->d(max(0, (float) $r->trx_discount)), 'discount' => $this->d($r->discount), 'rate' => $this->pct($r->discount, $r->gross),
                '_link' => "/reports/sales-product-history?product={$r->k}&from={$f['from']}&to={$f['to']}"])->all(),
            'totals' => array_merge(['label' => 'Total'], $this->sumRows($rows, ['qty', 'gross', 'manual', 'promo', 'discount']), ['rate' => $this->pct($rows->sum('discount'), $rows->sum('gross'))]),
            'notes' => ['Diskon transaksi (potongan di akhir nota) dibagi ke setiap produk sesuai porsi nilainya.'],
        ];
    }

    /** Bonus = potongan promo "beli X gratis Y"; qty bonus dihitung dari potongan ÷ harga per satuan dasar. */
    private function salesBonus(array $f): array
    {
        $rows = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->join('promotions as pr', 'pr.id', '=', 'i.promotion_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')->leftJoin('units as u', 'u.id', '=', 'p.base_unit_id')
            ->where('s.business_id', CurrentBusiness::id())->where('s.status', 'posted')->where('pr.type', 'buy_x_get_y')->where('i.promo_discount', '>', 0)
            ->whereBetween('s.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['branch'], fn ($q, $v) => $q->where('s.branch_id', $v))->when($f['warehouse'], fn ($q, $v) => $q->where('s.warehouse_id', $v))
            ->when($f['category'], fn ($q, $v) => $q->where('p.category_id', $v))
            ->groupBy('i.product_id', 'p.name', 'p.variant_name', 'p.sku', 'u.code', 'pr.name')
            ->selectRaw("i.product_id as k, TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, ''))) as label, p.sku as sub, u.code as unit, pr.name as promo,
                COUNT(DISTINCT s.id) as trx, SUM(i.promo_discount / NULLIF(i.unit_price / i.conversion, 0)) as qty, SUM(i.promo_discount) as value,
                SUM(i.promo_discount / NULLIF(i.unit_price / i.conversion, 0) * (i.cogs / NULLIF(i.base_qty, 0))) as cost")
            ->orderByDesc('value')->get();

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Produk', 'type' => 'text'], ['key' => 'promo', 'label' => 'Promo', 'type' => 'text'], ['key' => 'trx', 'label' => 'Transaksi', 'type' => 'int'],
                ['key' => 'qty', 'label' => 'Qty bonus', 'type' => 'qty'], ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'],
                ['key' => 'value', 'label' => 'Nilai jual bonus', 'type' => 'money'], ['key' => 'cost', 'label' => 'Modal bonus (HPP)', 'type' => 'money', 'perm' => self::PROFIT],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'sub' => $r->sub, 'promo' => $r->promo, 'trx' => (int) $r->trx, 'qty' => $this->d($r->qty, 4), 'unit' => $r->unit,
                'value' => $this->d($r->value), 'cost' => $this->d($r->cost), '_link' => "/reports/sales-product-history?product={$r->k}&from={$f['from']}&to={$f['to']}"])->all(),
            'totals' => array_merge(['label' => 'Total'], $this->sumRows($rows, ['value', 'cost']), ['trx' => (int) $rows->sum('trx')]),
            'notes' => ['Nilai jual bonus = potongan harga dari promo beli X gratis Y. Modal bonus ikut menjadi HPP penjualan tersebut.'],
        ];
    }

    private function salesReturns(array $f): array
    {
        $rows = DB::table('sales_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->where('r.business_id', CurrentBusiness::id())->whereBetween('r.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['customer'], fn ($q, $v) => $q->where('s.customer_id', $v))
            ->select('r.number', 'r.date', 'r.reason', 'r.settlement', 'r.net_amount', 'r.tax_amount', 'r.total', 'r.cogs_amount', 's.id as sale_id', 's.number as sale_number')
            ->selectRaw("COALESCE(c.name, 'Pelanggan umum') as customer")->orderBy('r.date')->get();

        return [
            'columns' => [
                ['key' => 'number', 'label' => 'No. retur', 'type' => 'text'], ['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'], ['key' => 'sale', 'label' => 'Faktur asal', 'type' => 'text'],
                ['key' => 'customer', 'label' => 'Pelanggan', 'type' => 'text'], ['key' => 'reason', 'label' => 'Alasan', 'type' => 'text'], ['key' => 'settlement', 'label' => 'Penyelesaian', 'type' => 'text'],
                ['key' => 'net', 'label' => 'Nilai (DPP)', 'type' => 'money'], ['key' => 'total', 'label' => 'Total', 'type' => 'money'], ['key' => 'cogs', 'label' => 'HPP kembali', 'type' => 'money', 'perm' => self::PROFIT],
            ],
            'rows' => $rows->map(fn ($r) => ['number' => $r->number, 'date' => $r->date, 'sale' => $r->sale_number, 'customer' => $r->customer, 'reason' => $r->reason,
                'settlement' => $r->settlement === 'refund' ? 'Uang dikembalikan' : 'Potong piutang', 'net' => $r->net_amount, 'total' => $r->total, 'cogs' => $r->cogs_amount, '_link' => "/sales/{$r->sale_id}"])->all(),
            'totals' => array_merge(['number' => $rows->count().' retur'], $this->sumRows($rows, ['net_amount' => 'net', 'total' => 'total', 'cogs_amount' => 'cogs'])),
        ];
    }

    private function posSessions(array $f): array
    {
        $bid = CurrentBusiness::id();
        $sales = DB::table('sales')->where('business_id', $bid)->where('status', 'posted')->whereNotNull('pos_session_id')
            ->groupBy('pos_session_id')->select('pos_session_id')->selectRaw('COUNT(*) as trx, SUM(total) as omzet');
        $paid = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')->where('p.business_id', $bid)->where('p.is_void', false)->whereNotNull('s.pos_session_id')
            ->groupBy('s.pos_session_id')->select('s.pos_session_id')->selectRaw('SUM(p.amount) as received');
        $rows = DB::table('pos_sessions as ps')->leftJoin('pos_terminals as t', 't.id', '=', 'ps.pos_terminal_id')->leftJoin('branches as b', 'b.id', '=', 't.branch_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'ps.warehouse_id')->leftJoin('users as u', 'u.id', '=', 'ps.user_id')
            ->leftJoinSub($sales, 'sx', 'sx.pos_session_id', '=', 'ps.id')->leftJoinSub($paid, 'px', 'px.pos_session_id', '=', 'ps.id')
            ->where('ps.business_id', $bid)->whereBetween('ps.opened_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['terminal'], fn ($q, $v) => $q->where('ps.pos_terminal_id', $v))
            ->select('ps.id', 'ps.number', 'ps.shift', 'ps.opened_at', 'ps.closed_at', 'ps.opening_cash', 'ps.counted_cash', 'ps.difference', 'ps.status', 'u.name as cashier')
            ->selectRaw("COALESCE(CONCAT(t.code, ' · ', t.name), '-') as terminal, COALESCE(b.name, w.name) as branch")
            ->selectRaw('COALESCE(sx.trx, 0) as trx, COALESCE(sx.omzet, 0) as omzet, COALESCE(px.received, 0) as received')
            ->orderBy('ps.opened_at')->get();

        return [
            'columns' => [
                ['key' => 'number', 'label' => 'No. sesi', 'type' => 'text'], ['key' => 'date', 'label' => 'Tanggal', 'type' => 'date'],
                ['key' => 'terminal', 'label' => 'Terminal kasir', 'type' => 'text'], ['key' => 'branch', 'label' => 'Cabang', 'type' => 'text'],
                ['key' => 'shift', 'label' => 'Shift', 'type' => 'text'], ['key' => 'cashier', 'label' => 'Kasir', 'type' => 'text'],
                ['key' => 'opened_at', 'label' => 'Sesi mulai', 'type' => 'datetime'], ['key' => 'closed_at', 'label' => 'Sesi selesai', 'type' => 'datetime'],
                ['key' => 'trx', 'label' => 'Transaksi', 'type' => 'int'], ['key' => 'omzet', 'label' => 'Omzet', 'type' => 'money'],
                ['key' => 'received', 'label' => 'Uang diterima', 'type' => 'money'], ['key' => 'counted', 'label' => 'Uang laci (dihitung)', 'type' => 'money'],
                ['key' => 'difference', 'label' => 'Selisih laci', 'type' => 'money'],
            ],
            'rows' => $rows->map(fn ($r) => ['number' => $r->number, 'date' => substr((string) $r->opened_at, 0, 10), 'terminal' => $r->terminal, 'branch' => $r->branch,
                'shift' => $r->shift ? (string) $r->shift : '-', 'cashier' => $r->cashier, 'opened_at' => $r->opened_at, 'closed_at' => $r->closed_at,
                'trx' => (int) $r->trx, 'omzet' => $this->d($r->omzet), 'received' => $this->d($r->received), 'counted' => $r->counted_cash, 'difference' => $r->difference, '_link' => "/pos/sessions/{$r->id}"])->all(),
            'totals' => array_merge(['number' => $rows->count().' sesi', 'trx' => (int) $rows->sum('trx')], $this->sumRows($rows, ['omzet', 'received', 'counted_cash' => 'counted', 'difference'])),
            'notes' => ['Uang diterima = semua cara bayar (tunai, QRIS, transfer, kartu) dari transaksi di sesi tersebut. Selisih laci = uang dihitung − uang tunai yang seharusnya.'],
        ];
    }

    private function productHistory(array $f): array
    {
        $columns = [
            ['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'], ['key' => 'number', 'label' => 'No. faktur', 'type' => 'text'], ['key' => 'customer', 'label' => 'Pelanggan', 'type' => 'text'],
            ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'], ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'], ['key' => 'price', 'label' => 'Harga', 'type' => 'money'],
            ['key' => 'discount', 'label' => 'Diskon', 'type' => 'money'], ['key' => 'net', 'label' => 'Penjualan bersih', 'type' => 'money'],
            ['key' => 'cogs', 'label' => 'HPP', 'type' => 'money', 'perm' => self::PROFIT], ['key' => 'profit', 'label' => 'Laba', 'type' => 'money', 'perm' => self::PROFIT],
        ];
        if (! $f['product']) {
            return ['columns' => $columns, 'rows' => [], 'totals' => [], 'notes' => ['Pilih produk terlebih dahulu.']];
        }
        $rows = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->leftJoin('customers as c', 'c.id', '=', 's.customer_id')->leftJoin('units as u', 'u.id', '=', 'i.unit_id')
            ->where('s.business_id', CurrentBusiness::id())->where('s.status', 'posted')->where('i.product_id', $f['product'])
            ->whereBetween('s.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])->when($f['customer'], fn ($q, $v) => $q->where('s.customer_id', $v))
            ->select('s.id', 's.number', 's.date', 'i.qty', 'i.unit_price', 'i.discount', 'i.promo_discount', 'i.net_amount', 'i.cogs', 'i.returned_qty', 'u.code as unit')
            ->selectRaw("COALESCE(c.name, 'Pelanggan umum') as customer")->orderBy('s.date')->limit(5000)->get();

        return [
            'columns' => $columns,
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'number' => $r->number, 'customer' => $r->customer, 'qty' => $this->d($r->qty, 4), 'unit' => $r->unit, 'price' => $r->unit_price,
                'discount' => $this->d(Dec::add($r->discount, $r->promo_discount, 2)), 'net' => $r->net_amount, 'cogs' => $r->cogs, 'profit' => Dec::sub($r->net_amount, $r->cogs, 2),
                'returned' => $r->returned_qty, '_link' => "/sales/{$r->id}"])->all(),
            'totals' => array_merge(['date' => $rows->count().' transaksi'], $this->sumRows($rows, ['net_amount' => 'net', 'cogs' => 'cogs']), ['profit' => $this->d((float) $rows->sum('net_amount') - (float) $rows->sum('cogs'))]),
            'notes' => ['Nilai per transaksi sebelum retur.'],
        ];
    }

    // ───────────────────────────── Pembelian ─────────────────────────────

    private function purchaseByInvoice(array $f): array
    {
        $rows = DB::table('purchase_invoices as pi')->join('suppliers as sp', 'sp.id', '=', 'pi.supplier_id')
            ->where('pi.business_id', CurrentBusiness::id())->where('pi.status', 'posted')->where('pi.is_opening', false)->whereBetween('pi.date', [$f['from'], $f['to']])
            ->when($f['supplier'], fn ($q, $v) => $q->where('pi.supplier_id', $v))
            ->select('pi.id', 'pi.number', 'pi.supplier_invoice_number', 'pi.date', 'pi.due_date', 'pi.subtotal', 'pi.tax_amount', 'pi.total', 'pi.paid_amount', 'pi.returned_amount', 'pi.balance_due', 'pi.payment_status', 'sp.name as supplier')
            ->orderBy('pi.date')->orderBy('pi.id')->limit(5000)->get();
        $status = ['paid' => 'Lunas', 'partial' => 'Sebagian', 'unpaid' => 'Belum bayar'];

        return [
            'columns' => [
                ['key' => 'number', 'label' => 'No. faktur', 'type' => 'text'], ['key' => 'supplier_number', 'label' => 'No. faktur supplier', 'type' => 'text'], ['key' => 'date', 'label' => 'Tanggal', 'type' => 'date'],
                ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'], ['key' => 'due_date', 'label' => 'Jatuh tempo', 'type' => 'date'],
                ['key' => 'total', 'label' => 'Total', 'type' => 'money'], ['key' => 'paid', 'label' => 'Dibayar', 'type' => 'money'], ['key' => 'returned', 'label' => 'Retur', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Sisa hutang', 'type' => 'money'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
            ],
            'rows' => $rows->map(fn ($r) => ['number' => $r->number, 'supplier_number' => $r->supplier_invoice_number, 'date' => $r->date, 'supplier' => $r->supplier, 'due_date' => $r->due_date,
                'total' => $r->total, 'paid' => $r->paid_amount, 'returned' => $r->returned_amount, 'balance' => $r->balance_due, 'status' => $status[$r->payment_status] ?? $r->payment_status,
                '_link' => "/purchases/invoices/{$r->id}"])->all(),
            'totals' => array_merge(['number' => $rows->count().' faktur'], $this->sumRows($rows, ['total' => 'total', 'paid_amount' => 'paid', 'returned_amount' => 'returned', 'balance_due' => 'balance'])),
        ];
    }

    private function purchaseBySupplier(array $f): array
    {
        $rows = DB::table('purchase_invoices as pi')->join('suppliers as sp', 'sp.id', '=', 'pi.supplier_id')
            ->where('pi.business_id', CurrentBusiness::id())->where('pi.status', 'posted')->where('pi.is_opening', false)->whereBetween('pi.date', [$f['from'], $f['to']])
            ->groupBy('pi.supplier_id', 'sp.name')
            ->selectRaw('pi.supplier_id as k, sp.name as label, COUNT(*) as cnt, SUM(pi.total) as total, SUM(pi.paid_amount) as paid, SUM(pi.returned_amount) as returned, SUM(pi.balance_due) as balance')
            ->orderByDesc('total')->get();
        $total = $this->d($rows->sum('total'));

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Supplier', 'type' => 'text'], ['key' => 'cnt', 'label' => 'Faktur', 'type' => 'int'], ['key' => 'total', 'label' => 'Total pembelian', 'type' => 'money'],
                ['key' => 'paid', 'label' => 'Dibayar', 'type' => 'money'], ['key' => 'returned', 'label' => 'Retur', 'type' => 'money'], ['key' => 'balance', 'label' => 'Sisa hutang', 'type' => 'money'],
                ['key' => 'share', 'label' => 'Porsi', 'type' => 'pct'],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'cnt' => (int) $r->cnt, 'total' => $this->d($r->total), 'paid' => $this->d($r->paid), 'returned' => $this->d($r->returned),
                'balance' => $this->d($r->balance), 'share' => $this->pct($r->total, $total), '_link' => "/reports/purchase-by-invoice?supplier={$r->k}&from={$f['from']}&to={$f['to']}"])->all(),
            'totals' => array_merge(['label' => 'Total', 'cnt' => (int) $rows->sum('cnt')], $this->sumRows($rows, ['total', 'paid', 'returned', 'balance']), ['share' => $rows->isEmpty() ? null : '100.00']),
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => 'total', 'limit' => 12],
        ];
    }

    private function purchaseByProduct(array $f): array
    {
        $q = DB::table('goods_receipt_items as gi')->join('goods_receipts as g', 'g.id', '=', 'gi.goods_receipt_id')->join('products as p', 'p.id', '=', 'gi.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.base_unit_id')
            ->where('g.business_id', CurrentBusiness::id())->where('g.status', 'posted')->whereBetween('g.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['supplier'], fn ($q, $v) => $q->where('g.supplier_id', $v))->when($f['warehouse'], fn ($q, $v) => $q->where('g.warehouse_id', $v))
            ->when($f['category'], fn ($q, $v) => $q->where('p.category_id', $v))->when($f['brand'], fn ($q, $v) => $q->where('p.brand_id', $v))
            ->groupBy('gi.product_id', 'p.name', 'p.variant_name', 'p.sku', 'u.code')
            ->selectRaw("gi.product_id as k, TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, ''))) as label, p.sku as sub, u.code as unit, COUNT(DISTINCT g.id) as cnt,
                SUM(gi.base_qty) as qty, SUM(gi.returned_qty) as returned_qty, SUM(gi.total_cost) as total, MIN(gi.unit_cost) as min_cost, MAX(gi.unit_cost) as max_cost")
            ->orderByDesc('total');
        $rows = $q->get();

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Produk', 'type' => 'text'], ['key' => 'cnt', 'label' => 'Penerimaan', 'type' => 'int'], ['key' => 'qty', 'label' => 'Qty diterima', 'type' => 'qty'],
                ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'], ['key' => 'returned_qty', 'label' => 'Qty diretur', 'type' => 'qty'],
                ['key' => 'total', 'label' => 'Nilai beli', 'type' => 'money', 'perm' => self::COST], ['key' => 'avg', 'label' => 'Harga rata-rata', 'type' => 'money', 'perm' => self::COST],
                ['key' => 'range', 'label' => 'Rentang harga', 'type' => 'text', 'perm' => self::COST],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'sub' => $r->sub, 'cnt' => (int) $r->cnt, 'qty' => $this->d($r->qty, 4), 'unit' => $r->unit, 'returned_qty' => $this->d($r->returned_qty, 4),
                'total' => $this->d($r->total), 'avg' => Dec::isPositive((string) $r->qty) ? Dec::div((string) $r->total, (string) $r->qty, 2) : '0.00',
                'range' => Dec::cmp((string) $r->min_cost, (string) $r->max_cost) === 0 ? null : 'Rp'.number_format((float) $r->min_cost, 0, ',', '.').' – Rp'.number_format((float) $r->max_cost, 0, ',', '.'),
                '_link' => "/products/{$r->k}"])->all(),
            'totals' => array_merge(['label' => 'Total'], $this->sumRows($rows, ['total'])),
            'notes' => ['Harga per satuan dasar, sudah termasuk biaya tambahan (ongkir dsb.) yang dibebankan ke HPP.'],
        ];
    }

    // ───────────────────────────── Persediaan ─────────────────────────────

    private function stockPosition(array $f): array
    {
        $q = DB::table('products as p')->leftJoin('product_categories as c', 'c.id', '=', 'p.category_id')->leftJoin('units as u', 'u.id', '=', 'p.base_unit_id')
            ->where('p.business_id', CurrentBusiness::id())->whereNull('p.deleted_at')->where('p.track_stock', true)->where('p.has_variants', false)->whereIn('p.type', ['goods', 'raw_material'])
            ->when($f['category'], fn ($q, $v) => $q->where('p.category_id', $v))->when($f['brand'], fn ($q, $v) => $q->where('p.brand_id', $v));
        if ($f['warehouse']) {
            $q->leftJoin('warehouse_stocks as ws', fn ($j) => $j->on('ws.product_id', '=', 'p.id')->where('ws.warehouse_id', $f['warehouse']))
                ->selectRaw('COALESCE(ws.qty, 0) as qty, COALESCE(ws.qty, 0) * CASE WHEN p.stock_qty > 0 THEN p.stock_value / p.stock_qty ELSE 0 END as value');
        } else {
            $q->selectRaw('p.stock_qty as qty, p.stock_value as value');
        }
        $rows = $q->addSelect('p.id', 'p.sku', 'p.name', 'p.variant_name', 'p.min_stock', 'u.code as unit', 'c.name as category')
            ->selectRaw('CASE WHEN p.stock_qty > 0 THEN p.stock_value / p.stock_qty ELSE 0 END as avg_cost')
            ->orderBy('p.name')->get();
        $status = fn ($r) => (float) $r->qty <= 0 ? 'Habis' : ((float) $r->min_stock > 0 && (float) $r->qty <= (float) $r->min_stock ? 'Menipis' : 'Aman');

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Produk', 'type' => 'text'], ['key' => 'category', 'label' => 'Kategori', 'type' => 'text'], ['key' => 'qty', 'label' => 'Stok', 'type' => 'qty'],
                ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'], ['key' => 'min', 'label' => 'Stok minimum', 'type' => 'qty'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                ['key' => 'avg_cost', 'label' => 'HPP rata-rata', 'type' => 'money', 'perm' => self::COST], ['key' => 'value', 'label' => 'Nilai persediaan', 'type' => 'money', 'perm' => self::COST],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => trim($r->name.' '.$r->variant_name), 'sub' => $r->sku, 'category' => $r->category, 'qty' => $this->d($r->qty, 4), 'unit' => $r->unit,
                'min' => $this->d($r->min_stock, 4), 'status' => $status($r), 'avg_cost' => $this->d($r->avg_cost), 'value' => $this->d($r->value), '_link' => "/inventory/card/{$r->id}"])->all(),
            'totals' => ['label' => $rows->count().' produk', 'value' => $this->d($rows->sum('value'))],
            'notes' => [$f['warehouse'] ? 'Nilai per gudang dihitung dari stok gudang × HPP rata-rata produk.' : 'Stok seluruh gudang, termasuk barang yang sedang dalam perjalanan transfer.'],
        ];
    }

    private function stockMovement(array $f): array
    {
        $bid = CurrentBusiness::id();
        $from = $f['from'].' 00:00:00';
        $to = $f['to'].' 23:59:59';
        $signedQty = "CASE WHEN m.direction = 'in' THEN m.qty ELSE -m.qty END";
        $signedVal = "CASE WHEN m.direction = 'in' THEN m.total_cost ELSE -m.total_cost END";
        $q = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')->leftJoin('units as u', 'u.id', '=', 'p.base_unit_id')
            ->where('m.business_id', $bid)->where('m.date', '<=', $to)
            ->when($f['warehouse'], fn ($q, $v) => $q->where('m.warehouse_id', $v), fn ($q) => $q->where('m.affects_cost', true))
            ->when($f['category'], fn ($q, $v) => $q->where('p.category_id', $v))->when($f['brand'], fn ($q, $v) => $q->where('p.brand_id', $v))
            ->groupBy('m.product_id', 'p.name', 'p.variant_name', 'p.sku', 'u.code')
            ->selectRaw("m.product_id as k, TRIM(CONCAT(p.name, ' ', COALESCE(p.variant_name, ''))) as label, p.sku as sub, u.code as unit,
                SUM(CASE WHEN m.date < ? THEN {$signedQty} ELSE 0 END) as opening,
                SUM(CASE WHEN m.date >= ? AND m.is_reversed = 0 AND m.reversal_of_id IS NULL AND m.direction = 'in' THEN m.qty ELSE 0 END) as qty_in,
                SUM(CASE WHEN m.date >= ? AND m.is_reversed = 0 AND m.reversal_of_id IS NULL AND m.direction = 'out' THEN m.qty ELSE 0 END) as qty_out,
                SUM({$signedQty}) as closing, SUM({$signedVal}) as closing_value", [$from, $from, $from])
            ->havingRaw('opening <> 0 OR qty_in <> 0 OR qty_out <> 0 OR closing <> 0')->orderBy('label');
        $rows = $q->get();

        return [
            'columns' => [
                ['key' => 'label', 'label' => 'Produk', 'type' => 'text'], ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'], ['key' => 'opening', 'label' => 'Stok awal', 'type' => 'qty'],
                ['key' => 'qty_in', 'label' => 'Masuk', 'type' => 'qty'], ['key' => 'qty_out', 'label' => 'Keluar', 'type' => 'qty'], ['key' => 'closing', 'label' => 'Stok akhir', 'type' => 'qty'],
                ['key' => 'closing_value', 'label' => 'Nilai akhir', 'type' => 'money', 'perm' => self::COST],
            ],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'sub' => $r->sub, 'unit' => $r->unit, 'opening' => $this->d($r->opening, 4), 'qty_in' => $this->d($r->qty_in, 4),
                'qty_out' => $this->d($r->qty_out, 4), 'closing' => $this->d($r->closing, 4), 'closing_value' => $this->d($r->closing_value),
                '_link' => "/inventory/card/{$r->k}?from={$f['from']}&to={$f['to']}"])->all(),
            'totals' => ['label' => $rows->count().' produk', 'closing_value' => $this->d($rows->sum('closing_value'))],
            'notes' => ['Masuk/keluar tidak menghitung transaksi yang dibatalkan beserta pembaliknya; stok awal & akhir tetap memperhitungkan semuanya.'],
        ];
    }

    // ───────────────────────────── Keuangan ─────────────────────────────

    private function expenseByCategory(array $f): array
    {
        $rows = DB::table('cash_vouchers as v')->leftJoin('expense_categories as c', 'c.id', '=', 'v.expense_category_id')
            ->where('v.business_id', CurrentBusiness::id())->where('v.type', 'expense')->where('v.status', 'posted')->whereBetween('v.date', [$f['from'], $f['to']])
            ->groupBy('v.expense_category_id', 'c.name')
            ->selectRaw("v.expense_category_id as k, COALESCE(c.name, 'Tanpa kategori') as label, COUNT(*) as cnt, SUM(v.amount) as amount")->orderByDesc('amount')->get();
        $total = $this->d($rows->sum('amount'));

        return [
            'columns' => [['key' => 'label', 'label' => 'Kategori biaya', 'type' => 'text'], ['key' => 'cnt', 'label' => 'Transaksi', 'type' => 'int'],
                ['key' => 'amount', 'label' => 'Jumlah', 'type' => 'money'], ['key' => 'share', 'label' => 'Porsi', 'type' => 'pct']],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'cnt' => (int) $r->cnt, 'amount' => $this->d($r->amount), 'share' => $this->pct($r->amount, $total),
                '_link' => "/finance/vouchers?type=expense&from={$f['from']}&to={$f['to']}"])->all(),
            'totals' => ['label' => 'Total', 'cnt' => (int) $rows->sum('cnt'), 'amount' => $total, 'share' => $rows->isEmpty() ? null : '100.00'],
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => 'amount', 'limit' => 15],
            'notes' => ['Hanya biaya yang dicatat lewat voucher kas dan sudah disetujui. Beban lain (penyusutan, jurnal manual) ada di Laba Rugi.'],
        ];
    }

    /**
     * Laba per proyek/departemen dari buku besar: jurnal mewarisi penanda dokumen sumbernya
     * (faktur, retur, nota potong, voucher biaya, jurnal manual), jadi semua akun laba rugi ikut terhitung.
     */
    private function segmentProfit(array $f, string $segment): array
    {
        $col = "je.{$segment}_id";
        $sum = fn (string $types, string $sign) => "SUM(CASE WHEN a.type IN ({$types}) THEN ".($sign === 'cr' ? 'l.credit - l.debit' : 'l.debit - l.credit').' ELSE 0 END)';
        $rows = DB::table('journal_entry_lines as l')->join('journal_entries as je', 'je.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.business_id', CurrentBusiness::id())->whereBetween('l.date', [$f['from'], $f['to']])
            ->whereIn('a.type', ['revenue', 'contra_revenue', 'cogs', 'expense', 'other_income', 'other_expense'])
            ->groupBy($col)
            ->selectRaw("{$col} as k, ".$sum("'revenue'", 'cr').' as revenue, '.$sum("'contra_revenue'", 'dr').' as contra, '.$sum("'cogs'", 'dr').' as cogs, '
                .$sum("'expense','other_expense'", 'dr').' as expense, '.$sum("'other_income'", 'cr').' as other_income')
            ->get()->keyBy(fn ($r) => (string) ($r->k ?? '0'));
        $masters = $segment === 'project'
            ? Project::orderBy('code')->get(['id', 'code', 'name', 'budget', 'status'])
            : Department::orderBy('name')->get(['id', 'code', 'name']);
        $out = [];
        $line = function (string $label, object $r, ?Model $m) use ($segment, $f) {
            $net = Dec::sub($this->d($r->revenue ?? 0), $this->d($r->contra ?? 0), 2);
            $cogs = $this->d($r->cogs ?? 0);
            $gross = Dec::sub($net, $cogs, 2);
            $expense = Dec::sub($this->d($r->expense ?? 0), $this->d($r->other_income ?? 0), 2);
            $profit = Dec::sub($gross, $expense, 2);
            $row = ['label' => $label, 'net_sales' => $net, 'cogs' => $cogs, 'gross_profit' => $gross, 'expense' => $expense, 'net_profit' => $profit,
                'margin' => $this->pct($profit, $net, true)];
            if ($segment === 'project') {
                $budget = $m ? $this->d($m->budget) : '0';
                $row += ['status' => $m ? (Project::STATUSES[$m->status] ?? $m->status) : '—', 'budget' => Dec::isPositive($budget) ? $budget : null,
                    'budget_used' => Dec::isPositive($budget) ? $this->pct(Dec::add($cogs, $this->d($r->expense ?? 0), 2), $budget) : null];
            }
            if ($m) {
                $row['_link'] = "/accounting/journals?from={$f['from']}&to={$f['to']}&{$segment}={$m->id}";
            }

            return $row;
        };
        foreach ($masters as $m) {
            $r = $rows[(string) $m->id] ?? null;
            if (! $r && ($segment === 'department' || $m->status !== 'active')) {
                continue; // proyek aktif tetap tampil walau belum ada transaksi
            }
            $out[] = $line(($m->code ? "{$m->code} · " : '').$m->name, $r ?? (object) [], $m);
        }
        if (isset($rows['0'])) {
            $out[] = $line($segment === 'project' ? 'Tanpa proyek' : 'Tanpa departemen', $rows['0'], null);
        }
        $tot = fn ($k) => Dec::sum(array_map(fn ($r) => $r[$k], $out), 2);
        $columns = [['key' => 'label', 'label' => $segment === 'project' ? 'Proyek' : 'Departemen', 'type' => 'text']];
        if ($segment === 'project') {
            $columns[] = ['key' => 'status', 'label' => 'Status', 'type' => 'text'];
        }
        $columns = array_merge($columns, [
            ['key' => 'net_sales', 'label' => 'Penjualan bersih', 'type' => 'money'], ['key' => 'cogs', 'label' => 'HPP', 'type' => 'money'],
            ['key' => 'gross_profit', 'label' => 'Laba kotor', 'type' => 'money'], ['key' => 'expense', 'label' => 'Biaya (net)', 'type' => 'money'],
            ['key' => 'net_profit', 'label' => 'Laba bersih', 'type' => 'money'], ['key' => 'margin', 'label' => 'Margin', 'type' => 'pct'],
        ]);
        if ($segment === 'project') {
            $columns[] = ['key' => 'budget', 'label' => 'Anggaran', 'type' => 'money'];
            $columns[] = ['key' => 'budget_used', 'label' => 'Biaya / anggaran', 'type' => 'pct'];
        }
        $net = $tot('net_sales');

        return [
            'columns' => $columns,
            'rows' => $out,
            'totals' => ['label' => 'Total', 'net_sales' => $net, 'cogs' => $tot('cogs'), 'gross_profit' => $tot('gross_profit'), 'expense' => $tot('expense'),
                'net_profit' => $tot('net_profit'), 'margin' => $this->pct($tot('net_profit'), $net, true)],
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => 'net_profit', 'limit' => 15],
            'notes' => ['Dihitung dari jurnal: faktur, retur, nota potong, voucher biaya/pendapatan, dan jurnal manual yang ditandai '.($segment === 'project' ? 'proyek' : 'departemen').'.',
                'Biaya (net) = beban operasional & non-operasional dikurangi pendapatan lain-lain.'],
        ];
    }

    // ───────────────────────────── Tambahan (setara Beecloud) ─────────────────────────────

    private function cashDetail(array $f): array
    {
        $rows = DB::table('cash_transactions as t')->join('cash_accounts as a', 'a.id', '=', 't.cash_account_id')
            ->where('t.business_id', CurrentBusiness::id())->whereBetween('t.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['cash_account'], fn ($q, $v) => $q->where('t.cash_account_id', $v))
            ->orderBy('t.date')->orderBy('t.id')->limit(10000)
            ->get(['t.date', 't.direction', 't.type', 't.amount', 't.reference_number', 't.description', 'a.name as account', 't.cash_account_id']);
        $labels = ['sale' => 'Penjualan', 'receivable_payment' => 'Pelunasan piutang', 'purchase_payment' => 'Bayar supplier', 'expense' => 'Biaya', 'other_income' => 'Pendapatan lain',
            'opening' => 'Saldo awal', 'transfer_in' => 'Transfer masuk', 'transfer_out' => 'Transfer keluar', 'sales_refund' => 'Refund pelanggan', 'purchase_refund' => 'Refund supplier',
            'pos_over' => 'Kas lebih', 'pos_short' => 'Kas kurang', 'down_payment' => 'Uang muka', 'giro_in' => 'Giro cair (masuk)', 'giro_out' => 'Giro cair (keluar)', 'reversal' => 'Pembatalan'];

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'], ['key' => 'account', 'label' => 'Akun', 'type' => 'text'], ['key' => 'type', 'label' => 'Jenis', 'type' => 'text'],
                ['key' => 'number', 'label' => 'No. bukti', 'type' => 'text'], ['key' => 'description', 'label' => 'Keterangan', 'type' => 'text'],
                ['key' => 'in', 'label' => 'Masuk', 'type' => 'money'], ['key' => 'out', 'label' => 'Keluar', 'type' => 'money']],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'account' => $r->account, 'type' => $labels[$r->type] ?? $r->type, 'number' => $r->reference_number, 'description' => $r->description,
                'in' => $r->direction === 'in' ? $r->amount : null, 'out' => $r->direction === 'out' ? $r->amount : null, '_link' => "/finance/cash/{$r->cash_account_id}?from={$f['from']}&to={$f['to']}"])->all(),
            'totals' => ['date' => $rows->count().' mutasi', 'in' => $this->d($rows->where('direction', 'in')->sum('amount')), 'out' => $this->d($rows->where('direction', 'out')->sum('amount'))],
            'notes' => ['Termasuk pembatalan (pembalik) agar jumlahnya sama dengan kartu kas.'],
        ];
    }

    private function receiptsBySalesman(array $f): array
    {
        $rows = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->leftJoin('employees as e', 'e.id', '=', 's.salesman_id')
            ->where('p.business_id', CurrentBusiness::id())->where('p.is_void', false)->where('m.type', '!=', 'credit')
            ->whereBetween('p.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->groupBy('s.salesman_id', 'e.name')
            ->selectRaw("COALESCE(e.name, 'Tanpa salesman') as label, COUNT(DISTINCT s.id) as invoices, SUM(CASE WHEN p.kind = 'receivable' THEN p.amount ELSE 0 END) as receivable, SUM(CASE WHEN p.kind = 'receivable' THEN 0 ELSE p.amount END) as cash, SUM(p.amount) as total")
            ->orderByDesc('total')->get();
        $total = $this->d($rows->sum('total'));

        return [
            'columns' => [['key' => 'label', 'label' => 'Salesman', 'type' => 'text'], ['key' => 'invoices', 'label' => 'Faktur', 'type' => 'int'],
                ['key' => 'cash', 'label' => 'Dibayar saat transaksi', 'type' => 'money'], ['key' => 'receivable', 'label' => 'Pelunasan piutang', 'type' => 'money'],
                ['key' => 'total', 'label' => 'Total diterima', 'type' => 'money'], ['key' => 'share', 'label' => 'Porsi', 'type' => 'pct']],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'invoices' => (int) $r->invoices, 'cash' => $this->d($r->cash), 'receivable' => $this->d($r->receivable),
                'total' => $this->d($r->total), 'share' => $this->pct($r->total, $total)])->all(),
            'totals' => ['label' => 'Total', 'invoices' => (int) $rows->sum('invoices'), 'cash' => $this->d($rows->sum('cash')), 'receivable' => $this->d($rows->sum('receivable')), 'total' => $total],
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => 'total', 'limit' => 15],
            'notes' => ['Uang yang benar-benar diterima (tanpa bagian tempo/piutang). Uang muka & giro belum cair tidak termasuk.'],
        ];
    }

    private function downPaymentBalance(array $f): array
    {
        $rows = DB::table('down_payments as d')->leftJoin('customers as c', 'c.id', '=', 'd.customer_id')->leftJoin('suppliers as s', 's.id', '=', 'd.supplier_id')
            ->where('d.business_id', CurrentBusiness::id())->where('d.status', '!=', 'void')
            ->when($f['customer'], fn ($q, $v) => $q->where('d.customer_id', $v))->when($f['supplier'], fn ($q, $v) => $q->where('d.supplier_id', $v))
            ->groupBy('d.party_type', 'd.customer_id', 'd.supplier_id', 'c.name', 's.name')
            ->selectRaw('d.party_type, COALESCE(c.name, s.name) as party, COUNT(*) as cnt, SUM(d.amount) as amount, SUM(d.applied_amount) as applied, SUM(d.amount - d.applied_amount) as remaining, MAX(d.date) as last_date')
            ->orderBy('d.party_type')->orderByDesc('remaining')->get();

        return [
            'columns' => [['key' => 'type', 'label' => 'Jenis', 'type' => 'text'], ['key' => 'party', 'label' => 'Pelanggan / supplier', 'type' => 'text'], ['key' => 'cnt', 'label' => 'Transaksi', 'type' => 'int'],
                ['key' => 'amount', 'label' => 'Uang muka', 'type' => 'money'], ['key' => 'applied', 'label' => 'Sudah dipakai', 'type' => 'money'], ['key' => 'remaining', 'label' => 'Sisa', 'type' => 'money'],
                ['key' => 'last_date', 'label' => 'Terakhir', 'type' => 'date']],
            'rows' => $rows->map(fn ($r) => ['type' => $r->party_type === 'customer' ? 'Dari pelanggan' : 'Ke supplier', 'party' => $r->party, 'cnt' => (int) $r->cnt, 'amount' => $this->d($r->amount),
                'applied' => $this->d($r->applied), 'remaining' => $this->d($r->remaining), 'last_date' => $r->last_date, '_link' => '/finance/down-payments?party_type='.$r->party_type])->all(),
            'totals' => ['type' => 'Total', 'cnt' => (int) $rows->sum('cnt'), 'amount' => $this->d($rows->sum('amount')), 'applied' => $this->d($rows->sum('applied')), 'remaining' => $this->d($rows->sum('remaining'))],
            'notes' => ['Uang muka pelanggan = kewajiban (titipan), uang muka supplier = aset, sampai dipakai melunasi faktur.'],
        ];
    }

    /** Neraca lajur: saldo awal + mutasi = neraca saldo, lalu dipisah ke kolom laba rugi dan neraca. */
    private function worksheet(array $f): array
    {
        $tb = app(AccountingReports::class)->trialBalance($f['from'], $f['to']);
        $pl = ['revenue', 'contra_revenue', 'cogs', 'expense', 'other_income', 'other_expense'];
        $rows = collect($tb['rows'])->map(function ($r) use ($pl) {
            $end = (string) $r['ending'];
            $dr = Dec::isPositive($end) ? $end : '0.00';
            $cr = Dec::isNegative($end) ? Dec::neg($end, 2) : '0.00';
            $isPl = in_array($r['type'], $pl, true);

            return ['code' => $r['code'], 'name' => $r['name'], 'opening' => $this->d($r['opening']), 'debit' => $this->d($r['debit']), 'credit' => $this->d($r['credit']),
                'tb_dr' => $dr, 'tb_cr' => $cr, 'pl_dr' => $isPl ? $dr : null, 'pl_cr' => $isPl ? $cr : null, 'bs_dr' => $isPl ? null : $dr, 'bs_cr' => $isPl ? null : $cr];
        });
        $sum = fn ($k) => Dec::sum($rows->pluck($k)->filter()->all(), 2);
        $profit = Dec::sub($sum('pl_cr'), $sum('pl_dr'), 2); // positif = laba
        $rows->push(['code' => '', 'name' => Dec::isNegative($profit) ? 'Rugi periode berjalan' : 'Laba periode berjalan', 'opening' => null, 'debit' => null, 'credit' => null,
            'tb_dr' => null, 'tb_cr' => null, 'pl_dr' => Dec::isNegative($profit) ? null : $profit, 'pl_cr' => Dec::isNegative($profit) ? Dec::neg($profit, 2) : null,
            'bs_dr' => Dec::isNegative($profit) ? Dec::neg($profit, 2) : null, 'bs_cr' => Dec::isNegative($profit) ? null : $profit]);

        return [
            'columns' => [['key' => 'code', 'label' => 'Kode', 'type' => 'text'], ['key' => 'name', 'label' => 'Akun', 'type' => 'text'], ['key' => 'opening', 'label' => 'Saldo awal', 'type' => 'money'],
                ['key' => 'debit', 'label' => 'Mutasi debit', 'type' => 'money'], ['key' => 'credit', 'label' => 'Mutasi kredit', 'type' => 'money'],
                ['key' => 'tb_dr', 'label' => 'NS debit', 'type' => 'money'], ['key' => 'tb_cr', 'label' => 'NS kredit', 'type' => 'money'],
                ['key' => 'pl_dr', 'label' => 'LR debit', 'type' => 'money'], ['key' => 'pl_cr', 'label' => 'LR kredit', 'type' => 'money'],
                ['key' => 'bs_dr', 'label' => 'Neraca debit', 'type' => 'money'], ['key' => 'bs_cr', 'label' => 'Neraca kredit', 'type' => 'money']],
            'rows' => $rows->values()->all(),
            'totals' => ['name' => 'Total', 'debit' => $this->d($tb['total_debit']), 'credit' => $this->d($tb['total_credit']), 'tb_dr' => $sum('tb_dr'), 'tb_cr' => $sum('tb_cr'),
                'pl_dr' => $sum('pl_dr'), 'pl_cr' => $sum('pl_cr'), 'bs_dr' => $sum('bs_dr'), 'bs_cr' => $sum('bs_cr')],
            'notes' => ['NS = neraca saldo akhir periode, LR = laba rugi. Saldo awal: + debit, − kredit.', 'Kolom laba rugi berisi mutasi akun pendapatan/beban sampai akhir periode (belum ditutup ke laba ditahan).'],
        ];
    }

    private function purchaseProductHistory(array $f): array
    {
        $columns = [['key' => 'date', 'label' => 'Tanggal', 'type' => 'date'], ['key' => 'number', 'label' => 'No. penerimaan', 'type' => 'text'], ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
            ['key' => 'qty', 'label' => 'Qty', 'type' => 'qty'], ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'], ['key' => 'price', 'label' => 'Harga beli', 'type' => 'money'],
            ['key' => 'discount', 'label' => 'Diskon', 'type' => 'money'], ['key' => 'unit_cost', 'label' => 'HPP / satuan dasar', 'type' => 'money', 'perm' => self::COST], ['key' => 'total', 'label' => 'Total', 'type' => 'money']];
        if (! $f['product']) {
            return ['columns' => $columns, 'rows' => [], 'totals' => [], 'notes' => ['Pilih produk terlebih dahulu.']];
        }
        $rows = DB::table('goods_receipt_items as i')->join('goods_receipts as g', 'g.id', '=', 'i.goods_receipt_id')->join('suppliers as s', 's.id', '=', 'g.supplier_id')->leftJoin('units as u', 'u.id', '=', 'i.unit_id')
            ->leftJoin('purchase_invoices as pi', 'pi.goods_receipt_id', '=', 'g.id')
            ->where('g.business_id', CurrentBusiness::id())->where('g.status', 'posted')->where('i.product_id', $f['product'])->whereBetween('g.date', [$f['from'], $f['to']])
            ->when($f['supplier'], fn ($q, $v) => $q->where('g.supplier_id', $v))
            ->orderBy('g.date')->orderBy('g.id')->limit(5000)
            ->get(['g.date', 'g.number', 's.name as supplier', 'i.qty', 'u.code as unit', 'i.unit_price', 'i.discount', 'i.unit_cost', 'i.total_cost', 'pi.id as invoice_id']);

        return [
            'columns' => $columns,
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'number' => $r->number, 'supplier' => $r->supplier, 'qty' => $this->d($r->qty, 4), 'unit' => $r->unit, 'price' => $r->unit_price,
                'discount' => $r->discount, 'unit_cost' => $r->unit_cost, 'total' => $r->total_cost, '_link' => $r->invoice_id ? "/purchases/invoices/{$r->invoice_id}" : null])->all(),
            'totals' => ['date' => $rows->count().' penerimaan', 'qty' => $this->d($rows->sum('qty'), 4), 'total' => $this->d($rows->sum('total_cost'))],
            'notes' => ['HPP per satuan dasar sudah termasuk bagian ongkir/biaya tambahan.'],
        ];
    }

    private function purchaseOrders(array $f): array
    {
        $labels = ['draft' => 'Draft', 'approved' => 'Disetujui', 'partial' => 'Diterima sebagian', 'received' => 'Diterima semua', 'closed' => 'Ditutup', 'cancelled' => 'Dibatalkan'];
        $rows = DB::table('purchase_orders as o')->join('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->leftJoin(DB::raw('(SELECT purchase_order_id, SUM(qty) q, SUM(received_qty) r FROM purchase_order_items GROUP BY purchase_order_id) x'), 'x.purchase_order_id', '=', 'o.id')
            ->where('o.business_id', CurrentBusiness::id())->whereBetween('o.date', [$f['from'], $f['to']])->when($f['supplier'], fn ($q, $v) => $q->where('o.supplier_id', $v))
            ->orderBy('o.date')->orderBy('o.id')->limit(5000)->get(['o.id', 'o.number', 'o.date', 'o.expected_date', 'o.status', 'o.total', 's.name as supplier', 'x.q', 'x.r']);

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'date'], ['key' => 'number', 'label' => 'No. PO', 'type' => 'text'], ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
                ['key' => 'expected', 'label' => 'Rencana datang', 'type' => 'date'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'], ['key' => 'total', 'label' => 'Nilai', 'type' => 'money'],
                ['key' => 'received', 'label' => 'Diterima', 'type' => 'pct']],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'number' => $r->number, 'supplier' => $r->supplier, 'expected' => $r->expected_date, 'status' => $labels[$r->status] ?? $r->status,
                'total' => $r->total, 'received' => $this->pct($r->r ?? 0, $r->q ?? 0), '_link' => "/purchases/orders/{$r->id}"])->all(),
            'totals' => ['date' => $rows->count().' PO', 'total' => $this->d($rows->whereNotIn('status', ['cancelled'])->sum('total'))],
            'notes' => ['Total tidak termasuk PO yang dibatalkan.'],
        ];
    }

    private function salesOrders(array $f): array
    {
        $rows = DB::table('sales_orders as o')->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin(DB::raw('(SELECT sales_order_id, SUM(qty) q, SUM(delivered_qty) d FROM sales_order_items GROUP BY sales_order_id) x'), 'x.sales_order_id', '=', 'o.id')
            ->where('o.business_id', CurrentBusiness::id())->whereBetween('o.date', [$f['from'], $f['to']])->when($f['customer'], fn ($q, $v) => $q->where('o.customer_id', $v))
            ->orderBy('o.date')->orderBy('o.id')->limit(5000)->get(['o.id', 'o.kind', 'o.number', 'o.date', 'o.status', 'o.total', 'c.name as customer', 'x.q', 'x.d']);
        $label = fn ($r) => ($r->kind === 'quotation' ? SalesOrder::QUOTATION_STATUSES : SalesOrder::ORDER_STATUSES)[$r->status] ?? $r->status;

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'date'], ['key' => 'kind', 'label' => 'Jenis', 'type' => 'text'], ['key' => 'number', 'label' => 'Nomor', 'type' => 'text'],
                ['key' => 'customer', 'label' => 'Pelanggan', 'type' => 'text'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'], ['key' => 'total', 'label' => 'Nilai', 'type' => 'money'],
                ['key' => 'delivered', 'label' => 'Terkirim', 'type' => 'pct']],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'kind' => $r->kind === 'quotation' ? 'Penawaran' : 'Sales Order', 'number' => $r->number, 'customer' => $r->customer,
                'status' => $label($r), 'total' => $r->total, 'delivered' => $r->kind === 'order' ? $this->pct($r->d ?? 0, $r->q ?? 0) : null, '_link' => "/sales-orders/{$r->id}"])->all(),
            'totals' => ['date' => $rows->count().' dokumen', 'total' => $this->d($rows->where('kind', 'order')->whereNotIn('status', ['cancelled'])->sum('total'))],
            'notes' => ['Total = nilai Sales Order yang tidak dibatalkan (penawaran tidak dijumlah).'],
        ];
    }

    private function stockByCategory(array $f): array
    {
        $q = DB::table('products as p')->leftJoin('product_categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.business_id', CurrentBusiness::id())->whereNull('p.deleted_at')->where('p.track_stock', true)->where('p.has_variants', false)->whereIn('p.type', ['goods', 'raw_material']);
        if ($f['warehouse']) {
            $q->leftJoin('warehouse_stocks as ws', fn ($j) => $j->on('ws.product_id', '=', 'p.id')->where('ws.warehouse_id', $f['warehouse']))
                ->selectRaw('SUM(COALESCE(ws.qty, 0)) as qty, SUM(COALESCE(ws.qty, 0) * CASE WHEN p.stock_qty > 0 THEN p.stock_value / p.stock_qty ELSE 0 END) as value');
        } else {
            $q->selectRaw('SUM(p.stock_qty) as qty, SUM(p.stock_value) as value');
        }
        $rows = $q->groupBy('p.category_id', 'c.name')->selectRaw("COALESCE(c.name, 'Tanpa kategori') as label, COUNT(*) as products, SUM(CASE WHEN p.stock_qty <= 0 THEN 1 ELSE 0 END) as empty_count")
            ->orderByDesc('value')->get();
        $total = $this->d($rows->sum('value'));

        return [
            'columns' => [['key' => 'label', 'label' => 'Kategori', 'type' => 'text'], ['key' => 'products', 'label' => 'Produk', 'type' => 'int'], ['key' => 'empty', 'label' => 'Stok habis', 'type' => 'int'],
                ['key' => 'qty', 'label' => 'Qty (satuan dasar)', 'type' => 'qty'], ['key' => 'value', 'label' => 'Nilai persediaan', 'type' => 'money', 'perm' => self::COST],
                ['key' => 'share', 'label' => 'Porsi nilai', 'type' => 'pct', 'perm' => self::COST]],
            'rows' => $rows->map(fn ($r) => ['label' => $r->label, 'products' => (int) $r->products, 'empty' => (int) $r->empty_count, 'qty' => $this->d($r->qty, 4), 'value' => $this->d($r->value),
                'share' => $this->pct($r->value, $total)])->all(),
            'totals' => ['label' => 'Total', 'products' => (int) $rows->sum('products'), 'empty' => (int) $rows->sum('empty_count'), 'value' => $total],
            'chart' => ['type' => 'bar', 'x' => 'label', 'y' => 'value', 'limit' => 15],
        ];
    }

    private function stockAdjustments(array $f): array
    {
        $types = ['adjustment_in', 'adjustment_out', 'opname_in', 'opname_out', 'damaged', 'lost', 'internal_use', 'transfer_loss'];
        $rows = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->where('m.business_id', CurrentBusiness::id())->whereIn('m.type', $types)->where('m.is_reversed', false)->whereNull('m.reversal_of_id')
            ->whereBetween('m.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['warehouse'], fn ($q, $v) => $q->where('m.warehouse_id', $v))->when($f['category'], fn ($q, $v) => $q->where('p.category_id', $v))
            ->orderBy('m.date')->orderBy('m.id')->limit(10000)
            ->get(['m.date', 'm.type', 'm.direction', 'm.qty', 'm.total_cost', 'm.reference_number', 'm.reason', 'p.id as product_id', 'p.sku', 'p.name', 'w.name as warehouse']);

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'], ['key' => 'type', 'label' => 'Jenis', 'type' => 'text'], ['key' => 'product', 'label' => 'Produk', 'type' => 'text'],
                ['key' => 'warehouse', 'label' => 'Gudang', 'type' => 'text'], ['key' => 'qty', 'label' => 'Qty (±)', 'type' => 'qty'], ['key' => 'value', 'label' => 'Nilai (±)', 'type' => 'money', 'perm' => self::COST],
                ['key' => 'number', 'label' => 'Dokumen', 'type' => 'text'], ['key' => 'reason', 'label' => 'Keterangan', 'type' => 'text']],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'type' => StockMovement::TYPES[$r->type] ?? $r->type, 'product' => "{$r->name} ({$r->sku})", 'warehouse' => $r->warehouse,
                'qty' => $r->direction === 'in' ? $this->d($r->qty, 4) : Dec::neg($r->qty, 4), 'value' => $r->direction === 'in' ? $this->d($r->total_cost) : Dec::neg($r->total_cost, 2),
                'number' => $r->reference_number, 'reason' => $r->reason, '_link' => "/inventory/card/{$r->product_id}"])->all(),
            'totals' => ['date' => $rows->count().' penyesuaian', 'value' => Dec::sum($rows->map(fn ($r) => $r->direction === 'in' ? (string) $r->total_cost : Dec::neg($r->total_cost, 2))->all(), 2)],
            'notes' => ['Nilai negatif = persediaan berkurang (rugi). Pembatalan tidak ditampilkan.'],
        ];
    }

    private function stockTransfers(array $f): array
    {
        $rows = DB::table('stock_transfer_items as i')->join('stock_transfers as t', 't.id', '=', 'i.stock_transfer_id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->join('warehouses as a', 'a.id', '=', 't.from_warehouse_id')->join('warehouses as b', 'b.id', '=', 't.to_warehouse_id')
            ->where('t.business_id', CurrentBusiness::id())->whereBetween('t.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])->whereNotIn('t.status', ['cancelled', 'rejected'])
            ->when($f['warehouse'], fn ($q, $v) => $q->where(fn ($w) => $w->where('t.from_warehouse_id', $v)->orWhere('t.to_warehouse_id', $v)))
            ->orderBy('t.date')->orderBy('t.id')->limit(10000)
            ->get(['t.id', 't.number', 't.date', 't.status', 'a.name as source', 'b.name as dest', 'p.sku', 'p.name', 'i.qty_requested', 'i.qty_sent', 'i.qty_received']);

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'], ['key' => 'number', 'label' => 'No. transfer', 'type' => 'text'], ['key' => 'route', 'label' => 'Dari → ke', 'type' => 'text'],
                ['key' => 'product', 'label' => 'Produk', 'type' => 'text'], ['key' => 'requested', 'label' => 'Diminta', 'type' => 'qty'], ['key' => 'sent', 'label' => 'Dikirim', 'type' => 'qty'],
                ['key' => 'received', 'label' => 'Diterima', 'type' => 'qty'], ['key' => 'diff', 'label' => 'Selisih', 'type' => 'qty'], ['key' => 'status', 'label' => 'Status', 'type' => 'text']],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'number' => $r->number, 'route' => "{$r->source} → {$r->dest}", 'product' => "{$r->name} ({$r->sku})", 'requested' => $this->d($r->qty_requested, 4),
                'sent' => $this->d($r->qty_sent, 4), 'received' => $this->d($r->qty_received, 4),
                'diff' => in_array($r->status, ['received', 'completed'], true) ? Dec::sub($r->qty_received ?? 0, $r->qty_sent ?? 0, 4) : null,
                'status' => StockTransfer::STATUSES[$r->status] ?? $r->status, '_link' => "/inventory/transfers/{$r->id}"])->all(),
            'totals' => ['date' => $rows->pluck('id')->unique()->count().' transfer'],
        ];
    }

    private function opnameAnalysis(array $f): array
    {
        $rows = DB::table('stock_opname_items as i')->join('stock_opnames as o', 'o.id', '=', 'i.stock_opname_id')->join('products as p', 'p.id', '=', 'i.product_id')->join('warehouses as w', 'w.id', '=', 'o.warehouse_id')
            ->where('o.business_id', CurrentBusiness::id())->where('o.status', 'approved')->whereBetween('o.date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['warehouse'], fn ($q, $v) => $q->where('o.warehouse_id', $v))->when($f['category'], fn ($q, $v) => $q->where('p.category_id', $v))
            ->orderBy('o.date')->orderByRaw('ABS(i.difference_value) DESC')->limit(10000)
            ->get(['o.id', 'o.number', 'o.date', 'w.name as warehouse', 'p.sku', 'p.name', 'i.system_qty', 'i.physical_qty', 'i.difference', 'i.difference_value']);

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'datetime'], ['key' => 'number', 'label' => 'No. opname', 'type' => 'text'], ['key' => 'warehouse', 'label' => 'Gudang', 'type' => 'text'],
                ['key' => 'product', 'label' => 'Produk', 'type' => 'text'], ['key' => 'system', 'label' => 'Stok sistem', 'type' => 'qty'], ['key' => 'physical', 'label' => 'Stok fisik', 'type' => 'qty'],
                ['key' => 'diff', 'label' => 'Selisih', 'type' => 'qty'], ['key' => 'value', 'label' => 'Nilai selisih', 'type' => 'money', 'perm' => self::COST]],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'number' => $r->number, 'warehouse' => $r->warehouse, 'product' => "{$r->name} ({$r->sku})", 'system' => $this->d($r->system_qty, 4),
                'physical' => $this->d($r->physical_qty, 4), 'diff' => $this->d($r->difference, 4), 'value' => $this->d($r->difference_value), '_link' => "/inventory/opnames/{$r->id}"])->all(),
            'totals' => ['date' => $rows->count().' baris', 'value' => $this->d($rows->sum('difference_value')),
                'diff' => $rows->filter(fn ($r) => ! Dec::isZero((string) $r->difference))->count().' produk selisih'],
            'notes' => ['Hanya opname yang sudah disetujui. Diurutkan dari selisih nilai terbesar.'],
        ];
    }

    private function productionsReport(array $f): array
    {
        $rows = DB::table('productions as x')->join('products as p', 'p.id', '=', 'x.product_id')->join('warehouses as w', 'w.id', '=', 'x.warehouse_id')
            ->where('x.business_id', CurrentBusiness::id())->where('x.status', 'posted')->whereBetween('x.date', [$f['from'], $f['to']])
            ->when($f['warehouse'], fn ($q, $v) => $q->where('x.warehouse_id', $v))->orderBy('x.date')->limit(5000)
            ->get(['x.id', 'x.number', 'x.date', 'p.name', 'p.sku', 'w.name as warehouse', 'x.output_qty', 'x.material_cost', 'x.overhead_cost', 'x.total_cost', 'x.unit_cost']);

        return [
            'columns' => [['key' => 'date', 'label' => 'Tanggal', 'type' => 'date'], ['key' => 'number', 'label' => 'No. produksi', 'type' => 'text'], ['key' => 'product', 'label' => 'Barang jadi', 'type' => 'text'],
                ['key' => 'warehouse', 'label' => 'Gudang', 'type' => 'text'], ['key' => 'qty', 'label' => 'Hasil', 'type' => 'qty'], ['key' => 'material', 'label' => 'Bahan', 'type' => 'money', 'perm' => self::COST],
                ['key' => 'overhead', 'label' => 'Overhead', 'type' => 'money', 'perm' => self::COST], ['key' => 'total', 'label' => 'Total biaya', 'type' => 'money', 'perm' => self::COST],
                ['key' => 'unit_cost', 'label' => 'HPP / unit', 'type' => 'money', 'perm' => self::COST]],
            'rows' => $rows->map(fn ($r) => ['date' => $r->date, 'number' => $r->number, 'product' => "{$r->name} ({$r->sku})", 'warehouse' => $r->warehouse, 'qty' => $this->d($r->output_qty, 4),
                'material' => $r->material_cost, 'overhead' => $r->overhead_cost, 'total' => $r->total_cost, 'unit_cost' => $r->unit_cost, '_link' => "/production/{$r->id}"])->all(),
            'totals' => ['date' => $rows->count().' produksi', 'material' => $this->d($rows->sum('material_cost')), 'overhead' => $this->d($rows->sum('overhead_cost')), 'total' => $this->d($rows->sum('total_cost'))],
        ];
    }

    // ───────────────────────────── Util ─────────────────────────────

    public function normalize(array $f): array
    {
        $date = fn ($v, $d) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $d;
        $out = ['from' => $date($f['from'] ?? null, now()->startOfMonth()->toDateString()), 'to' => $date($f['to'] ?? null, now()->toDateString())];
        if ($out['from'] > $out['to']) {
            [$out['from'], $out['to']] = [$out['to'], $out['from']];
        }
        foreach (['branch', 'warehouse', 'customer', 'supplier', 'salesman', 'channel', 'category', 'brand', 'product', 'cash_account', 'terminal'] as $k) {
            $out[$k] = isset($f[$k]) && ctype_digit((string) $f[$k]) ? (int) $f[$k] : null;
        }

        return $out;
    }

    public function periodLabel(string $from, string $to): string
    {
        $fmt = fn ($d) => date('j', strtotime($d)).' '.['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][(int) date('n', strtotime($d))].' '.date('Y', strtotime($d));

        return $from === $to ? $fmt($from) : $fmt($from).' – '.$fmt($to);
    }

    /** Jumlahkan kolom; $map bisa list ['a','b'] atau ['kolom_db' => 'kunci_output']. */
    private function sumRows($rows, array $map): array
    {
        $out = [];
        foreach ($map as $src => $dst) {
            $src = is_int($src) ? $dst : $src;
            $out[$dst] = Dec::sum($rows->map(fn ($r) => (string) (is_array($r) ? $r[$src] : $r->{$src}) ?: '0')->all());
        }

        return $out;
    }

    private function d($v, int $scale = 2): string
    {
        return Dec::round((string) ($v ?? '0') ?: '0', $scale);
    }

    /** Persentase a/b (2 desimal). $signed: untuk perubahan, pembagi dimutlakkan. */
    private function pct($a, $b, bool $signed = false): ?string
    {
        $b = (string) ($b ?? '0') ?: '0';
        if (Dec::isZero($b)) {
            return null;
        }

        return Dec::round(Dec::div(Dec::mul((string) $a ?: '0', '100', 6), $signed ? Dec::abs($b) : $b, 6), 2);
    }
}
