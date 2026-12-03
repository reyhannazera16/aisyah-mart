<?php

namespace App\Domain\Proofs;

use App\Models\TransactionProof;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Membaca bukti transaksi lewat Groq (API kompatibel OpenAI).
 *
 * Pembacaan 1: model vision (default qwen/qwen3.8-27b) membaca gambar langsung menjadi JSON.
 * Pembacaan 2 (independen): model vision menyalin teks nota apa adanya, lalu model teks (default openai/gpt-oss-120b)
 * mengekstrak data dari salinan itu. Karena jalurnya berbeda, salah baca pada salah satu jalur akan terlihat
 * sebagai perbedaan saat dicocokkan di ProofService.
 */
class GroqProofReader implements ProofReader
{
    /** Token terpakai per model pada pembacaan terakhir (disimpan di raw untuk audit & pantauan biaya). */
    private array $usage = [];

    public function available(): bool
    {
        return filled(config('services.groq.key'));
    }

    public function name(): string
    {
        return 'Groq ('.config('proofs.groq.vision_model').' + '.config('proofs.groq.text_model').')';
    }

    public function read(string $jpeg, array $context, int $pass = 1): array
    {
        $this->usage = [];
        $image = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($jpeg)]];
        $intro = "Nama bisnis pengguna: {$context['business']}\nTanggal hari ini: {$context['today']} (zona waktu Asia/Jakarta)";
        $format = "\n\nBalas HANYA satu objek JSON dengan kunci persis seperti skema berikut (tanpa teks lain):\n".json_encode(self::example(), JSON_UNESCAPED_UNICODE);

        if ($pass === 1) {
            $data = $this->json(config('proofs.groq.vision_model'), [
                ['role' => 'system', 'content' => ClaudeProofReader::instructions().$format],
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => $intro."\n\nBaca bukti transaksi pada gambar ini."], $image]],
            ]);

            return self::normalize($data) + ['model' => 'groq:'.config('proofs.groq.vision_model'), 'usage' => $this->usage];
        }

        // Pembacaan 2: transkripsi verbatim (vision) → ekstraksi (model teks)
        $text = $this->chat(config('proofs.groq.vision_model'), [
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Salin SEMUA teks pada gambar ini persis seperti tertulis, baris per baris, termasuk angka, tanda titik/koma, dan nomor. '
                    .'Jangan merangkum, jangan menghitung, jangan menambahkan apa pun. Tulis [tidak terbaca] untuk bagian yang tidak bisa dibaca.'],
                $image,
            ]],
        ]);
        $data = $this->json(config('proofs.groq.text_model'), [
            ['role' => 'system', 'content' => ClaudeProofReader::instructions()."\n\nAnda menerima SALINAN TEKS dari gambar bukti (bukan gambarnya). Ekstrak datanya dari teks tersebut.".$format],
            ['role' => 'user', 'content' => $intro."\n\nSalinan teks bukti:\n-----\n".mb_substr($text, 0, 20000)."\n-----"],
        ]);

        return self::normalize($data) + ['model' => 'groq:'.config('proofs.groq.text_model'), 'transcript' => mb_substr($text, 0, 5000), 'usage' => $this->usage];
    }

    /** Panggil chat completions; kembalikan teks jawaban. */
    private function chat(string $model, array $messages, bool $json = false): string
    {
        $body = ['model' => $model, 'messages' => $messages, 'temperature' => 0];
        if ($json) {
            $body['response_format'] = ['type' => 'json_object'];
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                $res = Http::withToken((string) config('services.groq.key'))->acceptJson()->timeout(config('proofs.groq.timeout'))
                    ->post(rtrim(config('proofs.groq.base_url'), '/').'/chat/completions', $body);
            } catch (ConnectionException $e) {
                throw new ProofReaderException('Layanan Groq tidak terjangkau; akan dicoba lagi otomatis.', retryable: true, previous: $e);
            }
            // Batas token per menit (paket gratis): tunggu sesuai petunjuk server lalu coba lagi, maksimal 3 kali.
            $wait = $res->status() === 429 ? $this->retryAfter($res) : null;
            // proses latar (queue/scheduler) boleh menunggu reset batas per menit; permintaan dari browser maksimal 20 detik
            $maxWait = app()->runningInConsole() ? 65 : 20;
            if ($wait === null || $wait > $maxWait || $attempt >= 3) {
                break;
            }
            sleep(max(1, (int) ceil($wait)));
        }
        $this->guard($res, $model);
        $this->usage[$model] = ($this->usage[$model] ?? 0) + (int) $res->json('usage.total_tokens', 0);

        return (string) ($res->json('choices.0.message.content') ?? '');
    }

    private function json(string $model, array $messages): array
    {
        $raw = $this->chat($model, $messages, true);
        $data = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);
        if (! is_array($data)) {
            throw new RuntimeException('Jawaban pembaca bukan JSON yang valid.');
        }

        return $data;
    }

    /** Detik tunggu dari header retry-after / x-ratelimit-reset-tokens (mis. "577ms", "2m52.8s"). */
    private function retryAfter(Response $res): ?float
    {
        $h = $res->header('retry-after') ?: $res->header('x-ratelimit-reset-tokens');
        if ($h === '' || $h === null) {
            return 5.0;
        }
        if (is_numeric($h)) {
            return (float) $h;
        }
        preg_match('/(?:(\d+)m)?(?:([\d.]+)s)?(?:([\d.]+)ms)?/', $h, $m);

        return (float) ($m[1] ?? 0) * 60 + (float) ($m[2] ?? 0) + (float) ($m[3] ?? 0) / 1000;
    }

    private function guard(Response $res, string $model): void
    {
        if ($res->successful()) {
            return;
        }
        $msg = (string) ($res->json('error.message') ?? $res->body());
        throw match (true) {
            in_array($res->status(), [401, 403], true) => new ProofReaderException('Kunci API Groq tidak valid atau tidak punya akses. Periksa GROQ_API_KEY.', retryable: false),
            $res->status() === 429 => new ProofReaderException("Batas pemakaian Groq ({$model}) tercapai; akan dicoba lagi otomatis.", retryable: true),
            $res->status() >= 500 => new ProofReaderException("Layanan Groq ({$model}) sedang bermasalah; akan dicoba lagi otomatis.", retryable: true),
            $res->status() === 413 => new ProofReaderException('Gambar terlalu besar untuk layanan pembaca.', retryable: false),
            default => new ProofReaderException('Pembaca Groq menolak permintaan: '.mb_substr($msg, 0, 200), retryable: false),
        };
    }

    /** Contoh bentuk jawaban (diberikan ke model sebagai format). */
    private static function example(): array
    {
        return [
            'is_transaction_document' => true, 'doc_type' => 'struk_belanja', 'direction' => 'out', 'merchant' => 'Nama toko', 'doc_date' => 'YYYY-MM-DD', 'doc_time' => 'HH:MM',
            'reference' => 'nomor nota', 'currency' => 'IDR', 'subtotal' => -1, 'discount' => -1, 'tax' => -1, 'total' => 0,
            'payment_method' => 'tunai|transfer|qris|debit|kartu_kredit|ewallet|tempo|lainnya|tidak_tertulis',
            'items' => [['name' => 'nama barang', 'qty' => 1, 'unit_price' => 0, 'amount' => 0]],
            'legibility' => 'jelas|sebagian|buruk',
            'confidence' => ['overall' => 0, 'total' => 0, 'date' => 0, 'merchant' => 0, 'reference' => 0, 'items' => 0],
            'notes' => '',
        ];
    }

    /**
     * Paksa jawaban model ke skema baku (sama dengan ClaudeProofReader::schema()):
     * kunci yang hilang/aneh menjadi "tidak terbaca" (−1 / "") dan keyakinan 0, sehingga pemeriksaan menandainya.
     */
    public static function normalize(array $d): array
    {
        $num = fn ($v) => is_numeric($v) ? (float) $v : (is_string($v) && preg_match('/^-?[\d.,]+$/', trim($v)) ? (float) str_replace(['.', ','], ['', '.'], trim($v)) : -1.0);
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $enum = fn ($v, array $allowed, string $default) => in_array($v, $allowed, true) ? $v : $default;
        $conf = is_array($d['confidence'] ?? null) ? $d['confidence'] : [];
        $c = fn ($k) => max(0, min(100, (int) ($conf[$k] ?? 0)));

        return [
            'is_transaction_document' => (bool) ($d['is_transaction_document'] ?? true),
            'doc_type' => $enum($d['doc_type'] ?? null, array_keys(TransactionProof::TYPES), 'lainnya'),
            'direction' => $enum($d['direction'] ?? null, ['in', 'out', 'unknown'], 'unknown'),
            'merchant' => $str($d['merchant'] ?? ''), 'doc_date' => $str($d['doc_date'] ?? ''), 'doc_time' => $str($d['doc_time'] ?? ''),
            'reference' => $str($d['reference'] ?? ''), 'currency' => $str($d['currency'] ?? '') ?: 'IDR',
            'subtotal' => $num($d['subtotal'] ?? -1), 'discount' => $num($d['discount'] ?? -1), 'tax' => $num($d['tax'] ?? -1), 'total' => $num($d['total'] ?? -1),
            'payment_method' => $enum($d['payment_method'] ?? null, ['tunai', 'transfer', 'qris', 'debit', 'kartu_kredit', 'ewallet', 'tempo', 'lainnya', 'tidak_tertulis'], 'tidak_tertulis'),
            'items' => array_values(array_map(fn ($i) => [
                'name' => $str($i['name'] ?? ''), 'qty' => $num($i['qty'] ?? -1), 'unit_price' => $num($i['unit_price'] ?? -1), 'amount' => $num($i['amount'] ?? -1),
            ], array_filter(is_array($d['items'] ?? null) ? array_slice($d['items'], 0, 100) : [], 'is_array'))),
            'legibility' => $enum($d['legibility'] ?? null, ['jelas', 'sebagian', 'buruk'], 'sebagian'),
            'confidence' => ['overall' => $c('overall'), 'total' => $c('total'), 'date' => $c('date'), 'merchant' => $c('merchant'), 'reference' => $c('reference'), 'items' => $c('items')],
            'notes' => $str($d['notes'] ?? ''),
        ];
    }
}
