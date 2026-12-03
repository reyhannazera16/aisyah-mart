<?php

namespace App\Domain\Realtime;

use App\Domain\Support\CurrentBusiness;
use App\Models\RealtimeEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Pencatat perubahan untuk layar lain (web, kasir desktop, kasir Android) yang membaca /realtime berkala.
 * Dicatat di dalam transaksi database yang sama — bila transaksi batal, kejadiannya ikut batal.
 */
final class Realtime
{
    public static function emit(string $type, ?Model $subject = null, array $payload = []): void
    {
        // impor/seed lewat terminal tidak perlu memberi tahu layar
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }
        $bid = CurrentBusiness::id() ?? $subject?->getAttribute('business_id');
        if (! $bid) {
            return;
        }
        RealtimeEvent::create([
            'business_id' => $bid, 'type' => $type, 'subject_id' => $subject?->getKey(), 'actor_id' => Auth::id(),
            'payload' => $payload + ['device' => self::device(), 'by' => Auth::user()?->name],
        ]);
        // jejak lama tidak diperlukan (layar hanya membaca kejadian beberapa detik terakhir)
        if (random_int(1, 300) === 1) {
            RealtimeEvent::withoutGlobalScopes()->where('created_at', '<', now()->subDay())->delete();
        }
    }

    /** Asal transaksi: aplikasi Android, aplikasi desktop, atau browser. */
    public static function device(): ?string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }
        $ua = (string) request()->userAgent();

        return match (true) {
            str_contains($ua, 'AisyahMartAndroid') => 'android',
            str_contains($ua, 'Electron') => 'desktop',
            default => 'web',
        };
    }
}
