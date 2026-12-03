<?php

namespace Tests\Feature;

use App\Domain\Inventory\InventoryLedger;
use App\Domain\Support\CurrentBusiness;
use App\Models\Attachment;
use App\Models\Business;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InventoryHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Warehouse $wh;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]); // kewajiban bukti diuji di ProofsTest
        $this->staff = $this->userWithRole('inventory_staff');
        $this->actingAs($this->staff);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang Utama', 'is_default' => true]);
        $this->product = Product::create(['sku' => 'TB', 'name' => 'Teh Botol', 'base_unit_id' => $this->unit()->id, 'selling_price' => 5000]);
    }

    private function stockIn(array $override = [], array $headers = [])
    {
        return $this->withHeaders($headers)->post('/inventory/in', array_merge([
            'source' => 'opening', 'date' => now()->toDateString(), 'warehouse_id' => $this->wh->id, 'post' => '1',
            'items' => json_encode([['product_id' => $this->product->id, 'qty' => 10, 'unit_price' => 3000]]),
        ], $override));
    }

    public function test_staff_can_post_stock_in_and_pages_render(): void
    {
        $this->stockIn()->assertRedirect()->assertSessionHas('success');
        $this->assertSame('10.0000', $this->product->fresh()->stock_qty);
        $this->assertSame('3000.0000', $this->product->fresh()->current_cost);

        $doc = StockDocument::first();
        $this->get("/inventory/in/{$doc->id}")->assertOk();
        $this->get('/inventory')->assertOk();
        $this->get("/inventory/card/{$this->product->id}")->assertOk()->assertInertia(fn ($p) => $p->where('movements.total', 1));
        $this->get('/inventory/movements')->assertOk();
        $this->get('/inventory/analysis')->assertOk();
        $this->get('/inventory/transfers')->assertOk();
        $this->get('/inventory/opnames')->assertOk();
        $this->get('/dashboard')->assertOk();
    }

    public function test_double_submit_with_same_idempotency_key_posts_once(): void
    {
        $headers = ['X-Idempotency-Key' => 'abc-123'];
        $this->stockIn([], $headers)->assertRedirect();
        $this->stockIn([], $headers)->assertRedirect()->assertSessionHas('success', 'Permintaan ini sudah diproses sebelumnya.');

        $this->assertSame(1, StockDocument::count());
        $this->assertSame('10.0000', $this->product->fresh()->stock_qty);
    }

    public function test_stock_out_more_than_available_is_rejected_with_friendly_message(): void
    {
        $this->stockIn();
        $this->post('/inventory/out', [
            'source' => 'damaged', 'date' => now()->toDateString(), 'warehouse_id' => $this->wh->id, 'notes' => 'Pecah', 'post' => '1',
            'items' => json_encode([['product_id' => $this->product->id, 'qty' => 15]]),
        ])->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'tidak cukup'));

        $this->assertSame('10.0000', $this->product->fresh()->stock_qty);
        $this->assertSame(1, StockMovement::count());
        $this->assertSame('draft', StockDocument::where('direction', 'out')->first()?->status ?? 'draft', 'Posting gagal tidak menyisakan stok berubah');
    }

    public function test_stock_out_requires_reason(): void
    {
        $this->post('/inventory/out', [
            'source' => 'damaged', 'date' => now()->toDateString(), 'warehouse_id' => $this->wh->id,
            'items' => json_encode([['product_id' => $this->product->id, 'qty' => 1]]),
        ])->assertSessionHasErrors('notes');
    }

    public function test_only_void_permission_can_cancel_posted_document(): void
    {
        $this->stockIn();
        $doc = StockDocument::first();

        $this->post("/inventory/in/{$doc->id}/void", ['reason' => 'salah input'])->assertForbidden(); // staff tidak punya inventory.void

        $manager = $this->userWithRole('manager');
        $this->actingAs($manager)->post("/inventory/in/{$doc->id}/void", ['reason' => 'salah input'])->assertSessionHas('success');
        $this->assertSame('void', $doc->fresh()->status);
        $this->assertSame('0.0000', $this->product->fresh()->stock_qty);
        $this->actingAs($manager)->delete("/inventory/in/{$doc->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('stock_documents', ['id' => $doc->id]);
    }

    public function test_cashier_cannot_record_stock_and_cost_is_hidden(): void
    {
        $this->stockIn();
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier)->get('/inventory')->assertForbidden();
        $this->actingAs($cashier)->post('/inventory/in', [])->assertForbidden();

        $auditor = $this->userWithRole('auditor');
        $this->actingAs($auditor)->get('/inventory')->assertOk();
        $this->actingAs($auditor)->post('/inventory/in', [])->assertForbidden();
    }

    public function test_transfer_approval_requires_permission(): void
    {
        $this->stockIn();
        $wh2 = Warehouse::create(['code' => 'G2', 'name' => 'Toko']);
        $this->post('/inventory/transfers', ['date' => now()->toDateString(), 'from_warehouse_id' => $this->wh->id, 'to_warehouse_id' => $wh2->id, 'submit' => true,
            'items' => [['product_id' => $this->product->id, 'qty' => 4]]])->assertRedirect();
        $t = StockTransfer::first();
        $this->assertSame('requested', $t->status);

        $this->post("/inventory/transfers/{$t->id}/approve")->assertForbidden();
        $this->actingAs($this->userWithRole('manager'))->post("/inventory/transfers/{$t->id}/approve")->assertSessionHas('success');
        $this->actingAs($this->staff)->post("/inventory/transfers/{$t->id}/ship", ['qty_sent' => [$t->items->first()->id => 4]])->assertSessionHas('success');
        $this->post("/inventory/transfers/{$t->id}/receive", ['qty_received' => [$t->items->first()->id => 4]])->assertSessionHas('success');
        $this->assertSame('completed', $t->fresh()->status);
        $this->assertSame('6.0000', InventoryLedger::available($this->product->id, $this->wh->id));
        $this->assertSame('4.0000', InventoryLedger::available($this->product->id, $wh2->id));
    }

    public function test_cannot_use_other_business_warehouse_or_product(): void
    {
        $other = Business::create(['name' => 'Lain']);
        $foreignWh = CurrentBusiness::runAs($other->id, fn () => Warehouse::create(['code' => 'X', 'name' => 'Asing']));

        $this->stockIn(['warehouse_id' => $foreignWh->id])->assertSessionHasErrors('warehouse_id');
        $this->assertSame(0, StockMovement::withoutGlobalScopes()->count());
    }

    public function test_attachment_upload_is_private_and_validated(): void
    {
        $this->stockIn(['attachments' => [UploadedFile::fake()->create('nota.pdf', 100, 'application/pdf')]])->assertRedirect();
        $att = Attachment::first();
        $this->assertNotNull($att);
        $this->assertStringStartsWith('attachments/', $att->path);
        $this->get("/attachments/{$att->id}")->assertOk();

        $this->stockIn(['attachments' => [UploadedFile::fake()->create('virus.php', 10, 'application/x-php')]])->assertSessionHasErrors('attachments.0');
    }
}
