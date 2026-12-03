<?php

namespace Tests\Feature;

use App\Domain\Inventory\InventoryException;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Models\CashAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Barang tukar wadah (gas LPG, galon) dan laporan transaksi janggal. */
class ContainerAnomalyTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, string $name, int $price, array $extra = []): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => $name, 'base_unit_id' => $this->unit()->id, 'selling_price' => $price] + $extra);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);

        return $p;
    }

    private function receive(Warehouse $wh, Supplier $s, Product $p, int $qty, int $price, ?int $return = null): void
    {
        app(PurchasingService::class)->receive(['supplier_id' => $s->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => $qty, 'unit_price' => $price] + ($return === null ? [] : ['container_return' => $return])]]);
    }

    private function checkout(array $items, int $pay, int $methodId): array
    {
        return $this->postJson('/pos/checkout', ['items' => $items, 'payments' => [['payment_method_id' => $methodId, 'amount' => $pay]]],
            ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json();
    }

    public function test_gas_and_gallon_swap_keeps_container_count(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier);
        $wh = Warehouse::create(['code' => 'TK', 'name' => 'Toko', 'is_default' => true]);
        $laci = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);
        $cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $laci->id]);
        $agen = Supplier::create(['code' => 'AGEN', 'name' => 'Pangkalan Gas']);
        $tabung = $this->product('TBG3', 'Tabung LPG 3kg kosong', 150000);
        $gas = $this->product('LPG3', 'Gas LPG 3kg', 20000, ['container_product_id' => $tabung->id]);

        // stok awal: 10 tabung isi dibeli baru (tanpa menyerahkan tabung kosong)
        $this->receive($wh, $agen, $gas, 10, 17000, 0);
        app(PosSessionService::class)->open($wh->id, $laci->id, '0');

        // pratinjau: kasir melihat label tukar & harga wadah saat pembeli tidak membawa tabung
        $q = $this->postJson('/pos/quote', ['items' => [['product_id' => $gas->id, 'qty' => 1, 'no_swap' => true]]])->assertOk()->json();
        $this->assertSame('Tabung LPG 3kg kosong', $q['lines'][0]['container_name']);
        $this->assertFalse($q['lines'][0]['swap']);
        $this->assertSame($gas->id, $q['lines'][1]['container_for_id']);
        $this->assertSame('170000.00', $q['total']);

        // 3 pembeli menukar tabung kosong
        $swap = $this->checkout([['product_id' => $gas->id, 'qty' => 3]], 60000, $cash->id);
        $this->assertSame('7.0000', (string) $gas->fresh()->stock_qty);
        $this->assertSame('3.0000', (string) $tabung->fresh()->stock_qty);
        $this->assertSame('3.0000', (string) Sale::find($swap['id'])->items()->first()->container_swapped);

        // 1 pembeli tanpa tabung: bayar gas + tabung, stok tabung kosong tidak berubah
        $new = $this->checkout([['product_id' => $gas->id, 'qty' => 1, 'no_swap' => true]], 170000, $cash->id);
        $sale = Sale::with('items')->find($new['id']);
        $this->assertSame('170000.00', (string) $sale->total);
        $this->assertCount(2, $sale->items);
        $this->assertSame('6.0000', (string) $gas->fresh()->stock_qty);
        $this->assertSame('3.0000', (string) $tabung->fresh()->stock_qty);
        $this->assertSame('17000.00', (string) $sale->cogs_amount, 'Harga tabung tidak menambah HPP');

        // agen datang: minta 5 isi, padahal tabung kosong hanya 3 → ditolak dengan petunjuk
        $this->actingAs($this->userWithRole('admin'));
        try {
            $this->receive($wh, $agen, $gas, 5, 17000);
            $this->fail('Seharusnya ditolak: tabung kosong tidak cukup');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('Wadah kosong diserahkan', $e->getMessage());
        }
        $this->receive($wh, $agen, $gas, 3, 17000); // default: menyerahkan 3 tabung kosong
        $this->assertSame('9.0000', (string) $gas->fresh()->stock_qty);
        $this->assertSame('0.0000', (string) $tabung->fresh()->stock_qty);

        // batal penjualan tukar → tabung kosong ikut dibalik (stok kosong boleh minus sementara ditolak → pakai penjualan baru)
        $this->actingAs($cashier);
        $one = $this->checkout([['product_id' => $gas->id, 'qty' => 1]], 20000, $cash->id);
        $this->actingAs($this->userWithRole('admin'));
        app(SaleService::class)->void(Sale::find($one['id']), 'salah input');
        $this->assertSame('9.0000', (string) $gas->fresh()->stock_qty);
        $this->assertSame('0.0000', (string) $tabung->fresh()->stock_qty);

        // laporan saldo wadah: isi 9 + kosong 0 = 9 (10 awal − 1 terjual tanpa tukar)
        $rep = app(ReportCatalog::class)->run('container-balance', [], auth()->user());
        $row = $rep['rows'][0];
        $this->assertSame('9.0000', $row['full']);
        $this->assertSame('0.0000', $row['empty']);
        $this->assertSame('9.0000', $row['total']);
        $this->assertSame('3.0000', $row['from_customer']);
        $this->assertSame('3.0000', $row['to_supplier']);
        $this->assertSame('1.0000', $row['sold_new']);
        $this->assertSame('13.0000', $row['full_in']);
        $this->get('/reports/container-balance')->assertOk();
    }

    public function test_anomaly_report_collects_suspicious_events(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $wh = Warehouse::create(['code' => 'TK', 'name' => 'Toko', 'is_default' => true]);
        $laci = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);
        $cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $laci->id]);
        $p = $this->product('BRS', 'Beras 5kg', 75000);
        $this->receive($wh, Supplier::create(['code' => 'S', 'name' => 'S']), $p, 20, 70000);
        $session = app(PosSessionService::class)->open($wh->id, $laci->id, '100000');

        $this->checkout([['product_id' => $p->id, 'qty' => 2, 'discount' => 40000]], 110000, $cash->id); // diskon 27% & di bawah modal
        $void = $this->checkout([['product_id' => $p->id, 'qty' => 1]], 75000, $cash->id);
        app(SaleService::class)->void(Sale::find($void['id']), 'pembeli batal');
        $this->postJson('/pos/drawer-opened')->assertSuccessful();
        app(PosSessionService::class)->close($session->fresh(), '150000', 'uang kurang'); // seharusnya 210.000

        $rows = collect(app(ReportCatalog::class)->run('anomalies', [], $admin)['rows']);
        $kinds = $rows->pluck('kind')->all();
        foreach (['Penjualan dibatalkan', 'Diskon manual besar', 'Dijual di bawah modal', 'Laci dibuka manual', 'Uang laci kurang'] as $k) {
            $this->assertContains($k, $kinds, "Kejadian \"{$k}\" harus muncul");
        }
        $this->assertSame('Tinggi', $rows->first()['level'], 'Kejadian tingkat tinggi tampil paling atas');
        $this->assertSame('-60000.00', $rows->firstWhere('kind', 'Uang laci kurang')['value']);

        $this->get('/reports/anomalies')->assertOk();
        $this->actingAs($this->userWithRole('cashier'))->get('/reports/anomalies')->assertForbidden();
    }
}
