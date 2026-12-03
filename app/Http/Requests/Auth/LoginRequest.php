<?php

namespace App\Http\Requests\Auth;

use App\Domain\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /** Kunci akun selama 15 menit setelah 10 kali gagal berturut-turut. */
    private const MAX_FAILED_BEFORE_LOCK = 10;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid. Contoh: nama@toko.com',
            'password.required' => 'Password wajib diisi.',
        ];
    }

    /**
     * Memvalidasi kredensial TANPA login. Login sesungguhnya dilakukan controller
     * (langsung, atau setelah kode 2FA benar).
     *
     * @throws ValidationException
     */
    public function validateCredentials(): User
    {
        $this->ensureIsNotRateLimited();

        $user = User::withoutGlobalScopes()->where('email', $this->string('email')->lower())->first();

        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            throw ValidationException::withMessages([
                'email' => 'Akun dikunci sementara karena terlalu banyak percobaan gagal. Coba lagi pukul '.$user->locked_until->timezone(config('app.timezone'))->format('H:i').'.',
            ]);
        }

        if (! $user || ! Hash::check($this->string('password'), $user->password)) {
            RateLimiter::hit($this->throttleKey(), 60);

            if ($user) {
                $user->failed_login_count++;
                if ($user->failed_login_count >= self::MAX_FAILED_BEFORE_LOCK) {
                    $user->locked_until = now()->addMinutes(15);
                    $user->failed_login_count = 0;
                }
                $user->saveQuietly();
            }

            AuditLogger::log('login_failed', $user, 'Percobaan login gagal untuk '.$this->string('email'), businessId: $user?->business_id);

            throw ValidationException::withMessages(['email' => 'Email atau password salah.']);
        }

        if (! $user->is_active) {
            AuditLogger::log('login_blocked', $user, 'Login ditolak: akun nonaktif', userId: $user->id, businessId: $user->business_id);
            throw ValidationException::withMessages(['email' => 'Akun Anda tidak aktif. Hubungi administrator.']);
        }

        RateLimiter::clear($this->throttleKey());

        return $user;
    }

    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => "Terlalu banyak percobaan login. Coba lagi dalam {$seconds} detik.",
        ]);
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
