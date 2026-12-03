<?php

namespace App\Domain\Import;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\StockDocumentService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductSupplier;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * Migrasi data dari export Beecloud (file XLSX) ke Aisyah Mart.
 *
 * Yang dibawa: master data (produk + satuan + barcode + harga + kategori, pelanggan, supplier, gudang, akun kas/bank,
 * metode bayar) dan SALDO AWAL per tanggal cutover: stok per gudang dengan HPP, saldo kas/bank, faktur piutang & hutang
 * yang belum lunas, aset tetap & kewajiban lain. Riwayat transaksi lama tidak diulang (agar stok & jurnal tidak dobel);
 * file export disimpan sebagai arsip.
 *
 * File yang dibutuhkan di satu folder: produk, harga, pelanggan, supplier, stok_semua, stok_expired, piutang, hutang, neraca.
 */
class BeecloudImporter
{
    public const FILES = ['produk', 'harga', 'pelanggan', 'supplier', 'stok_semua', 'stok_expired', 'piutang', 'hutang', 'neraca'];

    /** Akun neraca Beecloud yang dipetakan ke akun kas/bank aplikasi: kode Beecloud → [kode, nama, tipe]. */
    private const CASH_MAP = [
        '110001' => ['KAS', 'Kas Utama', 'cash'],
        '110001.CSR00101' => ['LACI', 'Kas Kasir 01', 'cash'],
        '111002' => ['BANK', 'Bank BSI', 'bank'],
        '10102325' => ['SPAY', 'Kas ShopeePay', 'ewallet'],
        '243799' => ['TOPUP', 'Kas Top Up', 'cash'],
        '253689' => ['BSIAGEN', 'BSI Agen', 'bank'],
    ];

    private array $data = [];

    private array $warnings = [];

    public function __construct(private StockDocumentService $stock, private CashVoucherService $vouchers, private JournalService $journal) {}

    // ───────────────────────────── Baca file ─────────────────────────────

    public function load(string $dir): self
    {
        foreach (self::FILES as $f) {
            $path = rtrim($dir, '/\\')."/{$f}.xlsx";
            if (! is_file($path)) {
                throw new RuntimeException("File {$f}.xlsx tidak ditemukan di {$dir}.");
            }
            $this->data[$f] = $this->rows($path);
        }

        return $this;
    }

    /** Baris berjudul (header → nilai), tanpa baris "Grand Total". */
    private function rows(string $file): array
    {
        $reader = new Reader;
        $reader->open($file);
        $out = [];
        $head = null;
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = array_map(fn ($c) => $c instanceof \DateTimeInterface ? $c->format('Y-m-d') : $c, $row->toArray());
                if ($head === null) {
                    $head = array_map(fn ($h) => trim((string) $h), $cells);

                    continue;
                }
                if (in_array('Grand Total', array_map(fn ($c) => is_string($c) ? trim($c) : '', $cells), true) || array_filter($cells, fn ($c) => $c !== null && $c !== '') === []) {
                    continue;
                }
                $out[] = array_combine($head, array_pad(array_slice($cells, 0, count($head)), count($head), null));
            }
            break;
        }
        $reader->close();

        return $out;
    }

    private function s(mixed $v): string
    {
        return trim((string) ($v ?? ''));
    }

    private function n(mixed $v): string
    {
        return is_numeric($v) ? Dec::round((string) $v, 4) : '0';
    }

    // ───────────────────────────── Rencana (dry-run) ─────────────────────────────

    /** Ringkasan apa yang akan diimpor + angka pembanding dari neraca Beecloud. */
    public function plan(): array
    {
        $d = $this->data;
        $stock = $this->stockByProduct();
        $stockValue = '0';
        $stockQty = '0';
        foreach ($stock as $s) {
            foreach ($s['wh'] as $qty) {
                $stockQty = Dec::add($stockQty, $qty, 4);
                $stockValue = Dec::add($stockValue, Dec::mul($qty, $s['hpp'], 4), 4);
            }
        }
        $gl = $this->neraca();

        return [
            'products' => count($d['produk']),
            'stock_items' => count(array_filter($stock, fn ($s) => array_sum(array_map('floatval', $s['wh'])) > 0)),
            'non_stock_products' => count($d['produk']) - count($stock),
            'categories' => count(array_unique(array_filter(array_map(fn ($r) => $this->s($r['Nama Kategori']), $d['produk'])))),
            'customers' => count(array_filter($d['pelanggan'], fn ($r) => $this->s($r['Kode Mitra']) !== 'CASH')),
            'suppliers' => count($d['supplier']),
            'stock_qty' => Dec::round($stockQty, 0),
            'stock_value' => Dec::round($stockValue, 2),
            'receivables' => ['count' => count($d['piutang']), 'total' => Dec::sum(array_map(fn ($r) => $this->n($r['Total']), $d['piutang']))],
            'payables' => ['count' => count($d['hutang']), 'total' => Dec::sum(array_map(fn ($r) => $this->n($r['Sisa Bayar']), $d['hutang']))],
            'cash' => collect($gl['cash'])->map(fn ($v, $k) => ['code' => $k, 'name' => $gl['names'][$k], 'balance' => $v])->values()->all(),
            'gl' => ['inventory' => $gl['inventory'], 'receivable' => $gl['receivable'], 'payable' => $gl['payable'], 'fixed_assets' => $gl['fixed_assets'],
                'other_payable' => $gl['other_payable'], 'equity' => $gl['equity']],
        ];
    }

    /** Stok per produk: HPP + qty per gudang (main = semua gudang − gudang Expired). */
    private function stockByProduct(): array
    {
        $out = [];
        foreach ($this->data['stok_semua'] as $r) {
            $out[$this->s($r['Kode'])] = ['hpp' => $this->n($r['HPP']), 'price' => $this->n($r['Harga Jual']), 'wh' => ['main' => $this->n($r['Qty']), 'expired' => '0']];
        }
        foreach ($this->data['stok_expired'] as $r) {
            $k = $this->s($r['Kode']);
            if (! isset($out[$k])) {
                continue;
            }
            $qty = $this->n($r['Qty']);
            $out[$k]['wh']['expired'] = $qty;
            $out[$k]['wh']['main'] = Dec::sub($out[$k]['wh']['main'], $qty, 4);
        }

        return $out;
    }

    /** Saldo akun penting dari neraca Beecloud. */
    private function neraca(): array
    {
        $bal = [];
        $names = [];
        foreach ($this->data['neraca'] as $r) {
            $code = $this->s($r['Kode Akun']);
            if ($code === '' || ($r['Header'] ?? false) === true) {
                continue;
            }
            $bal[$code] = Dec::round((string) (is_numeric($r['Activa']) ? $r['Activa'] : (is_numeric($r['Pasiva']) ? $r['Pasiva'] : 0)), 2);
            $names[$code] = $this->s($r['Nama Akun']);
        }
        $sum = fn (array $codes) => Dec::sum(array_map(fn ($c) => $bal[$c] ?? '0', $codes));
        $cash = array_filter(array_intersect_key($bal, array_flip(array_filter(array_keys($bal), fn ($c) => str_starts_with($c, '110') || str_starts_with($c, '111') || isset(self::CASH_MAP[$c])))), fn ($v) => ! Dec::isZero($v));

        return [
            'cash' => $cash, 'names' => $names,
            'inventory' => $sum(array_filter(array_keys($bal), fn ($c) => str_starts_with($c, '130'))),
            'receivable' => $sum(['120002']),
            'payable' => $sum(['210002', '210004']),
            'other_payable' => $sum(['210005', '210010']),
            'fixed_assets' => $sum(array_filter(array_keys($bal), fn ($c) => str_starts_with($c, '160') || str_starts_with($c, '8101'))),
            'equity' => $sum(['310001', '330002']),
        ];
    }

    // ───────────────────────────── Impor ─────────────────────────────

    /**
     * Jalankan impor dalam satu transaksi database. Aman dari impor ganda (ditandai di pengaturan bisnis).
     */
    public function import(string $cutover, ?int $userId = null, ?string $businessName = null): array
    {
        if (BusinessSetting::where('key', 'beecloud_import')->exists()) {
            throw new RuntimeException('Data Beecloud sudah pernah diimpor ke bisnis ini. Impor ulang dibatalkan agar data tidak dobel.');
        }
        if (Sale::where('is_opening', false)->exists() || StockMovement::exists()) {
            throw new RuntimeException('Bisnis ini sudah berisi transaksi. Impor saldo awal hanya untuk bisnis yang masih kosong.');
        }
        @set_time_limit(0);
        $date = Carbon::parse($cutover)->toDateString();
        $started = microtime(true);

        $result = DB::transaction(fn () => AuditLogger::muted(function () use ($date, $businessName) {
            if ($businessName) {
                Business::whereKey(CurrentBusiness::id())->update(['name' => $businessName]);
                Branch::where('code', 'PUSAT')->update(['name' => $businessName]);
            }
            [$main, $expired] = $this->warehouses();
            $categories = $this->categories();
            $units = $this->units();
            $suppliers = $this->partners('supplier', Supplier::class);
            $customers = $this->partners('pelanggan', Customer::class);
            $products = $this->products($categories, $units, $suppliers);
            $stock = $this->openingStock($products, $main, $expired, $date);
            $cash = $this->openingCash($date);
            $ar = $this->openingReceivables($customers, $main, $date);
            $ap = $this->openingPayables($suppliers, $date);
            $other = $this->openingOther($date);
            BusinessSetting::create(['business_id' => CurrentBusiness::id(), 'key' => 'beecloud_import', 'value' => ['date' => $date, 'at' => now()->toIso8601String()]]);

            return compact('products', 'stock', 'cash', 'ar', 'ap', 'other') + ['customers' => count($customers), 'suppliers' => count($suppliers), 'categories' => count($categories)];
        }));

        $summary = [
            'cutover' => $date,
            'products' => count($result['products']), 'categories' => $result['categories'], 'customers' => $result['customers'], 'suppliers' => $result['suppliers'],
            'stock' => $result['stock'], 'cash' => $result['cash'], 'receivables' => $result['ar'], 'payables' => $result['ap'], 'other' => $result['other'],
            'warnings' => $this->warnings, 'seconds' => round(microtime(true) - $started, 1),
        ];
        AuditLogger::log('created', null, 'Impor data Beecloud (saldo awal per '.Carbon::parse($date)->format('d/m/Y').')', null,
            collect($summary)->except('warnings')->all() + ['warnings' => count($this->warnings)], null, $userId);

        return $summary;
    }

    /** Gudang utama (Toko Aisyah Mart) memakai gudang default; gudang Expired dibuat. */
    private function warehouses(): array
    {
        $main = Warehouse::where('is_default', true)->where('is_transit', false)->first() ?? Warehouse::where('is_transit', false)->firstOrFail();
        $main->update(['name' => 'Toko Aisyah Mart']);
        $expired = Warehouse::firstOrCreate(['code' => 'EXP'], ['name' => 'Expired', 'branch_id' => $main->branch_id]);

        return [$main, $expired];
    }

    private function categories(): array
    {
        $map = [];
        foreach ($this->data['produk'] as $r) {
            $name = $this->s($r['Nama Kategori']);
            if ($name !== '' && ! isset($map[mb_strtoupper($name)])) {
                $map[mb_strtoupper($name)] = ProductCategory::firstOrCreate(['name' => $name], ['code' => $this->s($r['Kategori Produk']) ?: null])->id;
            }
        }

        return $map;
    }

    private function units(): array
    {
        $map = [];
        foreach ($this->data['produk'] as $r) {
            foreach (['Satuan 1', 'Satuan 2', 'Satuan 3'] as $k) {
                $code = mb_strtoupper($this->s($r[$k] ?? ''));
                if ($code !== '' && ! isset($map[$code])) {
                    $map[$code] = Unit::firstOrCreate(['code' => mb_substr($code, 0, 20)], ['name' => $code])->id;
                }
            }
        }

        return $map;
    }

    /** Pelanggan / supplier: kode Beecloud dipertahankan. Pelanggan "CASH" = pelanggan umum (tidak dibuat). */
    private function partners(string $file, string $model): array
    {
        $map = [];
        $level = PriceLevel::where('is_default', true)->value('id');
        foreach ($this->data[$file] as $r) {
            $code = mb_substr($this->s($r['Kode Mitra']), 0, 30);
            if ($code === '' || ($file === 'pelanggan' && mb_strtoupper($code) === 'CASH')) {
                continue;
            }
            $days = (int) ($file === 'pelanggan' ? $r['Tempo Penjualan'] : $r['Tempo Pembelian']);
            $address = trim(implode(', ', array_filter([$this->s($r['Detail Alamat'] ?? ''), $this->s($r['Kode Pos'] ?? '')])));
            $attrs = [
                'name' => mb_substr($this->s($r['Nama Mitra']) ?: $code, 0, 191),
                'phone' => mb_substr($this->s($r['No Telepon'] ?? ''), 0, 30) ?: null,
                'city' => mb_substr($this->s($r['Kota'] ?? ''), 0, 191) ?: null,
                'address' => $address !== '' ? mb_substr($address, 0, 191) : null,
                'term_type' => $days > 0 ? 'credit' : 'cash', 'term_days' => max(0, min($days, 365)),
                'notes' => 'Diimpor dari Beecloud',
            ] + ($file === 'pelanggan' ? ['price_level_id' => $level] : []);
            $map[$code] = $model::updateOrCreate(['code' => $code], $attrs)->id;
        }

        return $map;
    }

    private function products(array $categories, array $units, array $suppliers): array
    {
        $prices = [];
        foreach ($this->data['harga'] as $r) {
            $prices[$this->s($r['Kode'])] = $this->n($r['Harga 1']);
        }
        $stock = $this->stockByProduct();
        $map = [];
        foreach ($this->data['produk'] as $r) {
            $sku = mb_substr($this->s($r['Kode Produk']), 0, 60);
            $base = mb_strtoupper($this->s($r['Satuan 1'])) ?: 'PCS';
            $inStock = isset($stock[$sku]);
            $hpp = $stock[$sku]['hpp'] ?? '0';
            $product = Product::create([
                'sku' => $sku, 'name' => mb_substr($this->s($r['Nama Produk']) ?: $sku, 0, 191),
                'type' => $inStock ? 'goods' : 'service', 'track_stock' => $inStock,
                'category_id' => $categories[mb_strtoupper($this->s($r['Nama Kategori']))] ?? null,
                'base_unit_id' => $units[$base] ?? $units[array_key_first($units)],
                'selling_price' => Dec::round($prices[$sku] ?? ($stock[$sku]['price'] ?? '0'), 2),
                'last_purchase_price' => $hpp,
                'min_stock' => $this->n($r['Qty Min']), 'max_stock' => $this->n($r['Qty Max']),
                'purchase_tax_rate' => $this->s($r['Pajak Pembelian']) === 'PPN' ? 11 : 0,
                'sales_tax_rate' => $this->s($r['Pajak Penjualan']) === 'PPN' ? 11 : 0,
                'description' => $this->s($r['Keterangan']) ?: null,
            ]);
            $totalQty = $inStock ? Dec::add($stock[$sku]['wh']['main'], $stock[$sku]['wh']['expired'], 4) : '0';
            // HPP terakhir Beecloud untuk produk yang stoknya 0 (yang ada stok diisi oleh ledger saat saldo awal)
            if (! Dec::isPositive($totalQty)) {
                $product->forceFill(['current_cost' => $hpp])->saveQuietly();
            }
            if (Dec::isPositive($totalQty) && Dec::isZero($hpp)) {
                $this->warnings[] = "HPP Rp0 di Beecloud: {$product->name} ({$sku}) — periksa harga pokoknya.";
            }
            foreach ([1, 2, 3] as $i) {
                $code = mb_strtoupper($this->s($r["Satuan {$i}"] ?? ''));
                if ($code === '' || ! isset($units[$code])) {
                    continue;
                }
                $conv = $i === 1 ? '1' : $this->n($r["Conv. {$i}"]);
                if ($i > 1 && ! Dec::isPositive($conv)) {
                    $this->warnings[] = "Satuan {$code} untuk {$product->name} tidak punya konversi — dilewati.";

                    continue;
                }
                $product->units()->firstOrCreate(['unit_id' => $units[$code]], [
                    'conversion' => $conv, 'barcode' => mb_substr($this->s($r["Barcode Satuan {$i}"] ?? ''), 0, 60) ?: null, 'is_base' => $i === 1,
                    'selling_price' => $i === 1 ? $product->selling_price : 0,
                    'is_default_purchase' => mb_strtoupper($this->s($r['Default Sat. Beli'])) === $code,
                    'is_default_sale' => mb_strtoupper($this->s($r['Default Sat. Jual'])) === $code,
                ]);
            }
            $sup = $this->s($r['Supplier Utama']);
            if ($sup !== '' && isset($suppliers[$sup])) {
                ProductSupplier::firstOrCreate(['product_id' => $product->id, 'supplier_id' => $suppliers[$sup]], ['is_primary' => true, 'last_price' => $hpp]);
            }
            $map[$sku] = $product->id;
        }

        return $map;
    }

    /** Stok awal per gudang memakai HPP Beecloud (masuk ledger → nilai persediaan & jurnal ekuitas saldo awal). */
    private function openingStock(array $products, Warehouse $main, Warehouse $expired, string $date): array
    {
        $out = [];
        foreach (['main' => $main, 'expired' => $expired] as $key => $wh) {
            $items = [];
            foreach ($this->stockByProduct() as $sku => $s) {
                $qty = $s['wh'][$key];
                if (Dec::isNegative($qty)) {
                    $this->warnings[] = "Stok negatif ({$qty}) untuk {$sku} di {$wh->name} — tidak diimpor.";

                    continue;
                }
                if (Dec::isPositive($qty) && isset($products[$sku])) {
                    $items[] = ['product_id' => $products[$sku], 'qty' => $qty, 'unit_price' => $s['hpp']];
                }
            }
            if ($items === []) {
                continue;
            }
            $doc = $this->stock->save(['direction' => 'in', 'source' => 'opening', 'date' => $date, 'warehouse_id' => $wh->id,
                'reference' => 'BEECLOUD', 'notes' => 'Saldo awal stok dari Beecloud per '.$date, 'items' => $items]);
            $this->stock->post($doc);
            $out[] = ['warehouse' => $wh->name, 'number' => $doc->number, 'items' => count($items), 'value' => (string) $doc->fresh()->total];
        }

        return $out;
    }

    /** Akun kas/bank + saldo awal dari neraca Beecloud. */
    private function openingCash(string $date): array
    {
        $gl = $this->neraca();
        $out = [];
        foreach ($gl['cash'] as $code => $balance) {
            [$ourCode, $name, $type] = self::CASH_MAP[$code] ?? [mb_substr('BC'.$code, 0, 20), $gl['names'][$code], 'cash'];
            $acc = CashAccount::where('code', $ourCode)->first();
            $acc ? $acc->update(['name' => $name, 'type' => $type, 'is_active' => true]) : $acc = CashAccount::create(['code' => $ourCode, 'name' => $name, 'type' => $type]);
            ChartOfAccounts::ensure(CurrentBusiness::id()); // akun GL untuk kas baru
            if ($glId = $acc->fresh()->account_id) {
                Account::whereKey($glId)->update(['name' => $name]); // nama di laporan keuangan = nama akun kas
            }
            if (Dec::isNegative($balance)) {
                $this->warnings[] = "Saldo {$name} di Beecloud minus (Rp".number_format((float) $balance, 0, ',', '.').') — tidak dibawa; cek selisih kasir & sesuaikan manual.';
                $out[] = ['account' => $name, 'balance' => '0', 'skipped' => $balance];

                continue;
            }
            $this->vouchers->create(['type' => 'opening', 'date' => $date, 'cash_account_id' => $acc->id, 'amount' => $balance,
                'description' => "Saldo awal {$name} dari Beecloud ({$code})", 'reference' => 'BEECLOUD']);
            $out[] = ['account' => $name, 'balance' => $balance];
        }
        // metode bayar BSI Agen → akun BSI Agen (yang lain sudah: tunai → KAS, QRIS/transfer/debit → BANK)
        if ($agen = CashAccount::where('code', 'BSIAGEN')->value('id')) {
            PaymentMethod::firstOrCreate(['code' => 'BSIAGEN'], ['name' => 'BSI Agen', 'type' => 'bank_transfer', 'requires_reference' => false, 'cash_account_id' => $agen]);
        }

        return $out;
    }

    /** Faktur piutang yang belum lunas → penjualan "saldo awal" (tanpa barang, tidak dihitung omzet). */
    private function openingReceivables(array $customers, Warehouse $wh, string $date): array
    {
        $total = '0';
        foreach ($this->data['piutang'] as $r) {
            $code = $this->s($r['Kode']);
            $customerId = $customers[$code] ?? Customer::firstOrCreate(['code' => mb_substr($code ?: 'TANPA-KODE', 0, 30)], ['name' => $this->s($r['Customer']) ?: 'Pelanggan Beecloud', 'term_type' => 'credit', 'term_days' => 14])->id;
            $sisa = Dec::round($this->n($r['Total']), 2);
            $paid = Dec::round($this->n($r['Terbayar']), 2);
            $sale = Sale::create([
                'number' => mb_substr($this->s($r['No Faktur']), 0, 40), 'source' => 'invoice', 'is_opening' => true,
                'date' => $this->s($r['Tgl Faktur']).' 00:00:00', 'due_date' => $this->s($r['Jatuh Tempo']) ?: null,
                'customer_id' => $customerId, 'warehouse_id' => $wh->id, 'branch_id' => $wh->branch_id,
                'total' => Dec::round($this->n($r['Jumlah']), 2), 'paid_amount' => $paid, 'balance_due' => $sisa,
                'payment_status' => Dec::isPositive($paid) ? 'partial' : 'unpaid', 'status' => 'posted',
                'notes' => 'Saldo awal piutang dari Beecloud',
            ]);
            $this->journal->post($date, "Saldo awal piutang {$sale->number}", 'opening', [['receivable', $sisa, 0], ['opening_equity', 0, $sisa]], $sale, $sale->number);
            $total = Dec::add($total, $sisa, 2);
        }

        return ['count' => count($this->data['piutang']), 'total' => $total];
    }

    /** Faktur hutang yang belum lunas → faktur pembelian "saldo awal" (tanpa penerimaan barang). */
    private function openingPayables(array $suppliers, string $date): array
    {
        $total = '0';
        foreach ($this->data['hutang'] as $r) {
            $code = $this->s($r['Kode']);
            $supplierId = $suppliers[$code] ?? Supplier::firstOrCreate(['code' => mb_substr($code ?: 'TANPA-KODE', 0, 30)], ['name' => $this->s($r['Nama Supplier']) ?: 'Supplier Beecloud', 'term_type' => 'credit', 'term_days' => 14])->id;
            $sisa = Dec::round($this->n($r['Sisa Bayar']), 2);
            $paid = Dec::round($this->n($r['Terbayar']), 2);
            $jumlah = Dec::round($this->n($r['Jumlah']), 2);
            $inv = PurchaseInvoice::create([
                'number' => mb_substr($this->s($r['No Faktur']), 0, 40), 'supplier_invoice_number' => mb_substr($this->s($r['No Faktur']), 0, 60),
                'supplier_id' => $supplierId, 'goods_receipt_id' => null, 'is_opening' => true,
                'date' => $this->s($r['Tgl Faktur']), 'due_date' => $this->s($r['Jatuh Tempo']) ?: null,
                'subtotal' => $jumlah, 'total' => $jumlah, 'paid_amount' => $paid, 'balance_due' => $sisa,
                'payment_status' => Dec::isPositive($paid) ? 'partial' : 'unpaid', 'status' => 'posted',
            ]);
            $this->journal->post($date, "Saldo awal hutang {$inv->number}", 'opening', [['opening_equity', $sisa, 0], ['payable', 0, $sisa]], $inv, $inv->number);
            $total = Dec::add($total, $sisa, 2);
        }

        return ['count' => count($this->data['hutang']), 'total' => $total];
    }

    /** Aset tetap (nilai buku) & kewajiban lain (deposit pelanggan, komisi) dari neraca. */
    private function openingOther(string $date): array
    {
        $gl = $this->neraca();
        $lines = [];
        if (Dec::isPositive($gl['fixed_assets'])) {
            $lines[] = ['fixed_asset', $gl['fixed_assets'], 0];
        }
        if (Dec::isPositive($gl['other_payable'])) {
            $lines[] = ['other_payable', 0, $gl['other_payable']];
        }
        if ($lines === []) {
            return [];
        }
        $net = Dec::sub($gl['fixed_assets'], $gl['other_payable'], 2);
        $lines[] = Dec::isNegative($net) ? ['opening_equity', Dec::neg($net, 2), 0] : ['opening_equity', 0, $net];
        $this->journal->post($date, 'Saldo awal aset tetap (nilai buku) & kewajiban lain dari Beecloud', 'opening', $lines, null, 'BEECLOUD');
        $this->warnings[] = 'Aset tetap dibawa sebagai nilai buku Rp'.number_format((float) $gl['fixed_assets'], 0, ',', '.').' (rincian per aset & penyusutan belum ada di aplikasi).';

        return ['fixed_assets' => $gl['fixed_assets'], 'other_payable' => $gl['other_payable']];
    }
}
