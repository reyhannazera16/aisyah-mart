<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, BelongsToBusiness, HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'phone', 'password', 'branch_id', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    private ?array $permissionCache = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function hasRole(string ...$names): bool
    {
        return $this->roles->pluck('name')->intersect($names)->isNotEmpty();
    }

    /**
     * Area kerja: "kasir" bila SEMUA perannya peran kasir (config rbac: area = kasir), selain itu "admin" (back office).
     * Pengguna back office yang juga boleh memakai kasir bisa berpindah mode di sidebar.
     */
    public function area(): string
    {
        if ($this->roles->isEmpty() || $this->isSuperAdmin()) {
            return 'admin';
        }

        // area diatur admin per peran (Admin → Pengaturan Sidebar)
        return $this->roles->every(fn ($r) => $r->area === 'kasir') ? 'kasir' : 'admin';
    }

    /** Halaman pertama setelah login. */
    public function homeUrl(): string
    {
        return $this->area() === 'kasir' && $this->hasPermission('sale.pos') ? '/pos' : '/dashboard';
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        if ($this->permissionCache === null) {
            $this->permissionCache = $this->roles()
                ->with('permissions:id,name')
                ->get()
                ->flatMap(fn (Role $r) => $r->permissions->pluck('name'))
                ->unique()
                ->values()
                ->all();
        }

        return $this->permissionCache;
    }

    public function hasPermission(string $permission): bool
    {
        return $this->isSuperAdmin() || in_array($permission, $this->permissionNames(), true);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }
}
