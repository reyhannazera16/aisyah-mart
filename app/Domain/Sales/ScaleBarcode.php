<?php

namespace App\Domain\Sales;

use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;

/**
 * Barcode timbangan digital (EAN-13 berawalan 20–29): [prefix 2 digit][PLU n digit][nilai 5 digit][check digit].
 * Nilai = berat dalam gram (mode "weight") atau harga total dalam rupiah (mode "price").
 * PLU dicocokkan dengan SKU atau barcode produk (diisi tanpa nol di depan maupun dengan).
 */
class ScaleBarcode
{
    /** @return array{plu: string, mode: string, value: string}|null */
    public static function parse(string $code): ?array
    {
        $b = CurrentBusiness::get();
        if (! $b || ! $b->setting('scale_barcode_enabled', false) || ! preg_match('/^\d{13}$/', $code)) {
            return null;
        }
        $prefixes = array_filter(array_map('trim', explode(',', (string) $b->setting('scale_barcode_prefix', '20'))));
        if (! in_array(substr($code, 0, 2), $prefixes, true)) {
            return null;
        }
        $pluLen = max(4, min(6, (int) $b->setting('scale_barcode_plu_length', 5)));
        $plu = substr($code, 2, $pluLen);
        $raw = substr($code, 2 + $pluLen, 10 - $pluLen);
        $mode = $b->setting('scale_barcode_mode', 'weight') === 'price' ? 'price' : 'weight';

        return ['plu' => $plu, 'mode' => $mode, 'value' => $mode === 'weight' ? Dec::div($raw, 1000, 3) : Dec::round($raw, 0)];
    }

    /** Variasi PLU untuk dicari: "00123" dan "123". */
    public static function pluCandidates(string $plu): array
    {
        return array_values(array_unique([$plu, ltrim($plu, '0') ?: '0']));
    }
}
