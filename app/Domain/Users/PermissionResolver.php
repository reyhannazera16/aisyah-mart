<?php

namespace App\Domain\Users;

/**
 * Menerjemahkan pola permission di config/rbac.php ('*', 'modul.*', '!x') menjadi daftar nama permission.
 */
class PermissionResolver
{
    /** @return list<string> */
    public static function all(): array
    {
        $names = [];
        foreach (config('rbac.permissions') as $perms) {
            $names = array_merge($names, array_keys($perms));
        }

        return $names;
    }

    /** @return list<string> */
    public static function resolve(array $patterns): array
    {
        $all = self::all();
        $granted = [];
        foreach ($patterns as $p) {
            if (str_starts_with($p, '!')) {
                continue;
            }
            foreach ($all as $name) {
                if ($p === '*' || $p === $name || (str_ends_with($p, '.*') && str_starts_with($name, substr($p, 0, -1)))) {
                    $granted[$name] = true;
                }
            }
        }
        foreach ($patterns as $p) {
            if (str_starts_with($p, '!')) {
                unset($granted[substr($p, 1)]);
            }
        }

        return array_keys($granted);
    }
}
