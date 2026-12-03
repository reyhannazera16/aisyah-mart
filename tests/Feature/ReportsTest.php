<?php

namespace Tests\Feature;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Accounting\CashVoucherService;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesReturnService;
use App\Models\AuditLog;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $a;

    private Product $b;

    private array $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang']);
        $kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        $cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $kas->id]);
        $credit = PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
        $cat = ProductCategory::create(['name' => 'Minuman']);
        $this->a = Product::create(['sku' => 'A', 'name' => 'Teh', 'category_id' => $cat->id, 'base_unit_id' => $this->unit()->id, 'selling_price' => 50000]);
        $this->b = Product::create(['sku' => 'B', 'name' => 'Kopi', 'base_unit_id' => $this->unit()->id, 'selling_price' => 20000]);
        foreach ([$this->a, $this->b] as $p) {
            $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        }

        $supplier = Supplier::create(['code' => 'S1', 'name' => 'Supplier Jaya', 'term_type' => 'credit', 'term_days' => 30]);
        app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(), 'items' => [
            ['product_id' => $this->a->id, 'qty' => 10, 'unit_price' => 30000], ['product_id' => $this->b->id, 'qty' => 10, 'unit_price' => 10000],
        ]]);
        $session = app(PosSessionService::class)->open($wh->id, $kas->id, '0');
        // POS: 2 Teh + 1 Kopi = 120.000, diskon transaksi 10.000 → 110.000 tunai
        app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $wh->id, 'pos_session_id' => $session->id, 'discount_amount' => 10000,
            'items' => [['product_id' => $this->a->id, 'qty' => 2], ['product_id' => $this->b->id, 'qty' => 1]], 'payments' => [['payment_method_id' => $cash->id, 'amount' => 110000]]]);
        // Invoice kredit: 4 Teh = 200.000, lalu retur 1
        $c = Customer::create(['code' => 'C1', 'name' => 'Toko Maju', 'term_type' => 'credit', 'term_days' => 30]);
        $sale = app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $wh->id, 'customer_id' => $c->id,
            'items' => [['product_id' => $this->a->id, 'qty' => 4]], 'payments' => [['payment_method_id' => $credit->id, 'amount' => 200000]]]);
        app(SalesReturnService::class)->create($sale, ['reason' => 'rusak', 'settlement' => 'reduce_receivable', 'items' => [['sale_item_id' => $sale->items->first()->id, 'qty' => 1, 'condition' => 'good']]]);
        app(CashVoucherService::class)->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id,
            'expense_category_id' => ExpenseCategory::where('name', 'Listrik')->value('id'), 'amount' => 25000, 'description' => 'Token']);

        $this->period = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()];
    }

    private function report(string $key, array $f = [], ?User $user = null): array
    {
        return app(ReportCatalog::class)->run($key, $this->period + $f, $user ?? $this->admin);
    }

    public function test_product_report_matches_profit_and_loss(): void
    {
        $r = $this->report('sales-by-product');
        $teh = collect($r['rows'])->firstWhere('label', 'Teh');
        $this->assertSame('5.0000', $teh['qty'], '2 + 4 − 1 retur');
        $this->assertSame('50000.00', $teh['returns']);

        $pl = app(AccountingReports::class)->profitLoss($this->period['from'], $this->period['to']);
        $this->assertSame($pl['net_sales'], $r['totals']['net'], 'Total laporan produk = penjualan bersih di Laba Rugi');
        $this->assertSame($pl['cogs']['total'], $r['totals']['cogs']);
        $this->assertSame('2', $r['totals']['trx']);
        $this->assertSame('10000.00', $this->report('sales-discounts')['totals']['discount']);

        $summary = collect($this->report('sales-summary')['rows'])->keyBy('label');
        $this->assertSame($pl['net_sales'], $summary['Penjualan bersih']['now']);
        $this->assertSame('110000.00', $summary['Uang diterima']['now'], 'Penjualan tempo bukan uang diterima');
    }

    public function test_every_report_runs_and_dimensions_reconcile(): void
    {
        $net = $this->report('sales-by-product')['totals']['net'];
        foreach (array_keys(ReportCatalog::definitions()) as $key) {
            $r = $this->report($key, $key === 'sales-product-history' ? ['product' => (string) $this->a->id] : []);
            $this->assertNotEmpty($r['columns'], $key);
            if (str_starts_with($key, 'sales-by-') && $key !== 'sales-by-invoice' && $key !== 'sales-by-payment') {
                $this->assertSame($net, $r['totals']['net'], "Total {$key} harus sama dengan total per produk");
            }
        }
        $this->assertSame('110000.00', $this->report('sales-by-payment')['totals']['amount']);
        $this->assertSame('400000.00', $this->report('purchase-by-supplier')['totals']['total']);
        $this->assertSame('25000.00', $this->report('expense-by-category')['totals']['amount']);
        $stock = collect($this->report('stock-movement')['rows'])->firstWhere('label', 'Teh');
        $this->assertSame('11.0000', $stock['qty_in'], 'Pembelian 10 + retur barang baik 1');
        $this->assertSame('6.0000', $stock['qty_out']);
        $this->assertSame('5.0000', $stock['closing'], '10 − 6 + 1 retur');
    }

    public function test_cost_columns_hidden_without_permission(): void
    {
        $warehouse = $this->userWithRole('inventory_staff');
        $r = $this->report('sales-by-product', [], $warehouse);
        $keys = array_column($r['columns'], 'key');
        $this->assertNotContains('cogs', $keys);
        $this->assertNotContains('profit', $keys);
        $this->assertArrayNotHasKey('profit', $r['rows'][0]);
        $this->assertArrayNotHasKey('value', $this->report('stock-position', [], $warehouse)['rows'][0]);

        $this->actingAs($warehouse);
        $this->get('/reports/sales-by-product')->assertOk()->assertInertia(fn ($p) => $p->where('can.export', false));
        $this->get('/reports/expense-by-category')->assertForbidden();
        $this->get('/reports/sales-by-product/export/csv')->assertForbidden();
    }

    public function test_pages_and_exports(): void
    {
        $this->get('/reports')->assertOk();
        $this->get('/reports/sales-by-day')->assertOk()->assertInertia(fn ($p) => $p->component('reports/show')->has('result.rows', 1));
        $this->get('/reports/tidak-ada')->assertNotFound();

        $csv = $this->get('/reports/sales-by-product/export/csv?from='.$this->period['from']);
        $csv->assertOk();
        $this->assertStringContainsString('Teh', $csv->streamedContent());
        $this->get('/reports/sales-by-product/export/xlsx')->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get('/reports/stock-position/export/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get('/reports/sales-by-invoice/export/print')->assertOk()->assertSee('Rekap penjualan per faktur');
        $this->get('/reports/sales-by-invoice/export/exe')->assertNotFound();
        $this->assertSame(4, AuditLog::where('event', 'exported')->count());

        $this->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->has('sales.now')->has('sales.series'));
    }

    public function test_cashier_cannot_open_report_center(): void
    {
        $this->actingAs($this->userWithRole('cashier'));
        $this->get('/reports')->assertForbidden();
        $this->get('/reports/sales-by-product')->assertForbidden();
    }
}
