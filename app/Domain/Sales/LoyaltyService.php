<?php

namespace App\Domain\Sales;

use App\Domain\Inventory\InventoryException;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Customer;
use App\Models\LoyaltyPoint;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;

/**
 * Poin member: pelanggan terdaftar mendapat poin dari belanja (kelipatan nominal tertentu) dan bisa
 * memakainya sebagai potongan belanja di kasir. Nilai poin yang dipakai dicatat sebagai diskon transaksi,
 * jadi laba rugi tetap benar. Pengaturan: Pengaturan → Penjualan (loyalty_*).
 */
class LoyaltyService
{
    public static function enabled(): bool
    {
        return (bool) CurrentBusiness::get()?->setting('loyalty_enabled', false);
    }

    public static function config(): array
    {
        $b = CurrentBusiness::get();

        return [
            'enabled' => self::enabled(),
            'earn_per' => (string) max(1, (float) $b->setting('loyalty_earn_per', 10000)),   // belanja Rp sekian = 1 poin
            'point_value' => (string) max(0, (float) $b->setting('loyalty_point_value', 100)), // 1 poin = Rp sekian saat dipakai
            'min_redeem' => (int) $b->setting('loyalty_min_redeem', 0),
        ];
    }

    /** Nilai rupiah dari poin yang akan dipakai; memvalidasi saldo & aturan minimum. */
    public function valueFor(?Customer $customer, int $points): string
    {
        if ($points <= 0) {
            return '0';
        }
        $c = self::config();
        if (! $c['enabled']) {
            throw new InventoryException('Program poin member belum diaktifkan.');
        }
        if (! $customer) {
            throw new InventoryException('Pilih pelanggan (member) untuk memakai poin.');
        }
        if ($points > (int) $customer->points) {
            throw new InventoryException("Poin {$customer->name} hanya {$customer->points}.");
        }
        if ($c['min_redeem'] > 0 && $points < $c['min_redeem']) {
            throw new InventoryException("Minimal pemakaian {$c['min_redeem']} poin.");
        }

        return Dec::mul($points, $c['point_value'], 2);
    }

    /** Dipanggil SaleService setelah faktur tersimpan (di dalam transaksi DB). */
    public function applySale(Sale $sale, int $redeemed, string $redeemValue): void
    {
        if (! $sale->customer_id || (! self::enabled() && $redeemed === 0)) {
            return;
        }
        $customer = Customer::whereKey($sale->customer_id)->lockForUpdate()->first();
        if ($redeemed > 0) {
            if ($redeemed > (int) $customer->points) {
                throw new InventoryException("Poin {$customer->name} tidak cukup.");
            }
            $this->move($customer, $sale, 'redeem', -$redeemed, "Dipakai di {$sale->number}");
        }
        $earned = self::enabled() ? (int) floor((float) Dec::div($sale->total, self::config()['earn_per'], 4)) : 0;
        if ($earned > 0) {
            $this->move($customer, $sale, 'earn', $earned, "Belanja {$sale->number}");
        }
        $sale->forceFill(['points_earned' => $earned, 'points_redeemed' => $redeemed, 'points_value' => $redeemValue])->saveQuietly();
    }

    /** Pembatalan faktur: poin yang didapat ditarik, poin yang dipakai dikembalikan. */
    public function reverseSale(Sale $sale): void
    {
        if (! $sale->customer_id || ($sale->points_earned === 0 && $sale->points_redeemed === 0)) {
            return;
        }
        $customer = Customer::whereKey($sale->customer_id)->lockForUpdate()->first();
        $delta = $sale->points_redeemed - $sale->points_earned;
        if ($delta !== 0) {
            $this->move($customer, $sale, 'reverse', $delta, "Batal {$sale->number}");
        }
    }

    public function adjust(Customer $customer, int $points, string $note): void
    {
        $customer = Customer::whereKey($customer->id)->lockForUpdate()->first();
        $this->move($customer, null, 'adjust', $points, $note);
    }

    private function move(Customer $customer, ?Sale $sale, string $type, int $points, string $note): void
    {
        $balance = (int) $customer->points + $points;
        $customer->forceFill(['points' => $balance])->saveQuietly();
        LoyaltyPoint::create(['customer_id' => $customer->id, 'sale_id' => $sale?->id, 'type' => $type, 'points' => $points, 'balance_after' => $balance,
            'note' => mb_substr($note, 0, 255), 'created_by' => Auth::id()]);
    }
}
