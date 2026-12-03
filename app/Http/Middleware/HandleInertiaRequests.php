<?php

namespace App\Http\Middleware;

use App\Models\SidebarConfig;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Data yang dibagikan ke semua halaman. Daftar permission HANYA dipakai frontend untuk
     * menyembunyikan menu/tombol — otorisasi sebenarnya tetap di backend.
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return array_merge(parent::share($request), [
            'name' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at,
                    'two_factor' => $user->hasTwoFactorEnabled(),
                    'roles' => $user->roles()->pluck('label'),
                    'area' => $user->area(),
                    'home' => $user->homeUrl(),
                    'sidebar' => SidebarConfig::resolveFor($user),
                ] : null,
                'permissions' => $user ? ($user->isSuperAdmin() ? ['*'] : $user->permissionNames()) : [],
            ],
            'business' => $user?->business ? ['name' => $user->business->name, 'costing_method' => $user->business->costing_method] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ]);
    }
}
