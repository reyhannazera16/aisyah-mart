<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\TwoFactor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    public function create(Request $request): Response
    {
        return Inertia::render('auth/login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $user = $request->validateCredentials();

        if ($user->hasTwoFactorEnabled()) {
            $request->session()->put('login.2fa', [
                'id' => $user->id,
                'remember' => $request->boolean('remember'),
                'expires' => now()->addMinutes(5)->timestamp,
            ]);

            return redirect()->route('two-factor.challenge');
        }

        return $this->completeLogin($request, $user, $request->boolean('remember'));
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has('login.2fa')) {
            return redirect()->route('login');
        }

        return Inertia::render('auth/two-factor-challenge');
    }

    public function verifyChallenge(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['nullable', 'string', 'max:20'], 'recovery_code' => ['nullable', 'string', 'max:40']]);

        $pending = $request->session()->get('login.2fa');
        if (! $pending || $pending['expires'] < now()->timestamp) {
            $request->session()->forget('login.2fa');

            return redirect()->route('login')->withErrors(['email' => 'Sesi verifikasi habis. Silakan login ulang.']);
        }

        $key = '2fa|'.$pending['id'].'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Terlalu banyak percobaan. Tunggu sebentar.']);
        }

        $user = User::withoutGlobalScopes()->findOrFail($pending['id']);
        $ok = $request->filled('recovery_code')
            ? TwoFactor::useRecoveryCode($user, $request->string('recovery_code'))
            : TwoFactor::verify($user->two_factor_secret, (string) $request->string('code'));

        if (! $ok) {
            RateLimiter::hit($key, 60);
            AuditLogger::log('login_2fa_failed', $user, 'Kode 2FA salah', userId: $user->id, businessId: $user->business_id);
            throw ValidationException::withMessages(['code' => 'Kode verifikasi salah.']);
        }

        RateLimiter::clear($key);
        $request->session()->forget('login.2fa');

        return $this->completeLogin($request, $user, (bool) $pending['remember']);
    }

    private function completeLogin(Request $request, User $user, bool $remember): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip(), 'failed_login_count' => 0, 'locked_until' => null])->saveQuietly();
        AuditLogger::log('login', $user, 'Login berhasil');

        // kasir langsung ke layar kasir, back office ke dashboard
        return redirect()->intended($user->homeUrl());
    }

    public function destroy(Request $request): RedirectResponse
    {
        if ($request->user()) {
            AuditLogger::log('logout', $request->user(), 'Logout');
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
