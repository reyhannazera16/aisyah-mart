<?php

namespace Tests\Feature;

use App\Domain\Proofs\ClaudeProofReader;
use App\Domain\Proofs\GroqProofReader;
use App\Domain\Proofs\ProofReader;
use App\Domain\Proofs\ProofReaderException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GroqProofReaderTest extends TestCase
{
    private array $ctx = ['business' => 'AISYAH MART', 'today' => '2026-11-30'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.groq.key' => 'gsk_test', 'proofs.provider' => 'auto']);
    }

    private function reply(array|string $content, int $tokens = 100): array
    {
        return ['choices' => [['message' => ['content' => is_array($content) ? json_encode($content) : $content]]], 'usage' => ['total_tokens' => $tokens]];
    }

    public function test_provider_switch(): void
    {
        $this->assertInstanceOf(GroqProofReader::class, app(ProofReader::class));
        config(['services.groq.key' => null]);
        $this->assertInstanceOf(ClaudeProofReader::class, app(ProofReader::class));
        config(['services.groq.key' => 'x', 'proofs.provider' => 'anthropic']);
        $this->assertInstanceOf(ClaudeProofReader::class, app(ProofReader::class));
    }

    public function test_pass_one_reads_image_with_vision_model(): void
    {
        Http::fake(['api.groq.com/*' => Http::response($this->reply(['doc_type' => 'struk_belanja', 'total' => '165000', 'doc_date' => '2026-11-29',
            'confidence' => ['overall' => 97, 'total' => 99], 'items' => [['name' => 'HVS', 'qty' => 2, 'unit_price' => 52000, 'amount' => 104000]]]), 200)]);

        $r = (new GroqProofReader)->read('JPEGDATA', $this->ctx, 1);

        $this->assertSame(165000.0, $r['total']);
        $this->assertSame(-1.0, $r['subtotal'], 'Kunci yang tidak dijawab = tidak terbaca');
        $this->assertSame(0, $r['confidence']['date'], 'Keyakinan yang tidak dijawab = 0 (akan diperiksa manusia)');
        $this->assertSame('groq:qwen/qwen3.8-27b', $r['model']);
        Http::assertSent(fn (Request $req) => $req['model'] === 'qwen/qwen3.8-27b'
            && str_starts_with($req['messages'][1]['content'][1]['image_url']['url'], 'data:image/jpeg;base64,')
            && $req['response_format']['type'] === 'json_object'
            && $req->hasHeader('Authorization', 'Bearer gsk_test'));
    }

    public function test_pass_two_transcribes_then_extracts_with_text_model(): void
    {
        Http::fakeSequence('api.groq.com/*')
            ->push($this->reply("TOKO SUMBER REJEKI\nTOTAL 165.000", 300))
            ->push($this->reply(['total' => 165000, 'reference' => 'SR-1'], 200));

        $r = (new GroqProofReader)->read('JPEGDATA', $this->ctx, 2);

        $this->assertSame(165000.0, $r['total']);
        $this->assertSame(['qwen/qwen3.8-27b' => 300, 'openai/gpt-oss-120b' => 200], $r['usage']);
        $sent = Http::recorded()->map(fn ($p) => $p[0]['model'])->all();
        $this->assertSame(['qwen/qwen3.8-27b', 'openai/gpt-oss-120b'], $sent);
        Http::assertSent(fn (Request $req) => $req['model'] === 'openai/gpt-oss-120b' && str_contains($req['messages'][1]['content'], 'TOTAL 165.000'));
    }

    public function test_errors_map_to_retryable_or_not(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);
        try {
            (new GroqProofReader)->read('X', $this->ctx, 1);
            $this->fail('harus gagal');
        } catch (ProofReaderException $e) {
            $this->assertFalse($e->retryable);
            $this->assertStringContainsString('GROQ_API_KEY', $e->getMessage());
        }
    }

    public function test_rate_limit_is_retryable(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'rate limit']], 429, ['retry-after' => '300'])]);
        try {
            (new GroqProofReader)->read('X', $this->ctx, 1);
            $this->fail('harus gagal');
        } catch (ProofReaderException $e) {
            $this->assertTrue($e->retryable, 'Batas per menit → dicoba ulang oleh job');
        }
    }

    public function test_normalize_cleans_messy_answers(): void
    {
        $r = GroqProofReader::normalize(['doc_type' => 'nota', 'total' => '1.250.000', 'payment_method' => 'cash', 'items' => 'x', 'confidence' => ['overall' => 150]]);
        $this->assertSame('lainnya', $r['doc_type']);
        $this->assertSame(1250000.0, $r['total']);
        $this->assertSame('tidak_tertulis', $r['payment_method']);
        $this->assertSame([], $r['items']);
        $this->assertSame(100, $r['confidence']['overall']);
        $this->assertEqualsCanonicalizing(ClaudeProofReader::schema()['required'], array_keys($r), 'Bentuk jawaban sama dengan skema Claude');
    }
}
