<?php

namespace Tests\Feature;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Import\BeecloudImporter;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\SaleService;
use App\Models\Business;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductSupplier;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class BeecloudImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->userWithRole('admin'));
        Warehouse::create(['code' => 'GU', 'name' => 'Gudang Utama', 'is_default' => true]);
        foreach ([['KAS', 'Kas Toko', 'cash'], ['LACI', 'Laci', 'cash'], ['BANK', 'Bank', 'bank']] as [$c, $n, $t]) {
            CashAccount::create(['code' => $c, 'name' => $n, 'type' => $t]);
        }
        PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => CashAccount::where('code', 'KAS')->value('id')]);
        $this->dir = sys_get_temp_dir().'/beecloud-test-'.uniqid();
        mkdir($this->dir);
        $this->fixtures();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** File dengan struktur kolom persis seperti export Beecloud (termasuk baris Grand Total). */
    private function xlsx(string $name, array $head, array $rows, ?array $total = null): void
    {
        $w = new Writer;
        $w->openToFile("{$this->dir}/{$name}.xlsx");
        $w->addRow(Row::fromValues($head));
        foreach ($rows as $r) {
            $w->addRow(Row::fromValues($r));
        }
        if ($total) {
            $w->addRow(Row::fromValues($total));
        }
        $w->close();
    }

    private function fixtures(): void
    {
        $this->xlsx('produk', ['Kode Produk', 'Nama Produk', 'Merek', 'Nama Merek', 'Kategori Produk', 'Nama Kategori', 'Satuan 1', 'Satuan 2', 'Conv. 2', 'Satuan 3', 'Conv. 3',
            'Default Sat. Beli', 'Default Sat. Jual', 'Default Sat. Stok', 'Barcode Satuan 1', 'Barcode Satuan 2', 'Barcode Satuan 3', 'Pajak Pembelian', 'Pajak Penjualan',
            'Akun Pembelian', 'Akun HPP', 'Akun Penjualan', 'Akun Retur Jual', 'Qty Min', 'Qty Max', 'Supplier Utama', 'Periode Order', 'Lama Pengiriman', 'Keterangan'], [
                ['001018', 'TELUR 1 KG', null, null, '000001', 'SEMBAKO', 'KG', null, 0, null, 0, 'KG', 'KG', 'KG', '001018', null, null, null, null, '130001', '510001', '410001', '410004', 10, 0, 'S01', 0, 0, null],
                ['8997008740040', 'PERMEN STOBERI', null, null, '000024', 'PERMEN', 'PCS', 'BOX', 24, null, 0, 'BOX', 'PCS', 'PCS', '8997008740040', '8997008740999', null, 'PPN', null, '130001', '510001', '410001', '410004', 0, 0, null, 0, 0, null],
                ['ADM2K', 'ADMIN 2K', null, null, '000099', 'JASA', 'PCS', null, 0, null, 0, 'PCS', 'PCS', 'PCS', null, null, null, null, null, '130001', '510001', '410001', '410004', 0, 0, null, 0, 0, null],
            ]);
        $this->xlsx('harga', ['Kode', 'Nama Produk', 'Harga 1', 'Diskon 1', 'Stok'], [['001018', 'TELUR 1 KG', 28000, 0, '50 KG'], ['8997008740040', 'PERMEN STOBERI', 1000, 0, '30 PCS'], ['ADM2K', 'ADMIN 2K', 2000, 0, '0 PCS']]);
        $partnerHead = ['Kode Mitra', 'Nama Mitra', 'Kode Grup Mitra', 'Nama Grup Mitra', 'Kode Level Harga', 'Nama Level Harga', 'Kode Sales', 'Nama Sales', 'Mata Uang', 'Termin Penjualan',
            'Tempo Penjualan', 'Termin Pembelian', 'Tempo Pembelian', 'Kota', 'Detail Alamat', 'Keterangan Alamat', 'Kode Pos', 'No Telepon'];
        $this->xlsx('pelanggan', $partnerHead, [
            ['CASH', 'CASH', '', '', '0', 'Retail', '', '', 'Rupiah', 'C', 0, 'C', 0, '', '', '', '', ''],
            ['00099911', 'INDAH MUSTIKA', '', '', '0', 'Retail', '', '', 'Rupiah', 'R', 30, 'R', 0, 'BOGOR', 'Jl. Melati 1', 'Kantor', '16110', '0812'],
        ]);
        $this->xlsx('supplier', $partnerHead, [['S01', 'INDOSARI NIAGA', '', '', '0', 'Retail', '', '', 'Rupiah', 'R', 0, 'R', 7, 'JAKARTA', '', '', '', '021']]);
        $stockHead = ['Kode', 'Nama Produk', 'Barcode 1', 'Barcode 2', 'Barcode 3', 'Kategori Produk', 'Merek', 'PID', 'Saldo Stok', 'Satuan', 'Qty', 'Harga Jual', 'Subtotal Harga', 'HPP', 'Subtotal HPP', 'Nama Gudang'];
        $this->xlsx('stok_semua', $stockHead, [
            ['001018', 'TELUR 1 KG', '001018', '', '', 'SEMBAKO', '', '', '50 KG', 'KG', 50, 28000, 1400000, 24000, 1200000, 'Semua Gudang'],
            ['8997008740040', 'PERMEN STOBERI', '', '', '', 'PERMEN', '', '', '30 PCS', 'PCS', 30, 1000, 30000, 834.5, 25035, 'Semua Gudang'],
        ], ['', '', '', '', '', '', '', '', '', 'Grand Total', '==SUM(K2:K3)', '', '', '', '==SUM(O2:O3)', null]);
        $this->xlsx('stok_expired', $stockHead, [['8997008740040', 'PERMEN STOBERI', '', '', '', 'PERMEN', '', '', '5 PCS', 'PCS', 5, 1000, 5000, 834.5, 4172.5, 'Expired']]);
        $this->xlsx('piutang', ['Kode', 'Customer', 'No Faktur', 'Tgl Faktur', 'Jatuh Tempo', 'Jumlah', 'Terbayar', 'Total'], [
            ['00099911', 'INDAH MUSTIKA', 'JL/012611251542/150', '2026-11-25', '2026-12-25', 88500, 0, 88500],
            ['00099911', 'INDAH MUSTIKA', 'JL00001022', '2026-08-01', '2026-08-15', 159000, 59000, 100000],
        ], ['', '', '', '', 'Grand Total', '==SUM(F2:F3)', '==SUM(G2:G3)', '==SUM(H2:H3)']);
        $this->xlsx('hutang', ['Kode', 'Nama Supplier', 'No Faktur', 'Tgl Faktur', 'Jatuh Tempo', 'Jumlah', 'Terbayar', 'Sisa Bayar'], [
            ['S01', 'INDOSARI NIAGA', 'BL00004110', '2026-11-05', '2026-11-12', 500000, 0, 500000],
        ]);
        $this->xlsx('neraca', ['Kode Akun', 'Nama Akun', 'Jenis Akun', 'Activa', 'Pasiva', 'Header'], [
            ['110001', 'Kas Utama', 'Harta', 1000000, null, false],
            ['110001.CSR00101', 'Kas Kasir 01', 'Harta', -122000, null, false],
            ['111002', 'Bank BSI', 'Harta', 2500000, null, false],
            ['120002', 'Piutang Usaha', 'Harta', 188500, null, false],
            ['130001', 'Persediaan Barang Dagang', 'Harta', 1225035, null, false],
            ['160004', 'Mesin dan Peralatan', 'Harta', 900000, null, false],
            ['160005', 'Akumulasi Penyusutan Mesin', 'Harta', -100000, null, false],
            ['210002', 'Hutang Usaha', 'Kewajiban', null, 500000, false],
            ['210005', 'Deposit Customer', 'Kewajiban', null, 89500, false],
        ], ['Grand Total', '==SUMIFS(D2:D9)', '==SUMIFS(E2:E9)']);
    }

    public function test_preview_matches_files_and_saves_nothing(): void
    {
        $plan = app(BeecloudImporter::class)->load($this->dir)->plan();
        $this->assertSame(3, $plan['products']);
        $this->assertSame(1, $plan['non_stock_products']);
        $this->assertSame(1, $plan['customers'], 'Pelanggan CASH = pelanggan umum, tidak dibuat');
        $this->assertSame('1225035.00', $plan['stock_value']);
        $this->assertSame('188500.00', $plan['receivables']['total']);
        $this->assertSame('500000.00', $plan['payables']['total']);
        $this->assertSame(0, Product::count());
    }

    public function test_import_master_data_and_opening_balances(): void
    {
        $res = app(BeecloudImporter::class)->load($this->dir)->import('2026-11-30', null, 'AISYAH MART');

        // master data
        $telur = Product::where('sku', '001018')->first();
        $this->assertSame('TELUR 1 KG', $telur->name);
        $this->assertSame('28000.00', $telur->selling_price);
        $this->assertSame('10.0000', $telur->min_stock);
        $this->assertTrue($telur->suppliers()->exists() || ProductSupplier::where('product_id', $telur->id)->exists());
        $permen = Product::where('sku', '8997008740040')->first();
        $this->assertSame(2, $permen->units()->count(), 'PCS + BOX isi 24');
        $this->assertSame('8997008740999', $permen->units()->where('conversion', 24)->value('barcode'));
        $this->assertSame('11.00', $permen->purchase_tax_rate);
        $admin = Product::where('sku', 'ADM2K')->first();
        $this->assertFalse((bool) $admin->track_stock);
        $this->assertSame('service', $admin->type);
        $this->assertSame(30, Customer::where('code', '00099911')->value('term_days'));
        $this->assertFalse(Customer::where('code', 'CASH')->exists());
        $this->assertSame(7, Supplier::where('code', 'S01')->value('term_days'));

        // stok per gudang dengan HPP Beecloud
        $main = Warehouse::where('is_default', true)->first();
        $exp = Warehouse::where('code', 'EXP')->first();
        $this->assertSame('Toko Aisyah Mart', $main->name);
        $this->assertSame('25.0000', (string) WarehouseStock::where(['product_id' => $permen->id, 'warehouse_id' => $main->id])->value('qty'));
        $this->assertSame('5.0000', (string) WarehouseStock::where(['product_id' => $permen->id, 'warehouse_id' => $exp->id])->value('qty'));
        $this->assertSame('50.0000', $telur->fresh()->stock_qty);
        $this->assertSame('24000.0000', $telur->fresh()->current_cost);

        // kas: saldo minus tidak dibawa (peringatan), sisanya sesuai neraca
        $this->assertSame('1000000.00', CashAccount::where('code', 'KAS')->value('balance'));
        $this->assertSame('2500000.00', CashAccount::where('code', 'BANK')->value('balance'));
        $this->assertSame('0.00', CashAccount::where('code', 'LACI')->value('balance'));
        $this->assertNotEmpty(array_filter($res['warnings'], fn ($w) => str_contains($w, 'minus')));

        // piutang & hutang saldo awal: bukan omzet/pembelian, tetapi muncul di umur piutang/hutang
        $reports = app(AccountingReports::class);
        $this->assertSame('188500.00', $reports->aging('receivable', '2026-11-30')['totals']['total']);
        $this->assertSame('500000.00', $reports->aging('payable', '2026-11-30')['totals']['total']);
        $pl = $reports->profitLoss('2026-01-01', '2026-11-30');
        $this->assertSame('0.00', $pl['net_sales'], 'Saldo awal tidak dihitung sebagai penjualan');
        $this->assertSame('0.00', $pl['net_profit']);

        $bs = $reports->balanceSheet('2026-11-30');
        $this->assertTrue($bs['balanced']);
        // aset = kas 3.500.000 + piutang 188.500 + persediaan 1.225.035 + aset tetap 800.000
        $this->assertSame('5713535.00', $bs['assets']['total']);
        $this->assertSame('589500.00', $bs['liabilities']['total']); // hutang 500.000 + deposit 89.500

        $this->assertSame('AISYAH MART', Business::find(auth()->user()->business_id)->name);
        $this->expectExceptionMessage('sudah pernah diimpor');
        app(BeecloudImporter::class)->load($this->dir)->import('2026-11-30');
    }

    public function test_opening_documents_can_be_settled_and_shown(): void
    {
        app(BeecloudImporter::class)->load($this->dir)->import('2026-11-30');
        $sale = Sale::where('number', 'JL00001022')->first();
        $this->assertTrue((bool) $sale->is_opening);
        $this->assertSame('partial', $sale->payment_status);
        app(SaleService::class)->payReceivable($sale, ['amount' => 100000, 'payment_method_id' => PaymentMethod::where('code', 'CASH')->value('id')]);
        $this->assertSame('0.00', $sale->fresh()->balance_due);

        $inv = PurchaseInvoice::where('number', 'BL00004110')->first();
        $this->assertNull($inv->goods_receipt_id);
        app(PurchasingService::class)->pay($inv, ['amount' => 200000, 'cash_account_id' => CashAccount::where('code', 'BANK')->value('id')]);
        $this->assertSame('300000.00', $inv->fresh()->balance_due);

        config(['business_defaults.proof_required' => false]);
        $this->get("/purchases/invoices/{$inv->id}")->assertOk()->assertInertia(fn ($p) => $p->where('invoice.goods_receipt', null)->where('can.return', false)->where('can.void', false));
        $this->get("/sales/{$sale->id}")->assertOk()->assertInertia(fn ($p) => $p->where('can.void', false)->where('can.return', false));
        $this->get('/reports/sales-by-invoice?from=2026-01-01&to=2026-11-30')->assertInertia(fn ($p) => $p->where('result.rows', []));
        $this->assertTrue((new AccountingReports)->balanceSheet(now()->toDateString())['balanced']);
    }
}
