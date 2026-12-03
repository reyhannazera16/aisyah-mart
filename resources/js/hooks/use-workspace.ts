import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

export type Workspace = 'admin' | 'kasir';

/**
 * Mode kerja sidebar ditentukan oleh area peran pengguna (Admin → Pengaturan Sidebar):
 *  - area kasir  → hanya sidebar kasir;
 *  - area admin  → hanya sidebar back office (layar kasir tetap bisa dibuka dari menu Penjualan bila punya izin).
 * Tidak ada pengalih mode, supaya kedua sidebar tidak tercampur.
 */
export function useWorkspace() {
    const { auth } = usePage<SharedData>().props;
    const mode: Workspace = auth.user?.area === 'kasir' ? 'kasir' : 'admin';

    return { mode, home: mode === 'kasir' ? '/pos' : '/dashboard' };
}
