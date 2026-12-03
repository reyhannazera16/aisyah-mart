import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/**
 * Cek izin untuk menampilkan/menyembunyikan menu & tombol.
 * Ini hanya kenyamanan UI — backend tetap memeriksa setiap request.
 */
export function useCan() {
    const { auth } = usePage<SharedData>().props;
    const perms = auth.permissions ?? [];

    return (permission?: string | string[]): boolean => {
        if (!permission) return true;
        if (perms.includes('*')) return true;
        const list = Array.isArray(permission) ? permission : [permission];
        return list.some((p) => perms.includes(p));
    };
}
