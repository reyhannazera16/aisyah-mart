<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mencegah transaksi ganda (klik dua kali, retry jaringan).
 * Klien mengirim header X-Idempotency-Key unik per aksi. Request kedua dengan key sama
 * tidak diproses ulang — diarahkan ke hasil request pertama.
 */
class Idempotent
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('X-Idempotency-Key');
        if (! $key || ! $request->user() || $request->isMethodSafe()) {
            return $next($request);
        }
        $key = substr($key, 0, 100);
        $hash = hash('sha256', $request->method().$request->path().json_encode($request->except(['_token'])));

        try {
            $id = DB::table('idempotency_keys')->insertGetId([
                'user_id' => $request->user()->id, 'key' => $key, 'route' => substr($request->path(), 0, 191),
                'request_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            $row = DB::table('idempotency_keys')->where(['user_id' => $request->user()->id, 'key' => $key])->first();
            if ($row && $row->request_hash !== $hash) {
                abort(422, 'Kunci idempotensi dipakai untuk permintaan berbeda.');
            }
            if ($row && $row->response_status && str_starts_with((string) $row->response_body, 'json:')) {
                return response()->json(json_decode(substr($row->response_body, 5), true), $row->response_status, ['X-Idempotent-Replay' => '1']);
            }
            if ($row && $row->response_status) {
                return $row->response_body
                    ? redirect($row->response_body)->with('success', 'Permintaan ini sudah diproses sebelumnya.')
                    : back()->with('success', 'Permintaan ini sudah diproses sebelumnya.');
            }

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => 'Permintaan yang sama sedang diproses. Tunggu sebentar.'], 409)
                : back()->with('error', 'Permintaan yang sama sedang diproses. Tunggu sebentar.');
        }

        $response = $next($request);

        $ok = $response->isRedirection() && ! $request->session()->has('errors') && ! $request->session()->has('error');
        if ($ok || $response->isSuccessful()) {
            $isJson = $response instanceof JsonResponse;
            DB::table('idempotency_keys')->where('id', $id)->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => $isJson ? 'json:'.$response->getContent() : ($response->isRedirection() ? $response->headers->get('Location') : null),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('idempotency_keys')->where('id', $id)->delete(); // gagal validasi → boleh dicoba lagi
        }

        return $response;
    }
}
