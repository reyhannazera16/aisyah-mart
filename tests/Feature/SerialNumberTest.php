<?php

namespace Tests\Feature;

use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\StockTransferService;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesReturnService;
use App\Models\CashAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SerialNumberTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $wh;

    private Product $hp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]);
        $this->actingAs($this->userWithRole('admin'));
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang', 'is_default' => true]);
        $kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $kas->id]);
        $this->hp = Product::create(['sku' => 'HP-A1', 'name' => 'HP A1', 'base_unit_id' => $this->unit()->id, 'selling_price' => 2000000, 'use_serial' => true]);
        $this->hp->units()->create(['unit_id' => $this->hp->base_unit_id, 'conversion' => 1, 'is_base' => true]);
    }

    private function receive(array $serials, int $qty = 3): void
    {
        app(PurchasingService::class)->receive(['supplier_id' => Supplier::firstOrCreate(['code' => 'S1'], ['name' => 'Distributor'])->id, 'warehouse_id' => $this->wh->id,
            'date' => now()->toDateString(), 'items' => [['product_id' => $this->hp->id, 'qty' => $qty, 'unit_price' => 1500000, 'serials' => $serials]]]);
    }

    private function sell(array $serials = [], int $qty = 1)
    {
        return app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'items' => [['product_id' => $this->hp->id, 'qty' => $qty, 'serials' => $serials]],
            'payments' => [['payment_method_id' => PaymentMethod::first()->id, 'amount' => 2000000 * $qty]]]);
    }

    public function test_serials_follow_purchase_sale_return_transfer_and_void(): void
    {
        $this->receive(['imei-001', 'IMEI-002', ' imei-003 ']);
        $this->assertSame(['IMEI-001', 'IMEI-002', 'IMEI-003'], ProductSerial::orderBy('id')->pluck('serial')->all(), 'dirapikan jadi huruf besar');
        $this->assertSame(3, ProductSerial::where('status', 'in_stock')->where('warehouse_id', $this->wh->id)->count());

        // jual unit tertentu
        $sale = $this->sell(['IMEI-002']);
        $this->assertSame('out', ProductSerial::where('serial', 'IMEI-002')->value('status'));
        $this->get("/sales/{$sale->id}")->assertInertia(fn ($p) => $p->where("serials.{$this->hp->id}", ['IMEI-002']));

        // tanpa isian → FIFO (unit terlama)
        $this->sell();
        $this->assertSame('out', ProductSerial::where('serial', 'IMEI-001')->value('status'));

        // nomor yang sudah keluar / tidak terdaftar ditolak
        foreach ([['IMEI-002'], ['XYZ']] as $bad) {
            try {
                $this->sell($bad);
                $this->fail('nomor seri tidak valid harus ditolak');
            } catch (InventoryException) {
            }
        }
        // jumlah nomor harus sama dengan qty
        try {
            $this->receive(['A', 'B'], 3);
            $this->fail('jumlah nomor seri tidak cocok');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('harus sama', $e->getMessage());
        }
        // nomor yang masih ada di stok tidak boleh diterima lagi
        try {
            $this->receive(['IMEI-003'], 1);
            $this->fail('duplikat stok');
        } catch (InventoryException) {
        }

        // retur penjualan mengembalikan unit yang dijual pada faktur itu
        app(SalesReturnService::class)->create($sale->fresh(), ['reason' => 'Rusak', 'settlement' => 'refund', 'cash_account_id' => CashAccount::first()->id,
            'items' => [['sale_item_id' => $sale->items[0]->id, 'qty' => 1, 'condition' => 'good']]]);
        $this->assertSame('in_stock', ProductSerial::where('serial', 'IMEI-002')->value('status'));

        // transfer: unit pindah gudang lewat transit
        $toko = Warehouse::create(['code' => 'TK', 'name' => 'Toko']);
        $ts = app(StockTransferService::class);
        $t = $ts->save(['date' => now()->toDateString(), 'from_warehouse_id' => $this->wh->id, 'to_warehouse_id' => $toko->id, 'items' => [['product_id' => $this->hp->id, 'qty' => 1]]], null, true);
        $t = $ts->approve($t->fresh());
        $t = $ts->ship($t->fresh(), [$t->items[0]->id => 1]);
        $ts->receive($t->fresh(), [$t->items[0]->id => 1]);
        $moved = ProductSerial::where('warehouse_id', $toko->id)->pluck('serial')->all();
        $this->assertCount(1, $moved);
        $this->assertSame(1, ProductSerial::where('warehouse_id', $this->wh->id)->where('status', 'in_stock')->count());

        // void penjualan mengembalikan unit persis yang dijual
        $left = ProductSerial::where('warehouse_id', $this->wh->id)->where('status', 'in_stock')->value('serial');
        $s2 = $this->sell([$left]);
        $this->assertSame('out', ProductSerial::where('serial', $left)->value('status'));
        app(SaleService::class)->void($s2, 'salah input');
        $this->assertSame('in_stock', ProductSerial::where('serial', $left)->value('status'));
        $this->get('/inventory/serials')->assertOk();
        $this->getJson('/inventory/serials/'.ProductSerial::where('serial', $left)->value('id'))->assertJsonPath('serial', $left)->assertJsonCount(3, 'history'); // beli, jual, batal
        $this->getJson("/inventory/serials/available?product_id={$this->hp->id}&warehouse_id={$this->wh->id}")->assertExactJson([$left]);
        // scan nomor seri di pencarian produk menemukan produknya
        $this->getJson('/products/lookup?q='.strtolower($left))->assertJsonPath('0.matched_serial', $left);
    }

    public function test_generated_serials_and_whole_quantities(): void
    {
        $this->receive([], 2);
        $this->assertSame(2, ProductSerial::where('is_generated', true)->count());
        $this->assertStringStartsWith('HPA1-', ProductSerial::first()->serial);
        $this->expectException(InventoryException::class);
        app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'items' => [['product_id' => $this->hp->id, 'qty' => 0.5]],
            'payments' => [['payment_method_id' => PaymentMethod::first()->id, 'amount' => 1000000]]]);
    }
}
