<?php

namespace App\Domain\Sales;

use App\Models\Business;
use App\Models\Sale;

/**
 * Struk dalam bentuk baris teks (untuk printer thermal yang dicetak langsung dari browser lewat USB).
 * Isinya sama dengan struk HTML: kepala toko, detail transaksi, barang, total, pembayaran, kaki struk.
 * Setiap baris: ['t' => teks, 'b' => tebal, 'a' => L|C|R, 'big' => huruf besar].
 */
final class ReceiptText
{
    public static function lines(Sale $sale, Business $business, int $width = 32, bool $reprint = false): array
    {
        $sale->loadMissing(['items.product:id,name', 'items.unit:id,code', 'payments.method:id,name,type', 'customer', 'creator:id,name', 'receipt']);
        $s = fn (string $k, $d = null) => $business->setting($k, config("business_defaults.{$k}", $d));
        $fmt = fn ($v) => number_format((float) $v, 0, ',', '.');
        $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ',');
        $out = [];
        // closure biasa (bukan fn) agar $out diubah lewat referensi
        $line = function (string $t, bool $b = false, string $a = 'L', bool $big = false) use (&$out) {
            $out[] = ['t' => $t, 'b' => $b, 'a' => $a, 'big' => $big];
        };
        $pair = function (string $l, string $r, bool $b = false) use (&$out, $width) {
            $space = max(1, $width - mb_strlen($l) - mb_strlen($r));
            if (mb_strlen($l) + mb_strlen($r) + 1 > $width) {
                $out[] = ['t' => $l, 'b' => $b, 'a' => 'L', 'big' => false];
                $out[] = ['t' => $r, 'b' => $b, 'a' => 'R', 'big' => false];

                return;
            }
            $out[] = ['t' => $l.str_repeat(' ', $space).$r, 'b' => $b, 'a' => 'L', 'big' => false];
        };
        $rule = function () use (&$out, $width) {
            $out[] = ['t' => str_repeat('-', $width), 'b' => false, 'a' => 'L', 'big' => false];
        };

        // huruf besar = dua kali lebar, jadi nama toko dibungkus di setengah lebar kertas
        foreach (self::wrap($business->name, intdiv($width, 2)) as $w) {
            $line($w, true, 'C', true);
        }
        foreach (array_filter([$business->address, $business->phone ? "Telp {$business->phone}" : null, $s('receipt_header')]) as $h) {
            foreach (self::wrap((string) $h, $width) as $w) {
                $line($w, false, 'C');
            }
        }
        $rule();
        $pair('No', $sale->number);
        if ($sale->receipt) {
            $pair('Resi', $sale->receipt->number);
        }
        $pair('Tgl', $sale->date->timezone(config('app.timezone'))->format('d/m/Y H:i'));
        $pair('Kasir', (string) $sale->creator?->name);
        $pair('Plgn', $sale->customer?->name ?? 'Umum');
        $rule();
        foreach ($sale->items as $item) {
            foreach (self::wrap($item->product->name, $width) as $w) {
                $line($w);
            }
            $pair(' '.$qty($item->qty).' '.$item->unit->code.' x '.$fmt($item->unit_price), $fmt($item->qty * $item->unit_price));
            if ($item->discount > 0 || $item->promo_discount > 0) {
                $pair(' Diskon'.($item->promo_discount > 0 ? ' promo' : ''), '-'.$fmt($item->discount + $item->promo_discount));
            }
        }
        $rule();
        $pair('Subtotal', $fmt($sale->gross_amount - $sale->line_discount));
        if ($sale->discount_amount - $sale->points_value > 0) {
            $pair('Diskon', '-'.$fmt($sale->discount_amount - $sale->points_value));
        }
        if ($sale->points_value > 0) {
            $pair("Poin ({$sale->points_redeemed})", '-'.$fmt($sale->points_value));
        }
        if ($sale->tax_amount > 0) {
            $pair('PPN'.($sale->price_includes_tax ? ' (termasuk)' : ''), $fmt($sale->tax_amount));
        }
        if ((float) $sale->rounding != 0.0) {
            $pair('Pembulatan', $fmt($sale->rounding));
        }
        $pair('TOTAL', $fmt($sale->total), true);
        foreach ($sale->payments->where('kind', 'sale') as $p) {
            $pair($p->method->name, $fmt($p->amount + ($p->method->type === 'cash' ? $sale->change_amount : 0)));
        }
        if ($sale->change_amount > 0) {
            $pair('Kembali', $fmt($sale->change_amount), true);
        }
        if ($sale->balance_due > 0) {
            $pair('Sisa tagihan', $fmt($sale->balance_due), true);
        }
        $rule();
        if ($sale->customer && ($sale->points_earned > 0 || $sale->points_redeemed > 0)) {
            $line("Poin didapat: {$sale->points_earned} · Sisa poin: {$sale->customer->points}", false, 'C');
        }
        if ($reprint) {
            $line('*** CETAK ULANG ***', true, 'C');
        }
        if ($sale->status === 'void') {
            $line('*** DIBATALKAN ***', true, 'C');
        }
        foreach (self::wrap((string) $s('receipt_footer', ''), $width) as $w) {
            $line($w, false, 'C');
        }

        return $out;
    }

    private static function wrap(string $text, int $width): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        return $text === '' ? [] : explode("\n", wordwrap($text, $width, "\n", true));
    }
}
