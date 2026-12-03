<?php

namespace App\Http\Controllers;

use App\Models\RealtimeEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Perubahan terbaru untuk layar yang sedang terbuka (dibaca tiap ±3 detik).
 * Tanpa ?after → hanya mengembalikan posisi terakhir. Kasir biasa hanya menerima kejadian miliknya
 * (transaksi di perangkat lain dengan akun yang sama) dan perubahan stok; pengawas/keuangan menerima semua.
 */
class RealtimeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $after = $request->query('after');
        $last = (int) RealtimeEvent::max('id');
        if (! is_numeric($after)) {
            return response()->json(['cursor' => $last, 'events' => []]);
        }
        $user = $request->user();
        $all = $user->canAny(['finance.view', 'sale.pos_monitor', 'report.view']);
        $events = RealtimeEvent::where('id', '>', (int) $after)
            ->when(! $all, fn ($q) => $q->where(fn ($w) => $w->where('actor_id', $user->id)->orWhere('type', 'stock.changed')))
            ->orderBy('id')->limit(200)->get(['id', 'type', 'subject_id', 'payload', 'actor_id', 'created_at']);

        return response()->json([
            'cursor' => max($last, (int) $after),
            'events' => $events->map(fn ($e) => ['id' => $e->id, 'type' => $e->type, 'subject_id' => $e->subject_id, 'payload' => $e->payload, 'mine' => $e->actor_id === $user->id, 'at' => $e->created_at]),
        ]);
    }
}
