<?php

namespace Tests\Feature;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Proofs\ClaudeProofReader;
use App\Domain\Proofs\ProofReader;
use App\Domain\Proofs\ProofService;
use App\Models\Business;
use App\Models\CashAccount;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\TransactionProof;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Pembaca palsu: mengembalikan jawaban yang sudah disiapkan, berurutan. */
class FakeProofReader implements ProofReader
{
    public array $queue = [];

    public bool $on = true;

    public int $calls = 0;

    public function available(): bool
    {
        return $this->on;
    }

    public function name(): string
    {
        return 'fake';
    }

    public function read(string $jpeg, array $context, int $pass = 1): array
    {
        $this->calls++;

        return (array_shift($this->queue) ?? ProofsTest::read()) + ['model' => 'fake'];
    }
}

class ProofsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private FakeProofReader $reader;

    private CashAccount $kas;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->reader = new FakeProofReader;
        $this->app->instance(ProofReader::class, $this->reader);
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $this->kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        app(CashVoucherService::class)->create(['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'amount' => 5000000, 'description' => 'Modal']);
    }

    /** Hasil baca yang bersih: struk Rp55.500 hari ini. */
    public static function read(array $over = []): array
    {
        $base = [
            'is_transaction_document' => true, 'doc_type' => 'struk_belanja', 'direction' => 'out', 'merchant' => 'Toko Sumber Rejeki',
            'doc_date' => now()->toDateString(), 'doc_time' => '10:15', 'reference' => 'TRX-001', 'currency' => 'IDR',
            'subtotal' => 55000, 'discount' => 5000, 'tax' => 5500, 'total' => 55500, 'payment_method' => 'tunai',
            'items' => [['name' => 'Kertas HVS', 'qty' => 2, 'unit_price' => 25000, 'amount' => 50000], ['name' => 'Pulpen', 'qty' => 1, 'unit_price' => 5000, 'amount' => 5000]],
            'legibility' => 'jelas', 'confidence' => ['overall' => 97, 'total' => 98, 'date' => 96, 'merchant' => 95, 'reference' => 95, 'items' => 94], 'notes' => '',
        ];
        $conf = array_merge($base['confidence'], $over['confidence'] ?? []);

        return array_merge($base, $over, ['confidence' => $conf]);
    }

    /** Bukti sederhana tanpa rincian: hanya nominal & nomor. */
    public static function simple(float $total, string $ref, string $type = 'bukti_transfer'): array
    {
        return self::read(['total' => $total, 'reference' => $ref, 'doc_type' => $type, 'subtotal' => -1, 'discount' => -1, 'tax' => -1, 'items' => []]);
    }

    private function jpeg(string $name = 'nota.jpg', int $seed = 1, int $w = 400, int $h = 600): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        mt_srand($seed); // pola acak per seed → gambar berbeda secara visual
        for ($i = 0; $i < 40; $i++) {
            $g = mt_rand(0, 255);
            $x = mt_rand(0, $w - 40);
            $y = mt_rand(0, $h - 40);
            imagefilledrectangle($img, $x, $y, $x + mt_rand(20, 160), $y + mt_rand(20, 160), imagecolorallocate($img, $g, $g, $g));
        }
        ob_start();
        imagejpeg($img, null, 90);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }

    private function upload(array $reads = [], int $seed = 1, string $name = 'nota.jpg'): TransactionProof
    {
        $this->reader->queue = $reads ?: [self::read(), self::read()];
        $res = $this->postJson('/proofs', ['files' => [$this->jpeg($name, $seed)]])->assertCreated();

        return TransactionProof::findOrFail($res->json('proofs.0.id'));
    }

    public function test_clean_receipt_is_detected_with_double_read(): void
    {
        $p = $this->upload();

        $this->assertSame('detected', $p->status, json_encode($p->issues));
        $this->assertSame(2, $this->reader->calls, 'Dibaca dua kali untuk dicocokkan');
        $this->assertSame('struk_belanja', $p->doc_type);
        $this->assertSame('55500.00', $p->total);
        $this->assertSame(now()->toDateString(), $p->proof_date->toDateString());
        $this->assertCount(2, $p->items);
        Storage::disk('local')->assertExists($p->original_path);
        Storage::disk('local')->assertExists($p->image_path);
        $this->assertNotNull($p->dhash);
    }

    public function test_disagreeing_reads_and_inconsistent_numbers_need_review(): void
    {
        $p = $this->upload([self::read(), self::read(['total' => 85500])]);
        $this->assertSame('needs_review', $p->status);
        $this->assertContains('reads_disagree', array_column($p->issues, 'code'));

        $bad = self::read(['total' => 60000, 'reference' => 'B-2', 'doc_date' => now()->addDays(5)->toDateString(), 'confidence' => ['total' => 60]]);
        $q = $this->upload([$bad, $bad], 2);
        $codes = array_column($q->issues, 'code');
        foreach (['sum_mismatch', 'future_date', 'low_confidence'] as $c) {
            $this->assertContains($c, $codes, $c);
        }
        $this->assertSame('needs_review', $q->status);

        $nd = self::read(['is_transaction_document' => false, 'doc_type' => 'bukan_bukti', 'total' => -1, 'reference' => '']);
        $r = $this->upload([$nd, $nd], 3);
        $this->assertContains('not_document', array_column($r->issues, 'code'));
        $this->assertNull($r->total, 'Angka tidak terbaca (-1) disimpan kosong, bukan 0');
    }

    public function test_missing_subtotal_in_one_read_is_not_a_contradiction(): void
    {
        $p = $this->upload([self::read(['reference' => 'S-1']), self::read(['reference' => 'S-1', 'subtotal' => -1, 'tax' => -1])], 61);
        $this->assertSame('detected', $p->status, json_encode($p->issues));

        $q = $this->upload([self::read(['reference' => 'S-2']), self::read(['reference' => 'S-2', 'subtotal' => 60000])], 62);
        $this->assertContains('reads_disagree', array_column($q->issues, 'code'), 'Dua-duanya terbaca tapi beda → dicek');
    }

    public function test_duplicate_file_and_document_detected(): void
    {
        $this->upload([], 7);
        $dup = $this->upload([], 7);
        $this->assertContains('duplicate_file', array_column($dup->issues, 'code'));

        $sameDoc = $this->upload([], 8);
        $this->assertContains('duplicate_document', array_column($sameDoc->issues, 'code'), 'Nomor+tanggal+nominal sama');
        $this->assertSame('needs_review', $sameDoc->status);
    }

    public function test_manual_mode_and_confirmation(): void
    {
        $this->reader->on = false;
        $p = $this->upload();
        $this->assertSame('manual', $p->status);
        $this->assertSame(0, $this->reader->calls);

        $this->postJson("/proofs/{$p->id}/confirm", ['doc_type' => 'kuitansi', 'doc_date' => now()->toDateString(), 'total' => 120000, 'merchant' => 'Pak Budi'])
            ->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertSame('120000.00', $p->fresh()->total);
        $this->postJson("/proofs/{$p->id}/confirm", ['doc_type' => 'kuitansi', 'doc_date' => now()->addDays(3)->toDateString(), 'total' => 1])->assertUnprocessable();
    }

    public function test_heic_needs_browser_conversion_and_keeps_original(): void
    {
        $heic = UploadedFile::fake()->createWithContent('IMG_0001.HEIC', "\x00\x00\x00\x18ftypheic".str_repeat("\x00", 200));
        if (! class_exists(\Imagick::class)) {
            $this->postJson('/proofs', ['files' => [$heic]])->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        $this->reader->queue = [self::read(), self::read()];
        $res = $this->postJson('/proofs', ['files' => [$heic], 'converted' => [$this->jpeg('IMG_0001.jpg', 11)]])->assertCreated();
        $p = TransactionProof::find($res->json('proofs.0.id'));
        $this->assertStringEndsWith('.heic', $p->original_path, 'File asli HEIC tetap diarsipkan');
        $this->assertSame('detected', $p->status);

        $this->postJson('/proofs', ['files' => [UploadedFile::fake()->create('virus.exe', 10)]])->assertUnprocessable();
    }

    public function test_expense_requires_verified_proof_and_links_it(): void
    {
        $cat = ExpenseCategory::first()->id;
        $body = ['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'expense_category_id' => $cat, 'amount' => 55500, 'description' => 'ATK'];

        $this->post('/finance/vouchers', $body)->assertSessionHasErrors('proof_ids');

        $review = $this->upload([self::read(['reference' => 'R-1']), self::read(['reference' => 'R-1', 'total' => 99999])], 21);
        $this->post('/finance/vouchers', $body + ['proof_ids' => [$review->id]])->assertSessionHasErrors('proof_ids');

        $ok = $this->upload([self::read(['reference' => 'R-2']), self::read(['reference' => 'R-2'])], 22, 'nota2.jpg');
        $this->assertSame('detected', $ok->status, json_encode($ok->issues));
        $this->post('/finance/vouchers', $body + ['proof_ids' => [$ok->id]])->assertRedirect()->assertSessionHasNoErrors();
        $ok->refresh();
        $this->assertNotNull($ok->proofable_id);
        $this->assertSame('cash_voucher', ProofService::kindOf($ok->proofable));

        // bukti yang sama tidak bisa dipakai dua kali
        $this->post('/finance/vouchers', $body + ['proof_ids' => [$ok->id]])->assertSessionHasErrors('proof_ids');

        // nominal berbeda → tetap tersimpan, tapi diberi peringatan
        $other = $this->upload([self::simple(55500, 'X-9'), self::simple(55500, 'X-9')], 23);
        $this->post('/finance/vouchers', array_merge($body, ['amount' => 70000, 'proof_ids' => [$other->id]]))->assertSessionHas('warning');
        $this->assertContains('amount_mismatch', array_column($other->fresh()->issues, 'code'));
    }

    public function test_purchase_receipt_payment_and_stock_documents_require_proof(): void
    {
        $wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang']);
        $supplier = Supplier::create(['code' => 'S1', 'name' => 'Supplier']);
        $prod = Product::create(['sku' => 'A', 'name' => 'Produk A', 'base_unit_id' => $this->unit()->id, 'selling_price' => 10000]);
        $prod->units()->create(['unit_id' => $prod->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        $gr = ['supplier_id' => $supplier->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $prod->id, 'qty' => 5, 'unit_price' => 11100]]];

        $this->post('/purchases/receipts', $gr)->assertSessionHasErrors('proof_ids');
        $proof = $this->upload([self::simple(55500, 'INV-1', 'nota_pembelian'), self::simple(55500, 'INV-1', 'nota_pembelian')], 31);
        $this->post('/purchases/receipts', $gr + ['proof_ids' => [$proof->id]])->assertRedirect()->assertSessionHasNoErrors();
        $invoice = PurchaseInvoice::first();

        $this->post("/purchases/invoices/{$invoice->id}/pay", ['amount' => 10000, 'cash_account_id' => $this->kas->id])->assertSessionHasErrors('proof_ids');
        $pay = $this->upload([self::simple(10000, 'TF-1'), self::simple(10000, 'TF-1')], 32);
        $this->post("/purchases/invoices/{$invoice->id}/pay", ['amount' => 10000, 'cash_account_id' => $this->kas->id, 'proof_ids' => [$pay->id]])->assertSessionHasNoErrors();

        $doc = ['source' => 'adjustment', 'date' => now()->toDateString(), 'warehouse_id' => $wh->id, 'items' => json_encode([['product_id' => $prod->id, 'qty' => 1, 'unit_price' => 0]]), 'post' => true, 'reason' => 'koreksi'];
        $this->post('/inventory/in', $doc)->assertSessionHasErrors('proof_ids');
        $this->post('/inventory/in', array_merge($doc, ['post' => false]))->assertRedirect()->assertSessionHasNoErrors(); // draft boleh tanpa bukti
        $draft = StockDocument::latest('id')->first();
        $this->post("/inventory/in/{$draft->id}/post")->assertSessionHasErrors('proof_ids');
    }

    public function test_daily_page_missing_transactions_and_matching(): void
    {
        $cat = ExpenseCategory::first()->id;
        config(['business_defaults.proof_required' => true]);
        $v = app(CashVoucherService::class)->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id,
            'expense_category_id' => $cat, 'amount' => 55500, 'description' => 'Belanja tanpa bukti']);
        $p = $this->upload([], 41);

        $this->get('/proofs')->assertOk()->assertInertia(fn ($page) => $page->component('proofs/index')
            ->where('totals.count', 1)->where('by_type.0.type', 'struk_belanja')->where('missing.0.id', $v->id));

        $this->getJson("/proofs/{$p->id}")->assertOk()->assertJsonPath('suggestions.0.id', $v->id)->assertJsonPath('suggestions.0.kind', 'cash_voucher');
        $this->post("/proofs/{$p->id}/link", ['kind' => 'cash_voucher', 'id' => $v->id])->assertSessionHas('success');
        $this->get('/proofs')->assertInertia(fn ($page) => $page->where('missing', [])->where('totals.linked', 1));
        $this->get("/proofs/{$p->id}/image")->assertOk()->assertHeader('content-type', 'image/jpeg');
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $p = $this->upload([], 51);
        $this->actingAs($this->userWithRole('cashier'));
        $this->get('/proofs')->assertForbidden();

        $other = $this->userWithRole('admin', Business::create(['name' => 'Toko Lain']));
        $this->actingAs($other);
        $this->get("/proofs/{$p->id}/image")->assertNotFound();
        $this->getJson("/proofs/{$p->id}")->assertNotFound();
    }

    public function test_reader_schema_is_strict(): void
    {
        $schema = ClaudeProofReader::schema();
        $this->assertFalse($schema['additionalProperties']);
        $this->assertEqualsCanonicalizing(array_keys($schema['properties']), $schema['required']);
        $this->assertEqualsCanonicalizing(array_keys($schema['properties']['items']['items']['properties']), $schema['properties']['items']['items']['required']);
        $this->assertNotContains('bukan_bukti', array_diff(array_keys(TransactionProof::TYPES), $schema['properties']['doc_type']['enum']));
    }
}
