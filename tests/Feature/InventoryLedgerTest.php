<?php

namespace Tests\Feature;

use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Inventory\MovementInput;
use App\Domain\Inventory\StockDocumentService;
use App\Domain\Inventory\StockOpnameService;
use App\Domain\Inventory\StockTransferService;
use App\Domain\Support\Dec;
use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $wh;

    private Warehouse $wh2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $this->wh = Warehouse::create(['code' => 'G1', 'name' => 'Gudang 1']);
        $this->wh2 = Warehouse::create(['code' => 'G2', 'name' => 'Gudang 2']);
    }

    private function product(string $sku = 'A'): Product
    {
        return Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'base_unit_id' => $this->unit()->id, 'selling_price' => 50000]);
    }

    private function in(Product $p, string $qty, string $cost, ?Warehouse $wh = null, string $type = 'purchase'): StockMovement
    {
        return DB::transaction(fn () => app(InventoryLedger::class)->post([MovementInput::in($p->id, ($wh ?? $this->wh)->id, $type, $qty, $cost)])[0]);
    }

    private function out(Product $p, string $qty, ?Warehouse $wh = null, string $type = 'sale'): StockMovement
    {
        return DB::transaction(fn () => app(InventoryLedger::class)->post([MovementInput::out($p->id, ($wh ?? $this->wh)->id, $type, $qty)])[0]);
    }

    public function test_moving_average_matches_master_prompt_example(): void
    {
        $p = $this->product();
        $this->in($p, '10', '10000');
        $this->in($p, '10', '12000');

        $p->refresh();
        $this->assertSame('11000.0000', $p->current_cost);
        $this->assertSame('20.0000', $p->stock_qty);
        $this->assertSame('220000.00', $p->stock_value);

        $sale = $this->out($p, '5');
        $this->assertSame('55000.00', $sale->total_cost);
        $this->assertSame('11000.0000', $sale->unit_cost);
        $p->refresh();
        $this->assertSame('15.0000', $p->stock_qty);
        $this->assertSame('165000.00', $p->stock_value);

        // kartu stok: saldo sebelum/sesudah per gudang
        $this->assertSame('20.0000', $sale->warehouse_qty_before);
        $this->assertSame('15.0000', $sale->warehouse_qty_after);
        $this->assertSame(3, ProductCostHistory::where('product_id', $p->id)->count());
    }

    public function test_selling_everything_leaves_no_rounding_residue(): void
    {
        $p = $this->product();
        $this->in($p, '3', '1000');
        $this->in($p, '3', '1001'); // avg 1000.5
        $this->out($p, '1');
        $this->out($p, '5');

        $p->refresh();
        $this->assertSame('0.0000', $p->stock_qty);
        $this->assertSame('0.00', $p->stock_value);
        $outTotal = Dec::sum(StockMovement::where('direction', 'out')->pluck('total_cost'));
        $this->assertSame('6003.00', $outTotal, 'Total HPP keluar = total nilai masuk');
    }

    public function test_fifo_consumes_oldest_layers_first(): void
    {
        $biz = Business::find($this->admin->business_id);
        $biz->forceFill(['costing_method' => 'fifo'])->save();
        $p = $this->product();
        $this->in($p, '10', '10000');
        $this->in($p, '10', '12000');

        $sale = $this->out($p, '15'); // 10×10.000 + 5×12.000
        $this->assertSame('160000.00', $sale->total_cost);
        $p->refresh();
        $this->assertSame('5.0000', $p->stock_qty);
        $this->assertSame('60000.00', $p->stock_value);
        $this->assertSame('12000.0000', $p->current_cost);

        // pembatalan penjualan mengembalikan layer yang sama
        DB::transaction(fn () => app(InventoryLedger::class)->reverse($sale, 'salah input'));
        $p->refresh();
        $this->assertSame('20.0000', $p->stock_qty);
        $this->assertSame('220000.00', $p->stock_value);
        $this->assertTrue($sale->fresh()->is_reversed);

        $again = $this->out($p, '10');
        $this->assertSame('100000.00', $again->total_cost, 'Layer lama dipulihkan dan dipakai lebih dulu');
    }

    public function test_stock_cannot_go_negative_by_default(): void
    {
        $p = $this->product();
        $this->in($p, '2', '1000');

        try {
            $this->out($p, '3');
            $this->fail('Harus menolak stok minus');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('tidak cukup', $e->getMessage());
        }
        $this->assertSame('2.0000', WarehouseStock::where('product_id', $p->id)->value('qty'));
        $this->assertSame(1, StockMovement::count(), 'Transaksi gagal tidak meninggalkan jejak sebagian');

        BusinessSetting::create(['business_id' => $this->admin->business_id, 'key' => 'allow_negative_stock', 'value' => true]);
        $this->out($p, '3');
        $this->assertSame('-1.0000', WarehouseStock::where('product_id', $p->id)->value('qty'));
    }

    public function test_reversing_a_used_purchase_in_fifo_is_rejected(): void
    {
        Business::find($this->admin->business_id)->forceFill(['costing_method' => 'fifo'])->save();
        $p = $this->product();
        $in = $this->in($p, '5', '1000');
        $this->out($p, '4');

        $this->expectException(InventoryException::class);
        DB::transaction(fn () => app(InventoryLedger::class)->reverse($in, 'batal'));
    }

    public function test_stock_document_with_units_extra_cost_and_void(): void
    {
        $p = $this->product();
        $dus = $this->unit('DUS');
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        $p->units()->create(['unit_id' => $dus->id, 'conversion' => 12]);
        $p2 = $this->product('B');

        $svc = app(StockDocumentService::class);
        $doc = $svc->save([
            'direction' => 'in', 'source' => 'purchase', 'date' => now()->toDateTimeString(), 'warehouse_id' => $this->wh->id, 'extra_cost' => 30000,
            'items' => [
                ['product_id' => $p->id, 'unit_id' => $dus->id, 'qty' => 2, 'unit_price' => 120000, 'discount' => 0],   // 24 pcs, nilai 240.000
                ['product_id' => $p2->id, 'unit_id' => $p2->base_unit_id, 'qty' => 10, 'unit_price' => 6000, 'discount' => 0], // nilai 60.000
            ],
        ]);
        $svc->post($doc);

        // ongkir 30.000 dialokasikan proporsional nilai: 24.000 & 6.000
        $p->refresh();
        $this->assertSame('24.0000', $p->stock_qty);
        $this->assertSame('11000.0000', $p->current_cost); // (240.000 + 24.000) / 24
        $this->assertSame('6600.0000', $p2->fresh()->current_cost); // (60.000 + 6.000) / 10
        $this->assertSame('11000.0000', $p->last_purchase_price);
        $this->assertSame('330000.00', $doc->fresh()->total);

        $svc->void($doc->fresh(), 'Salah gudang');
        $this->assertSame('0.0000', $p->fresh()->stock_qty);
        $this->assertSame('0.00', $p->fresh()->stock_value);
        $this->assertSame('void', $doc->fresh()->status);
        $this->assertSame(4, StockMovement::count(), 'Histori asli tetap ada, ditambah pembalik');
    }

    public function test_transfer_flow_keeps_cost_and_handles_discrepancy(): void
    {
        $p = $this->product();
        $this->in($p, '10', '5000');
        $svc = app(StockTransferService::class);

        $t = $svc->save(['date' => now()->toDateString(), 'from_warehouse_id' => $this->wh->id, 'to_warehouse_id' => $this->wh2->id,
            'items' => [['product_id' => $p->id, 'qty' => 6]]], null, true);
        $this->assertSame('requested', $t->status);
        $t = $svc->approve($t);
        $item = $t->items->first();
        $t = $svc->ship($t, [$item->id => '6']);
        $this->assertSame('in_transit', $t->status);
        $this->assertSame('4.0000', InventoryLedger::available($p->id, $this->wh->id));

        $t = $svc->receive($t, [$item->id => '5']);
        $this->assertSame('received', $t->status);
        $this->assertSame('5.0000', InventoryLedger::available($p->id, $this->wh2->id));
        $this->assertSame('10.0000', $p->fresh()->stock_qty, 'Transfer tidak mengubah stok total');
        $this->assertSame('5000.0000', $p->fresh()->current_cost);

        $t = $svc->reconcile($t, [$item->id => 'write_off'], 'Pecah di jalan');
        $this->assertSame('completed', $t->status);
        $p->refresh();
        $this->assertSame('9.0000', $p->stock_qty);
        $this->assertSame('45000.00', $p->stock_value);
        $this->assertSame('0.0000', InventoryLedger::available($p->id, InventoryLedger::transitWarehouse()->id));
    }

    public function test_opname_posts_differences_after_approval(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $this->in($a, '10', '2000');
        $this->in($b, '5', '3000');

        $svc = app(StockOpnameService::class);
        $o = $svc->create(['warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'only_with_stock' => true]);
        $items = $o->items->keyBy('product_id');
        $svc->saveCounts($o, [$items[$a->id]->id => ['physical_qty' => '8'], $items[$b->id]->id => ['physical_qty' => '6']]);
        $o = $svc->submit($o->fresh());
        $this->assertSame('submitted', $o->status);
        $this->assertSame('10.0000', $a->fresh()->stock_qty, 'Belum berubah sebelum disetujui');

        $o = $svc->approve($o);
        $this->assertSame('approved', $o->status);
        $this->assertSame('8.0000', $a->fresh()->stock_qty);
        $this->assertSame('6.0000', $b->fresh()->stock_qty);
        $this->assertSame('3000.0000', $b->fresh()->current_cost, 'Kelebihan dinilai di HPP berjalan');
        $this->assertSame('-1000.00', $o->total_difference_value); // −2×2000 + 1×3000
    }

    public function test_cannot_track_stock_for_service_products(): void
    {
        $p = Product::create(['sku' => 'JASA', 'name' => 'Jasa', 'type' => 'service', 'track_stock' => false, 'base_unit_id' => $this->unit()->id, 'selling_price' => 1]);
        $this->expectException(InventoryException::class);
        $this->in($p, '1', '1');
    }
}
