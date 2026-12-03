<?php

namespace App\Providers;

use App\Domain\Proofs\ClaudeProofReader;
use App\Domain\Proofs\GroqProofReader;
use App\Domain\Proofs\ProofReader;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Pembaca bukti transaksi: Groq bila GROQ_API_KEY terisi (atau PROOF_AI_PROVIDER=groq), selain itu Claude.
        $this->app->bind(ProofReader::class, function () {
            $provider = config('proofs.provider');
            if ($provider === 'groq' || ($provider === 'auto' && filled(config('services.groq.key')))) {
                return new GroqProofReader;
            }

            return new ClaudeProofReader;
        });
        //
    }

    public function boot(): void
    {
        // Cegah lazy-loading & mass assignment diam-diam saat development.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // RBAC: setiap ability berbentuk "modul.aksi" dicek ke permission role user.
        Gate::before(function (User $user, string $ability) {
            if (! $user->is_active) {
                return false;
            }
            if (str_contains($ability, '.')) {
                return $user->hasPermission($ability);
            }

            return null;
        });

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->letters()->mixedCase()->numbers()->uncompromised()
            : Password::min(8)->letters()->numbers());

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
