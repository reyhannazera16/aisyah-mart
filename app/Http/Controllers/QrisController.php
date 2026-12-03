<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Payments\Qris;
use App\Domain\Support\CurrentBusiness;
use App\Models\BusinessSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** QRIS toko: simpan isi QRIS statis (Pengaturan › QRIS) dan buat QRIS bernominal untuk kasir. */
class QrisController extends Controller
{
    public const KEY = 'qris_payload';

    public static function payload(): ?string
    {
        $v = CurrentBusiness::get()?->setting(self::KEY);

        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function info(): ?array
    {
        $p = self::payload();
        if (! $p) {
            return null;
        }
        try {
            return Qris::inspect($p);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('settings.manage');
        $payload = trim((string) $request->validate(['payload' => ['required', 'string', 'min:20', 'max:600']], ['payload.required' => 'Gambar QRIS belum terbaca.'])['payload']);
        try {
            $info = Qris::inspect($payload);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payload' => $e->getMessage()]);
        }
        if ($info['dynamic']) {
            throw ValidationException::withMessages(['payload' => 'Ini QRIS dinamis (sekali pakai dengan nominal). Unggah QRIS statis toko — yang dicetak/ditempel di meja kasir.']);
        }
        $bid = CurrentBusiness::id();
        BusinessSetting::updateOrCreate(['business_id' => $bid, 'key' => self::KEY], ['value' => $payload]);
        AuditLogger::log('updated', null, "QRIS toko diatur: {$info['merchant']}", null, ['merchant' => $info['merchant'], 'nmid' => $info['nmid']]);

        return back()->with('success', "QRIS {$info['merchant']} tersimpan. Kasir akan menampilkan QRIS dengan nominal tagihan otomatis.");
    }

    public function destroy(): RedirectResponse
    {
        Gate::authorize('settings.manage');
        BusinessSetting::where('business_id', CurrentBusiness::id())->where('key', self::KEY)->delete();
        AuditLogger::log('updated', null, 'QRIS toko dihapus');

        return back()->with('success', 'QRIS toko dihapus.');
    }

    /** Gambar contoh (Rp10.000) untuk halaman pengaturan. */
    public function preview(Request $request): HttpResponse
    {
        abort_unless($request->user()->canAny(['settings.view', 'sale.pos']), 403);
        $payload = self::payload() ?? abort(404);

        return response(Qris::svg(Qris::withAmount($payload, 10000), 320), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-store']);
    }

    /** QRIS bernominal untuk satu pembayaran (dipanggil layar kasir). */
    public function generate(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAny(['sale.pos', 'sale.create']), 403);
        $amount = (int) round((float) $request->validate(['amount' => ['required', 'numeric', 'min:1', 'max:999999999']])['amount']);
        $payload = self::payload();
        if (! $payload) {
            return response()->json(['configured' => false, 'error' => 'QRIS toko belum diatur. Admin: Pengaturan › QRIS.'], 404);
        }
        $info = Qris::inspect($payload);
        $dynamic = Qris::withAmount($payload, $amount);

        return response()->json(['configured' => true, 'amount' => $amount, 'payload' => $dynamic, 'svg' => Qris::svg($dynamic, 360), 'merchant' => $info['merchant'], 'nmid' => $info['nmid']]);
    }
}
