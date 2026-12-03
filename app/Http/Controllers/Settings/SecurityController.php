<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\TwoFactor;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Keamanan akun pribadi: 2FA TOTP, daftar sesi/perangkat, logout semua perangkat.
 */
class SecurityController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $pendingSecret = $request->session()->get('2fa.setup_secret');

        $sessions = DB::table('sessions')->where('user_id', $user->id)->orderByDesc('last_activity')->get()
            ->map(fn ($s) => [
                'id' => $s->id === $request->session()->getId() ? 'current' : substr(hash('sha256', $s->id), 0, 16),
                'ip_address' => $s->ip_address,
                'user_agent' => $s->user_agent,
                'last_activity' => Carbon::createFromTimestamp($s->last_activity)->toIso8601String(),
                'is_current' => $s->id === $request->session()->getId(),
            ]);

        return Inertia::render('settings/security', [
            'two_factor' => [
                'enabled' => $user->hasTwoFactorEnabled(),
                'setup_qr' => $pendingSecret ? TwoFactor::qrSvg($user, $pendingSecret) : null,
                'setup_secret' => $pendingSecret,
                'recovery_codes' => $request->session()->get('2fa.recovery_codes'),
            ],
            'sessions' => $sessions,
        ]);
    }

    public function startTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']], ['password.current_password' => 'Password salah.']);
        $request->session()->put('2fa.setup_secret', TwoFactor::generateSecret());

        return back();
    }

    public function confirmTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'digits:6']], ['code.digits' => 'Kode terdiri dari 6 angka.']);
        $secret = $request->session()->get('2fa.setup_secret');
        if (! $secret || ! TwoFactor::verify($secret, $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'Kode tidak cocok. Pastikan jam di HP Anda akurat.']);
        }

        $codes = TwoFactor::makeRecoveryCodes();
        $request->user()->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $codes,
        ])->saveQuietly();
        $request->session()->forget('2fa.setup_secret');
        $request->session()->flash('2fa.recovery_codes', $codes);
        AuditLogger::log('2fa_enabled', $request->user(), 'Verifikasi 2 langkah diaktifkan');

        return back()->with('success', 'Verifikasi 2 langkah aktif. Simpan kode pemulihan di tempat aman.');
    }

    public function disableTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']], ['password.current_password' => 'Password salah.']);
        $request->user()->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->saveQuietly();
        AuditLogger::log('2fa_disabled', $request->user(), 'Verifikasi 2 langkah dimatikan');

        return back()->with('success', 'Verifikasi 2 langkah dimatikan.');
    }

    public function logoutOtherDevices(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']], ['password.current_password' => 'Password salah.']);
        Auth::logoutOtherDevices($request->input('password'));
        DB::table('sessions')->where('user_id', $request->user()->id)->where('id', '!=', $request->session()->getId())->delete();
        $request->user()->tokens()->delete();
        AuditLogger::log('sessions_revoked', $request->user(), 'Logout dari semua perangkat lain');

        return back()->with('success', 'Semua perangkat lain telah dikeluarkan.');
    }
}
