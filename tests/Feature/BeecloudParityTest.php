<?php

namespace Tests\Feature;

use App\Domain\Purchasing\PurchasingService;
use App\Domain\Reports\DataQuery;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesReturnService;
use App\Domain\Support\CurrentBusiness;
use App\Models\Business;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\JournalEntryLine;
use App\Models\LabelPaper;
use App\Models\PaymentBatch;
use App\Models\PaymentMethod;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SavedQuery;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Selisih dengan Beecloud yang ditutup: monitor/rekap kasir, status terminal, pembayaran multi-faktur, daftar retur, ukuran label, query data. */
class BeecloudParityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $wh;

    private CashAccount $drawer;

    private CashAccount $bank;

    private PaymentMethod $cash;

    private PaymentMethod $transfer;

    private PaymentMethod $credit;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]); // kewajiban bukti diuji di ProofsTest
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang']);
        $this->drawer = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);
        $this->bank = CashAccount::create(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank']);
        $this->cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->drawer->id]);
        $this->transfer = PaymentMethod::create(['code' => 'TRF', 'name' => 'Transfer', 'type' => 'bank_transfer', 'requires_reference' => false, 'cash_account_id' => $this->bank->id]);
        $this->credit = PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
    }

    private function idem(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    private function product(string $sku, string $price): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'base_unit_id' => $this->unit()->id, 'selling_price' => $price]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        $supplier = Supplier::firstOrCreate(['code' => 'S1'], ['name' => 'Supplier Stok']);
        app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => 100, 'unit_price' => (int) $price / 2]]]);

        return $p;
    }

    private function creditSale(Customer $c, Product $p, int $qty): Sale
    {
        return app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'customer_id' => $c->id,
            'items' => [['product_id' => $p->id, 'qty' => $qty]], 'payments' => [['payment_method_id' => $this->credit->id, 'amount' => (int) $p->selling_price * $qty]]]);
    }

    private function journalBalanced(): void
    {
        $this->assertSame(
            (string) JournalEntryLine::sum('debit'),
            (string) JournalEntryLine::sum('credit'),
            'Total debit harus sama dengan kredit',
        );
    }

    public function test_cashier_monitor_shift_terminal_status_and_force_end(): void
    {
        $p = $this->product('A', '10000');
        $t1 = PosTerminal::create(['code' => 'KSR-01', 'name' => 'Kasir depan', 'warehouse_id' => $this->wh->id, 'cash_account_id' => $this->drawer->id]);
        $svc = app(PosSessionService::class);

        // shift 1 → ditutup → shift 2 di terminal yang sama, hari yang sama
        $s1 = $svc->open($this->wh->id, $this->drawer->id, '50000', $t1->id);
        $this->assertSame(1, (int) $s1->shift);
        $svc->close($s1, '50000', null);
        $s2 = $svc->open($this->wh->id, $this->drawer->id, '50000', $t1->id);
        $this->assertSame(2, (int) $s2->shift);

        // transaksi kasir & unduh katalog mencatat terakhir upload/download terminal
        $this->getJson('/pos/catalog')->assertOk();
        $this->postJson('/pos/checkout', ['items' => [['product_id' => $p->id, 'qty' => 3]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 30000]]], $this->idem())->assertOk();
        $t1->refresh();
        $this->assertNotNull($t1->last_download_at);
        $this->assertNotNull($t1->last_upload_at);

        // monitor: tab sesi aktif + total
        $this->get('/pos/sessions?tab=active')->assertOk()->assertInertia(fn ($pg) => $pg->component('sales/pos-sessions')
            ->where('totals.sessions', 1)->where('totals.trx', 1)->where('totals.omzet', '30000.00')->where('totals.received', '30000.00')
            ->where('sessions.data.0.shift', 2)->where('sessions.data.0.terminal', 'KSR-01 · Kasir depan')->where('sessions.data.0.live_cash', '80000.00'));
        // riwayat: filter terminal
        $this->get("/pos/sessions?tab=history&terminal={$t1->id}")->assertInertia(fn ($pg) => $pg->where('totals.sessions', 2));
        $this->get('/pos/sessions?tab=history&terminal=none')->assertInertia(fn ($pg) => $pg->where('totals.sessions', 0));

        // rekap sesi kasir sebagai laporan (bisa diekspor)
        $this->get("/reports/pos-sessions?terminal={$t1->id}")->assertOk()->assertInertia(fn ($pg) => $pg->where('result.totals.number', '2 sesi')->where('result.totals.omzet', '30000.00'));
        $this->get('/reports/pos-sessions/export/csv')->assertOk();

        // status terminal: sedang dipakai → kepala kasir mengakhiri sesi yang tertinggal
        $this->get('/pos/terminals')->assertOk()->assertInertia(fn ($pg) => $pg->where('terminals.0.session.number', $s2->number)->where('terminals.0.session.expected_cash', '80000.00'));
        $supervisor = $this->userWithRole('cashier_supervisor');
        $this->actingAs($supervisor)->from('/pos/terminals')
            ->post("/pos/sessions/{$s2->id}/close", ['counted_cash' => 75000, 'note' => 'Lupa tutup', 'stay' => true], $this->idem())
            ->assertRedirect('/pos/terminals')->assertSessionHas('success');
        $this->assertSame('closed', $s2->fresh()->status);
        $this->assertSame('-5000.00', $s2->fresh()->difference);
        $this->actingAs($supervisor)->get('/pos/terminals')->assertInertia(fn ($pg) => $pg->where('terminals.0.session', null));

        // kasir biasa tidak bisa melihat status terminal
        $this->actingAs($this->userWithRole('cashier'))->get('/pos/terminals')->assertForbidden();
    }

    public function test_receivable_receipt_for_many_invoices_in_one_document(): void
    {
        $p = $this->product('A', '100000');
        $c = Customer::create(['code' => 'C1', 'name' => 'Toko Budi', 'term_type' => 'credit', 'term_days' => 30, 'credit_limit' => 0]);
        $other = Customer::create(['code' => 'C2', 'name' => 'Toko Lain', 'term_type' => 'credit', 'term_days' => 30]);
        $a = $this->creditSale($c, $p, 1); // 100.000
        $b = $this->creditSale($c, $p, 2); // 200.000
        $x = $this->creditSale($other, $p, 1);

        // daftar faktur terbuka per pelanggan
        $this->getJson("/finance/receipts/invoices?party={$c->id}")->assertOk()->assertJsonCount(2)->assertJsonPath('0.number', $a->number);
        $this->get('/finance/receipts')->assertOk()->assertInertia(fn ($pg) => $pg->component('finance/payment-batches')->where('outstanding', '400000.00'));

        // faktur milik pelanggan lain ditolak, tanpa ada yang tersimpan
        $this->post('/finance/receipts', ['party_id' => $c->id, 'payment_method_id' => $this->transfer->id, 'date' => now()->toDateString(),
            'lines' => [['invoice_id' => $a->id, 'amount' => 100000], ['invoice_id' => $x->id, 'amount' => 100000]]], $this->idem())->assertSessionHas('error');
        $this->assertSame(0, PaymentBatch::count());
        $this->assertSame('100000.00', $a->fresh()->balance_due);
        // melebihi sisa tagihan ditolak
        $this->post('/finance/receipts', ['party_id' => $c->id, 'payment_method_id' => $this->transfer->id, 'date' => now()->toDateString(),
            'lines' => [['invoice_id' => $a->id, 'amount' => 150000]]], $this->idem())->assertSessionHas('error');

        // lunasi faktur A + sebagian faktur B dalam satu dokumen
        $this->post('/finance/receipts', ['party_id' => $c->id, 'payment_method_id' => $this->transfer->id, 'date' => now()->toDateString(), 'reference' => 'TRF-001',
            'lines' => [['invoice_id' => $a->id, 'amount' => 100000], ['invoice_id' => $b->id, 'amount' => 50000], ['invoice_id' => $b->id + 999, 'amount' => 0]]], $this->idem())
            ->assertSessionHas('success');
        $batch = PaymentBatch::firstOrFail();
        $this->assertSame('receivable', $batch->type);
        $this->assertSame('150000.00', $batch->total);
        $this->assertSame(2, (int) $batch->invoice_count);
        $this->assertStringStartsWith('PNR/', $batch->number);
        $this->assertSame('paid', $a->fresh()->payment_status);
        $this->assertSame('partial', $b->fresh()->payment_status);
        $this->assertSame('150000.00', $b->fresh()->balance_due);
        $this->assertSame(2, SalePayment::where('payment_batch_id', $batch->id)->count());
        $this->assertSame('150000.00', $this->bank->fresh()->balance);
        $this->journalBalanced();

        $this->get('/finance/receipts?q=TRF-001')->assertInertia(fn ($pg) => $pg->where('rows.data.0.number', $batch->number)->where('rows.data.0.count', 2)
            ->where('rows.data.0.lines.0.number', $a->number));
        // staf tanpa izin pembayaran tidak bisa mencatat
        $this->actingAs($this->userWithRole('owner'))->post('/finance/receipts', ['party_id' => $c->id, 'payment_method_id' => $this->transfer->id,
            'date' => now()->toDateString(), 'lines' => [['invoice_id' => $b->id, 'amount' => 1000]]], $this->idem())->assertForbidden();
    }

    public function test_payable_payment_for_many_purchase_invoices(): void
    {
        $p = $this->product('A', '10000');
        $supplier = Supplier::create(['code' => 'S9', 'name' => 'PT Sumber', 'term_type' => 'credit', 'term_days' => 14]);
        $svc = app(PurchasingService::class);
        [$gr1] = $svc->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'qty' => 10, 'unit_price' => 5000]]]);
        [$gr2] = $svc->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'qty' => 4, 'unit_price' => 5000]]]);
        $i1 = $gr1->invoice;
        $i2 = $gr2->invoice;
        $this->bank->forceFill(['balance' => 500000])->save();

        $this->getJson("/finance/payments/invoices?party={$supplier->id}")->assertOk()->assertJsonCount(2);
        $this->post('/finance/payments', ['party_id' => $supplier->id, 'cash_account_id' => $this->bank->id, 'date' => now()->toDateString(),
            'lines' => [['invoice_id' => $i1->id, 'amount' => 50000], ['invoice_id' => $i2->id, 'amount' => 20000]]], $this->idem())->assertSessionHas('success');

        $batch = PaymentBatch::where('type', 'payable')->firstOrFail();
        $this->assertSame('70000.00', $batch->total);
        $this->assertSame('paid', $i1->fresh()->payment_status);
        $this->assertSame('paid', $i2->fresh()->payment_status);
        $this->assertSame(2, SupplierPayment::where('payment_batch_id', $batch->id)->count());
        $this->assertSame('430000.00', $this->bank->fresh()->balance);
        $this->assertSame('0.00', (string) PurchaseInvoice::where('supplier_id', $supplier->id)->sum('balance_due') ?: '0.00');
        $this->journalBalanced();
        $this->get('/finance/payments')->assertOk()->assertInertia(fn ($pg) => $pg->where('type', 'payable')->where('rows.data.0.total', '70000.00'));
    }

    public function test_return_lists_for_sales_and_purchases(): void
    {
        $p = $this->product('A', '10000');
        $sale = app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'items' => [['product_id' => $p->id, 'qty' => 3]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 30000]]]);
        app(SalesReturnService::class)->create($sale, ['reason' => 'Kemasan rusak', 'settlement' => 'refund', 'cash_account_id' => $this->drawer->id,
            'items' => [['sale_item_id' => $sale->items->first()->id, 'qty' => 1, 'condition' => 'good']]]);

        $this->get('/sales-returns')->assertOk()->assertInertia(fn ($pg) => $pg->component('sales/returns')->where('type', 'sale')
            ->where('rows.data.0.invoice', $sale->number)->where('rows.data.0.reason', 'Kemasan rusak')->where('total', '10000.00'));
        $this->get('/sales-returns?settlement=reduce_receivable')->assertInertia(fn ($pg) => $pg->where('rows.data', []));
        $this->get('/purchase-returns')->assertOk()->assertInertia(fn ($pg) => $pg->where('type', 'purchase'));
        $this->actingAs($this->userWithRole('inventory_staff'))->get('/sales-returns')->assertForbidden();
    }

    public function test_label_paper_sizes_master_and_label_page(): void
    {
        $this->post('/master/label-papers', ['code' => '001', 'name' => 'SATO CG408 Roll 3 kolom', 'type' => 'barcode', 'label_width' => 33, 'label_height' => 20.5,
            'columns' => 3, 'gap' => 1, 'margin' => 1, 'is_active' => true])->assertSessionHasNoErrors();
        $this->post('/master/label-papers', ['code' => '002', 'name' => 'Label rak A4', 'type' => 'shelf', 'label_width' => 63, 'label_height' => 34,
            'columns' => 3, 'gap' => 2, 'margin' => 8, 'is_active' => false])->assertSessionHasNoErrors();
        $this->post('/master/label-papers', ['code' => '003', 'name' => 'Salah', 'type' => 'lain', 'label_width' => 5, 'label_height' => 20, 'columns' => 3, 'gap' => 1, 'margin' => 1])
            ->assertSessionHasErrors(['type', 'label_width']);
        $this->assertSame(2, LabelPaper::count());

        // halaman cetak label hanya menampilkan ukuran aktif
        $this->get('/products-labels')->assertOk()->assertInertia(fn ($pg) => $pg->has('papers', 1)->where('papers.0.code', '001')->where('papers.0.label_height', '20.5'));
    }

    public function test_data_query_is_safe_scoped_and_permission_aware(): void
    {
        $p = $this->product('A', '10000');
        $q = $this->product('B', '20000');
        $svc = app(SaleService::class);
        foreach ([[$p, 2], [$q, 1], [$p, 1]] as [$prod, $qty]) {
            $svc->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'items' => [['product_id' => $prod->id, 'qty' => $qty]],
                'payments' => [['payment_method_id' => $this->cash->id, 'amount' => (int) $prod->selling_price * $qty]]]);
        }
        // data bisnis lain tidak boleh ikut
        $otherBiz = Business::create(['name' => 'Toko Lain']);
        CurrentBusiness::runAs($otherBiz->id, fn () => Product::create(['sku' => 'X', 'name' => 'Rahasia toko lain', 'base_unit_id' => $this->unit('PCS', $otherBiz->id)->id, 'selling_price' => 1]));

        $this->get('/query')->assertOk()->assertInertia(fn ($pg) => $pg->component('reports/query')->where('catalog.0.key', 'sales'));

        // daftar baris + filter + urutan
        $this->postJson('/query/run', ['dataset' => 'products', 'columns' => ['sku', 'name', 'price', 'cost'], 'filters' => [['column' => 'price', 'op' => '>=', 'value' => '15000']],
            'sort' => 'sku', 'dir' => 'asc'])->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.sku', 'B')->assertJsonPath('rows.0.cost', '10000.0000');
        $this->postJson('/query/run', ['dataset' => 'products', 'columns' => ['name']])->assertOk()->assertJsonCount(2, 'rows');

        // kelompok & ringkasan: qty terjual per produk
        $res = $this->postJson('/query/run', ['dataset' => 'sale_items', 'group' => ['sku'], 'aggregates' => [['fn' => 'sum', 'column' => 'qty'], ['fn' => 'count', 'column' => '']],
            'sort' => 'sum_qty', 'dir' => 'desc'])->assertOk()->json();
        $this->assertSame('A', $res['rows'][0]['sku']);
        $this->assertEquals(3, (float) $res['rows'][0]['sum_qty']);
        $this->assertEquals(2, (int) $res['rows'][0]['count_all']);

        // nilai filter diperlakukan sebagai data, bukan SQL; kolom/operator di luar daftar ditolak
        $this->postJson('/query/run', ['dataset' => 'products', 'columns' => ['name'], 'filters' => [['column' => 'name', 'op' => 'contains', 'value' => "' OR 1=1 -- %"]]])
            ->assertOk()->assertJsonCount(0, 'rows');
        $this->postJson('/query/run', ['dataset' => 'products', 'columns' => ['password']])->assertStatus(422);
        $this->postJson('/query/run', ['dataset' => 'users', 'columns' => ['name']])->assertStatus(422);
        $this->postJson('/query/run', ['dataset' => 'products', 'columns' => ['name'], 'filters' => [['column' => 'name', 'op' => 'OR', 'value' => 'x']]])->assertStatus(422);

        // simpan, ekspor, hapus
        $def = ['dataset' => 'sales', 'group' => ['day'], 'aggregates' => [['fn' => 'sum', 'column' => 'total']]];
        $this->post('/query/saved', ['name' => 'Omzet harian', 'definition' => $def])->assertSessionHas('success');
        $this->assertSame('sales', SavedQuery::firstOrFail()->dataset);
        $this->get('/query/export/xlsx?q='.urlencode(json_encode($def)).'&title=Omzet')->assertOk();
        $this->delete('/query/saved/'.SavedQuery::first()->id)->assertSessionHas('success');
        $this->assertSame(0, SavedQuery::count());

        // staf gudang tanpa izin query; pengguna tanpa izin HPP tidak melihat & tidak bisa memakai kolom HPP
        $this->actingAs($this->userWithRole('inventory_staff'))->get('/query')->assertForbidden();
        $sales = $this->userWithRole('sales');
        $products = collect(DataQuery::catalog($sales))->firstWhere('key', 'products');
        $this->assertNotContains('cost', array_column($products['columns'], 'key'));
        $this->assertNull(collect(DataQuery::catalog($sales))->firstWhere('key', 'journal'), 'Jurnal butuh izin laporan keuangan');
        $this->expectException(ValidationException::class);
        app(DataQuery::class)->run(['dataset' => 'products', 'columns' => ['name', 'cost']], $sales);
    }
}
