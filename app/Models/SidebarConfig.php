<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Tampilan sidebar per peran: menu back office yang disembunyikan & isi sidebar kasir. */
class SidebarConfig extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['hidden' => 'array', 'kasir' => 'array'];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Gabungan pengaturan untuk pengguna dengan beberapa peran:
     * menu disembunyikan hanya bila disembunyikan di SEMUA perannya; menu kasir digabung (urutan peran pertama).
     *
     * @return array{hidden: list<string>, kasir: list<string>|null}
     */
    public static function resolveFor(User $user): array
    {
        $roleIds = $user->roles->pluck('id');
        if ($roleIds->isEmpty() || $user->isSuperAdmin()) {
            return ['hidden' => [], 'kasir' => null];
        }
        $configs = self::whereIn('role_id', $roleIds)->get()->keyBy('role_id');
        $hidden = null;
        $kasir = null;
        foreach ($roleIds as $id) {
            $c = $configs[$id] ?? null;
            $h = $c?->getAttribute('hidden') ?? []; // bukan $c->hidden: itu properti bawaan Eloquent
            $hidden = $hidden === null ? $h : array_values(array_intersect($hidden, $h));
            if ($c?->kasir !== null) {
                $kasir = array_values(array_unique(array_merge($kasir ?? [], $c->kasir)));
            }
        }

        return ['hidden' => $hidden ?? [], 'kasir' => $kasir];
    }
}
