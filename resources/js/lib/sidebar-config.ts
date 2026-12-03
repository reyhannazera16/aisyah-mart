/**
 * Pengaturan sidebar per peran (Admin → Pengaturan Sidebar).
 * Setiap menu punya kunci stabil dari judul grup/menu: "Transaksi/Penjualan" atau "Transaksi/Penjualan/Kasir (POS)".
 * Menyembunyikan menu hanya tampilan; izin tetap diperiksa server.
 */
import { cashierNavigation, navigation } from '@/lib/navigation';
import { type NavGroup, type NavItem } from '@/types';

export interface MenuEntry {
    key: string;
    title: string;
    path: string; // "Transaksi › Penjualan › Kasir (POS)"
    url: string;
    item: NavItem;
    parentKey: string | null;
    group: string;
    soon?: boolean;
}

export const itemKey = (group: string, item: NavItem, parent?: NavItem) => [group, parent?.title, item.title].filter(Boolean).join('/');

/** Semua menu back office (induk & anak) dalam urutan tampil. */
export function adminEntries(): MenuEntry[] {
    const out: MenuEntry[] = [];
    navigation.forEach((g) =>
        g.items.forEach((it) => {
            const key = itemKey(g.title, it);
            out.push({
                key,
                title: it.title,
                path: `${g.title} › ${it.title}`,
                url: it.url,
                item: it,
                parentKey: null,
                group: g.title,
                soon: it.soon,
            });
            it.children?.forEach((c) =>
                out.push({
                    key: itemKey(g.title, c, it),
                    title: c.title,
                    path: `${g.title} › ${it.title} › ${c.title}`,
                    url: c.url,
                    // anak tidak punya ikon: pakai ikon induk saat dipasang di sidebar kasir
                    item: { ...c, icon: c.icon ?? it.icon },
                    parentKey: key,
                    group: g.title,
                    soon: c.soon,
                }),
            );
        }),
    );
    return out;
}

/** Menu yang bisa dipasang di sidebar kasir: menu kasir bawaan + semua halaman back office (tanpa duplikat URL). */
export function kasirCandidates(): MenuEntry[] {
    const seen = new Set<string>();
    const list: MenuEntry[] = [];
    const push = (e: MenuEntry) => {
        if (seen.has(e.url) || e.soon) return;
        seen.add(e.url);
        list.push(e);
    };
    cashierNavigation.forEach((g) =>
        g.items.forEach((it) =>
            push({ key: itemKey(g.title, it), title: it.title, path: `Kasir › ${it.title}`, url: it.url, item: it, parentKey: null, group: g.title }),
        ),
    );
    // halaman berisi daftar menu anak saja yang bisa dibuka langsung (induk tanpa anak juga boleh)
    adminEntries()
        .filter((e) => e.parentKey !== null || !e.item.children?.length)
        .forEach(push);
    return list;
}

export const defaultKasirKeys = () => cashierNavigation.flatMap((g) => g.items.map((it) => itemKey(g.title, it)));

/** Terapkan menu tersembunyi ke sidebar back office. Induk tersembunyi → seluruh anaknya ikut. */
export function applyHidden(groups: NavGroup[], hidden: string[]): NavGroup[] {
    if (!hidden.length) return groups;
    const h = new Set(hidden);
    return groups
        .map((g) => ({
            ...g,
            items: g.items
                .filter((it) => !h.has(itemKey(g.title, it)))
                .map((it) => (it.children ? { ...it, children: it.children.filter((c) => !h.has(itemKey(g.title, c, it))) } : it))
                .filter((it) => !it.children || it.children.length > 0),
        }))
        .filter((g) => g.items.length > 0);
}

/** Sidebar kasir dari daftar kunci pilihan admin (urut sesuai pilihan). null = bawaan. */
export function kasirGroups(keys: string[] | null): NavGroup[] {
    if (!keys) return cashierNavigation;
    const byKey = new Map(kasirCandidates().map((e) => [e.key, e]));
    const items = keys.map((k) => byKey.get(k)?.item).filter((x): x is NavItem => !!x);
    return items.length ? [{ title: 'Kasir', items: items.map((it) => ({ ...it, children: undefined })) }] : cashierNavigation;
}
