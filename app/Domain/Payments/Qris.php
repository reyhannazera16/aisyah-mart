<?php

namespace App\Domain\Payments;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;

/**
 * QRIS (standar EMVCo MPM, Bank Indonesia).
 *
 * Toko mengunggah QRIS statis miliknya sekali. Saat transaksi, isinya diubah menjadi QRIS dinamis
 * dengan nominal tagihan: tag 01 "11" → "12", tag 54 (nominal) disisipkan, lalu CRC16 (tag 63) dihitung ulang.
 * Pembeli tinggal memindai — nominal sudah terisi dan tidak bisa diubah.
 * Catatan: konfirmasi uang masuk tetap dilihat kasir di aplikasi bank/merchant (QRIS statis tidak memberi notifikasi ke sistem).
 */
final class Qris
{
    /** Uraikan TLV tingkat atas: [[tag, nilai], ...] sesuai urutan. */
    public static function parse(string $payload): array
    {
        $payload = trim($payload);
        $out = [];
        $i = 0;
        $len = strlen($payload);
        while ($i < $len) {
            if ($i + 4 > $len) {
                throw new InvalidArgumentException('Isi QRIS terpotong.');
            }
            $tag = substr($payload, $i, 2);
            $l = substr($payload, $i + 2, 2);
            if (! ctype_digit($tag) || ! ctype_digit($l) || $i + 4 + (int) $l > $len) {
                throw new InvalidArgumentException('Format QRIS tidak dikenali.');
            }
            $out[] = [$tag, substr($payload, $i + 4, (int) $l)];
            $i += 4 + (int) $l;
        }

        return $out;
    }

    /**
     * Periksa bahwa ini QRIS yang sah. Mengembalikan info pedagang.
     *
     * @return array{merchant: string, city: ?string, nmid: ?string, dynamic: bool}
     */
    public static function inspect(string $payload): array
    {
        $payload = trim($payload);
        $tags = self::parse($payload);
        $map = [];
        foreach ($tags as [$t, $v]) {
            $map[$t] = $v;
        }
        if (($map['00'] ?? null) !== '01') {
            throw new InvalidArgumentException('Ini bukan kode QRIS (format pembayaran tidak dikenal).');
        }
        if (! isset($map['63']) || strlen($map['63']) !== 4 || ! str_ends_with(substr($payload, 0, -4), '6304')) {
            throw new InvalidArgumentException('Kode pemeriksa QRIS (CRC) tidak ditemukan.');
        }
        if (strtoupper($map['63']) !== self::crc16(substr($payload, 0, -4))) {
            throw new InvalidArgumentException('QRIS rusak atau salah baca (CRC tidak cocok). Coba foto/scan ulang gambar QRIS.');
        }
        $isQris = false;
        $nmid = null;
        foreach ($tags as [$t, $v]) {
            if ((int) $t >= 26 && (int) $t <= 51) {
                if (str_contains($v, 'ID.CO.QRIS') || str_contains($v, 'QRIS')) {
                    $isQris = true;
                }
                foreach (self::parse($v) as [$st, $sv]) {
                    if ($st === '02' && str_starts_with($sv, 'ID')) {
                        $nmid = $sv;
                    }
                }
            }
        }
        if (! $isQris) {
            throw new InvalidArgumentException('Kode ini bukan QRIS Indonesia.');
        }
        if (($map['53'] ?? null) !== '360') {
            throw new InvalidArgumentException('Mata uang QRIS bukan Rupiah.');
        }

        return ['merchant' => $map['59'] ?? 'Merchant', 'city' => $map['60'] ?? null, 'nmid' => $nmid, 'dynamic' => ($map['01'] ?? '') === '12'];
    }

    /** QRIS dengan nominal tertentu (rupiah, tanpa desimal). */
    public static function withAmount(string $payload, int|string $amount): string
    {
        $amount = (string) (int) round((float) $amount);
        if ((int) $amount <= 0) {
            throw new InvalidArgumentException('Nominal QRIS harus lebih dari 0.');
        }
        $tags = array_values(array_filter(self::parse(trim($payload)), fn ($t) => ! in_array($t[0], ['54', '63'], true)));
        $out = '';
        $inserted = false;
        foreach ($tags as [$t, $v]) {
            if ($t === '01') {
                $v = '12'; // QR dinamis: sekali pakai dengan nominal
            }
            if (! $inserted && (int) $t > 54) {
                $out .= self::tlv('54', $amount);
                $inserted = true;
            }
            $out .= self::tlv($t, $v);
        }
        if (! $inserted) {
            $out .= self::tlv('54', $amount);
        }
        $out .= '6304';

        return $out.self::crc16($out);
    }

    public static function svg(string $payload, int $size = 320): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd));

        return preg_replace('/<\?xml.*?\?>\s*/', '', $writer->writeString($payload));
    }

    private static function tlv(string $tag, string $value): string
    {
        return $tag.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** CRC16-CCITT (poli 0x1021, awal 0xFFFF) — standar QRIS. */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
