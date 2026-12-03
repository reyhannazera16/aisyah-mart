<?php

namespace App\Domain\Proofs;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\TransactionProof;
use RuntimeException;

/**
 * Membaca bukti transaksi dengan Claude (vision) + structured output JSON schema.
 * Angka yang tidak terbaca dikembalikan -1 dan teks yang tidak ada dikembalikan "" — tidak boleh ditebak.
 */
class ClaudeProofReader implements ProofReader
{
    public function available(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    public function name(): string
    {
        return 'Claude ('.config('proofs.model').')';
    }

    public function read(string $jpeg, array $context, int $pass = 1): array
    {
        $client = new Client(apiKey: config('services.anthropic.key'));
        try {
            $message = $client->beta->messages->create(
                model: config('proofs.model'),
                maxTokens: 16000,
                system: self::instructions(),
                messages: [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
                        ['type' => 'text', 'text' => "Nama bisnis pengguna: {$context['business']}\nTanggal hari ini: {$context['today']} (zona waktu Asia/Jakarta)\n\nBaca bukti transaksi pada gambar ini."],
                    ],
                ]],
                outputConfig: [
                    'effort' => config('proofs.effort'),
                    'format' => ['type' => 'json_schema', 'schema' => self::schema()],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException|PermissionDeniedException $e) {
            throw new ProofReaderException('Kunci API Claude tidak valid atau tidak punya akses. Periksa ANTHROPIC_API_KEY.', retryable: false, previous: $e);
        } catch (RateLimitException|APIConnectionException $e) {
            throw new ProofReaderException('Layanan pembaca sedang sibuk/tidak terjangkau; akan dicoba lagi otomatis.', retryable: true, previous: $e);
        }

        if ($message->stopReason === 'refusal') {
            throw new ProofReaderException('Gambar ditolak oleh pembaca otomatis. Isi data bukti secara manual.', retryable: false);
        }
        if ($message->stopReason === 'max_tokens') {
            throw new ProofReaderException('Jawaban pembaca terpotong; akan dicoba lagi.', retryable: true);
        }
        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text; // blok teks terakhir = jawaban JSON final
            }
        }
        $data = $json !== null ? json_decode($json, true) : null;
        if (! is_array($data)) {
            throw new RuntimeException('Jawaban pembaca bukan JSON yang valid.');
        }

        return $data + ['model' => $message->model];
    }

    /** Instruksi baca bukti (dipakai juga oleh pembaca lain). */
    public static function instructions(): string
    {
        $types = collect(TransactionProof::TYPES)->map(fn ($l, $k) => "- {$k}: {$l}")->implode("\n");

        return <<<TXT
        Anda adalah pembaca dokumen keuangan untuk toko/usaha di Indonesia. Tugas Anda: membaca SATU gambar bukti transaksi
        (struk, nota, faktur, kuitansi, bukti transfer, QRIS/EDC, tagihan, slip gaji, surat jalan) dan menyalin datanya persis.

        Aturan ketelitian (paling penting):
        - Salin hanya yang benar-benar tertulis. Jangan menebak, menghitung ulang, atau melengkapi angka yang tidak terbaca.
          Angka yang tidak ada/tidak terbaca = -1. Teks yang tidak ada/tidak terbaca = "".
        - Format angka Indonesia: titik = pemisah ribuan, koma = desimal. "Rp 1.250.000" = 1250000; "12.500,50" = 12500.5.
          Hati-hati membedakan 0/O, 1/I/7, 5/S, 8/B, 6/G pada struk termal yang pudar.
        - total = jumlah akhir yang dibayar/ditagih (GRAND TOTAL/TOTAL BAYAR/Nominal transfer), bukan TUNAI/KEMBALIAN.
        - subtotal sebelum diskon & pajak; discount = total potongan (positif); tax = PPN/pajak (bila tertulis).
          PENTING: pada struk minimarket/retail, PPN yang tercetak biasanya SUDAH TERMASUK dalam harga (informasi DPP/PPN).
          Jangan pernah menambahkan PPN ke total sendiri — total selalu angka yang benar-benar dibayar/ditagih sesuai yang tertulis.
        - doc_date format YYYY-MM-DD. Tahun 2 digit (24) = 2024. Jika tanggal ambigu (03/04), pakai urutan hari/bulan (format Indonesia).
          Tanggal setelah "hari ini" hampir pasti salah baca — periksa ulang. doc_time HH:MM (24 jam) atau "".
        - reference = nomor nota/faktur/invoice/kuitansi atau nomor referensi/ID transaksi transfer/QRIS.
        - merchant = nama toko/supplier/biller yang menerbitkan dokumen; untuk bukti transfer isi nama pihak lawan
          (penerima bila uang keluar dari bisnis pengguna, pengirim bila uang masuk).
        - direction dari sudut pandang bisnis pengguna: "out" bila bisnis membayar/membeli (struk belanja, nota supplier, tagihan, gaji),
          "in" bila bisnis menerima uang (nota penjualan yang diterbitkan bisnis pengguna, transfer masuk), "unknown" bila tidak bisa dipastikan.
        - items: setiap baris barang/jasa (nama, qty, harga satuan, jumlah baris). Kosongkan bila tidak ada rincian. Maksimal 100 baris.
        - Jika gambar bukan bukti transaksi (selfie, pemandangan, dokumen non-keuangan), is_transaction_document=false dan doc_type="bukan_bukti".
        - confidence 0–100 per bagian: seberapa yakin Anda bahwa nilai yang disalin persis sama dengan yang tertulis.
          Turunkan bila buram, terpotong, terlipat, tulisan tangan, atau pudar. Jangan memberi 100 kecuali tulisannya jelas tanpa keraguan.
        - notes: jelaskan singkat (bahasa Indonesia) bagian yang meragukan, terpotong, atau dicoret. "" bila tidak ada.

        Jenis dokumen (doc_type):
        {$types}
        TXT;
    }

    /** JSON schema hasil baca (tanpa null: angka tidak terbaca = -1, teks kosong = ""). */
    public static function schema(): array
    {
        $num = ['type' => 'number'];
        $str = ['type' => 'string'];
        $conf = ['type' => 'integer', 'minimum' => 0, 'maximum' => 100];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['is_transaction_document', 'doc_type', 'direction', 'merchant', 'doc_date', 'doc_time', 'reference', 'currency',
                'subtotal', 'discount', 'tax', 'total', 'payment_method', 'items', 'legibility', 'confidence', 'notes'],
            'properties' => [
                'is_transaction_document' => ['type' => 'boolean'],
                'doc_type' => ['type' => 'string', 'enum' => array_keys(TransactionProof::TYPES)],
                'direction' => ['type' => 'string', 'enum' => ['in', 'out', 'unknown']],
                'merchant' => $str, 'doc_date' => $str, 'doc_time' => $str, 'reference' => $str, 'currency' => $str,
                'subtotal' => $num, 'discount' => $num, 'tax' => $num, 'total' => $num,
                'payment_method' => ['type' => 'string', 'enum' => ['tunai', 'transfer', 'qris', 'debit', 'kartu_kredit', 'ewallet', 'tempo', 'lainnya', 'tidak_tertulis']],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object', 'additionalProperties' => false, 'required' => ['name', 'qty', 'unit_price', 'amount'],
                        'properties' => ['name' => $str, 'qty' => $num, 'unit_price' => $num, 'amount' => $num],
                    ],
                ],
                'legibility' => ['type' => 'string', 'enum' => ['jelas', 'sebagian', 'buruk']],
                'confidence' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['overall', 'total', 'date', 'merchant', 'reference', 'items'],
                    'properties' => ['overall' => $conf, 'total' => $conf, 'date' => $conf, 'merchant' => $conf, 'reference' => $conf, 'items' => $conf],
                ],
                'notes' => $str,
            ],
        ];
    }
}
