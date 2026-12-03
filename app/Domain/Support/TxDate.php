<?php

namespace App\Domain\Support;

use Illuminate\Support\Carbon;

/**
 * Tanggal transaksi dari form (YYYY-MM-DD) diberi jam saat input, agar urutan kartu stok
 * pada hari yang sama tetap kronologis dan jam tidak tampil 00.00.
 */
final class TxDate
{
    public static function parse(string $value): Carbon
    {
        // waktu ber-zona (mis. ISO UTC dari perangkat kasir offline) dikonversi ke zona waktu aplikasi
        $date = Carbon::parse($value)->setTimezone(config('app.timezone'));

        return strlen(trim($value)) <= 10 ? $date->setTimeFrom(now()) : $date;
    }
}
