import { PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { adminEntries, defaultKasirKeys, kasirCandidates, type MenuEntry } from '@/lib/sidebar-config';
import { cn } from '@/lib/utils';
import { Head, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Building2, Eye, EyeOff, LayoutPanelLeft, LoaderCircle, Plus, RotateCcw, ShoppingCart, X } from 'lucide-react';
import { useMemo, useState } from 'react';

interface Role {
    id: number;
    name: string;
    label: string;
    area: 'admin' | 'kasir';
    users_count: number;
    permissions: string[];
    hidden: string[];
    kasir: string[] | null;
}
interface Props {
    roles: Role[];
    can: { manage: boolean };
}

// halaman ini tidak boleh disembunyikan (agar admin tidak terkunci dari pengaturannya sendiri)
const LOCKED = new Set(['Sistem/Pengguna', 'Sistem/Pengguna/Pengaturan Sidebar']);

export default function SidebarSettings({ roles, can }: Props) {
    const [selected, setSelected] = useState(roles[0]?.id);
    const role = roles.find((r) => r.id === selected) ?? roles[0];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pengguna', href: '/admin/users' },
                { title: 'Pengaturan Sidebar', href: '/admin/sidebar' },
            ]}
        >
            <Head title="Pengaturan Sidebar" />
            <PageHeader
                icon={LayoutPanelLeft}
                title="Pengaturan Sidebar"
                description="Atur peran mana yang bekerja di area kasir atau back office, menu yang tampil/tersembunyi, dan isi sidebar kasir. Hanya tampilan — hak akses tetap mengikuti Peran & Hak Akses."
            />
            <div className="grid gap-4 lg:grid-cols-[260px_1fr]">
                <Panel title="Peran">
                    <ul className="flex gap-1 overflow-x-auto p-2 lg:flex-col">
                        {roles.map((r) => (
                            <li key={r.id} className="shrink-0">
                                <button
                                    type="button"
                                    onClick={() => setSelected(r.id)}
                                    className={cn(
                                        'w-full rounded-lg px-3 py-2 text-left text-sm transition-colors',
                                        r.id === role?.id ? 'bg-accent text-accent-foreground' : 'hover:bg-muted',
                                    )}
                                >
                                    <span className="flex items-center justify-between gap-2 font-medium">
                                        {r.label}
                                        <AreaBadge area={r.area} />
                                    </span>
                                    <span className="text-muted-foreground block text-xs">
                                        {r.users_count} pengguna
                                        {r.hidden.length ? ` · ${r.hidden.length} menu disembunyikan` : ''}
                                        {r.kasir ? ' · sidebar kasir khusus' : ''}
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                </Panel>
                {role && <RoleEditor key={role.id} role={role} canManage={can.manage} />}
            </div>
        </AppLayout>
    );
}

function AreaBadge({ area }: { area: 'admin' | 'kasir' }) {
    return (
        <span
            className={cn(
                'shrink-0 rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase',
                area === 'kasir' ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground',
            )}
        >
            {area === 'kasir' ? 'Kasir' : 'Back office'}
        </span>
    );
}

function RoleEditor({ role, canManage }: { role: Role; canManage: boolean }) {
    const form = useForm({ area: role.area, hidden: role.hidden, kasir: role.kasir as string[] | null });
    const d = form.data;
    const entries = useMemo(adminEntries, []);
    const candidates = useMemo(kasirCandidates, []);
    const all = role.permissions;
    const allowed = (e: MenuEntry) => {
        const p = e.item.permission;
        if (!p) return true;
        return (Array.isArray(p) ? p : [p]).some((x) => all.includes(x));
    };
    const hidden = new Set(d.hidden);
    const toggle = (e: MenuEntry, visible: boolean) => {
        const keys = [e.key, ...entries.filter((x) => x.parentKey === e.key).map((x) => x.key)];
        form.setData('hidden', visible ? d.hidden.filter((k) => !keys.includes(k)) : [...new Set([...d.hidden, ...keys])]);
    };
    const kasirKeys = d.kasir ?? defaultKasirKeys();
    const byKey = new Map(candidates.map((c) => [c.key, c]));
    const move = (i: number, dir: -1 | 1) => {
        const list = [...kasirKeys];
        [list[i], list[i + dir]] = [list[i + dir], list[i]];
        form.setData('kasir', list);
    };
    const [adding, setAdding] = useState('');
    const groups = [...new Set(entries.map((e) => e.group))];
    const visibleCount = entries.filter((e) => !hidden.has(e.key) && allowed(e)).length;
    const isAdmin = role.name === 'admin';

    return (
        <Panel
            title={
                <span className="flex items-center gap-2">
                    {role.label} <AreaBadge area={d.area} />
                </span>
            }
            description={`${role.users_count} pengguna memakai peran ini.`}
            actions={
                canManage && (
                    <Button
                        size="sm"
                        disabled={form.processing || !form.isDirty}
                        onClick={() => form.put(`/admin/sidebar/${role.id}`, { preserveScroll: true })}
                    >
                        {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                    </Button>
                )
            }
        >
            <div className="grid gap-4 p-4">
                <div>
                    <div className="mb-1.5 text-sm font-semibold">Area kerja</div>
                    <div className="bg-muted inline-grid grid-cols-2 gap-1 rounded-lg p-1">
                        {(
                            [
                                ['admin', 'Back office', Building2, 'Login ke dashboard, sidebar lengkap'],
                                ['kasir', 'Kasir', ShoppingCart, 'Login langsung ke layar kasir, sidebar kasir'],
                            ] as const
                        ).map(([value, label, Icon, hint]) => (
                            <button
                                key={value}
                                type="button"
                                disabled={!canManage || (isAdmin && value === 'kasir')}
                                title={hint}
                                onClick={() => form.setData('area', value)}
                                className={cn(
                                    'flex items-center justify-center gap-1.5 rounded-md px-4 py-1.5 text-sm font-medium transition-colors disabled:opacity-50',
                                    d.area === value ? 'bg-background shadow-xs' : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <Icon className="size-4" /> {label}
                            </button>
                        ))}
                    </div>
                    <p className="text-muted-foreground mt-1.5 text-xs">
                        {d.area === 'kasir'
                            ? 'Pengguna dengan peran ini (tanpa peran back office lain) langsung masuk ke layar kasir dan hanya melihat sidebar kasir.'
                            : 'Pengguna masuk ke dashboard dan hanya melihat sidebar back office. Layar kasir tetap bisa dibuka dari menu Penjualan › Kasir (POS) bila punya izin.'}
                    </p>
                </div>

                <Tabs defaultValue={d.area === 'kasir' ? 'kasir' : 'admin'}>
                    <TabsList>
                        <TabsTrigger value="admin">Sidebar back office</TabsTrigger>
                        <TabsTrigger value="kasir">Sidebar kasir</TabsTrigger>
                    </TabsList>

                    <TabsContent value="admin" className="mt-3">
                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span className="text-muted-foreground">
                                {visibleCount} menu tampil. Menu bertanda <b>tanpa izin</b> tetap tidak muncul walau dinyalakan.
                            </span>
                            {canManage && d.hidden.length > 0 && (
                                <Button size="sm" variant="ghost" onClick={() => form.setData('hidden', [])}>
                                    <Eye /> Tampilkan semua
                                </Button>
                            )}
                        </div>
                        <div className="grid gap-3 md:grid-cols-2">
                            {groups.map((g) => (
                                <div key={g} className="rounded-lg border">
                                    <div className="bg-muted/50 border-b px-3 py-1.5 text-xs font-semibold uppercase">{g}</div>
                                    <ul className="divide-y">
                                        {entries
                                            .filter((e) => e.group === g)
                                            .map((e) => {
                                                const parentHidden = e.parentKey !== null && hidden.has(e.parentKey);
                                                const ok = allowed(e);
                                                return (
                                                    <li
                                                        key={e.key}
                                                        className={cn(
                                                            'flex items-center gap-2 py-1.5 pr-3 text-sm',
                                                            e.parentKey ? 'pl-8' : 'pl-3 font-medium',
                                                            parentHidden && 'opacity-50',
                                                        )}
                                                    >
                                                        <span className="min-w-0 flex-1 truncate">
                                                            {e.title}
                                                            {!ok && (
                                                                <span className="text-muted-foreground ml-1.5 text-[11px] font-normal">
                                                                    tanpa izin
                                                                </span>
                                                            )}
                                                            {e.soon && (
                                                                <span className="text-muted-foreground ml-1.5 text-[11px] font-normal">segera</span>
                                                            )}
                                                        </span>
                                                        {hidden.has(e.key) && <EyeOff className="text-muted-foreground size-3.5" />}
                                                        <Switch
                                                            checked={!hidden.has(e.key)}
                                                            disabled={!canManage || parentHidden || LOCKED.has(e.key)}
                                                            onCheckedChange={(v) => toggle(e, v)}
                                                            aria-label={`Tampilkan ${e.path}`}
                                                        />
                                                    </li>
                                                );
                                            })}
                                    </ul>
                                </div>
                            ))}
                        </div>
                    </TabsContent>

                    <TabsContent value="kasir" className="mt-3">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <p className="text-muted-foreground text-xs">
                                {d.kasir === null ? 'Memakai susunan bawaan.' : 'Susunan khusus untuk peran ini.'} Urutan di bawah = urutan di sidebar
                                kasir.
                            </p>
                            {canManage && d.kasir !== null && (
                                <Button size="sm" variant="ghost" onClick={() => form.setData('kasir', null)}>
                                    <RotateCcw /> Kembali ke bawaan
                                </Button>
                            )}
                        </div>
                        <ul className="divide-y rounded-lg border">
                            {kasirKeys.map((k, i) => {
                                const e = byKey.get(k);
                                if (!e) return null;
                                const Icon = e.item.icon;
                                return (
                                    <li key={k} className="flex items-center gap-2 px-3 py-2 text-sm">
                                        {Icon && <Icon className="text-muted-foreground size-4 shrink-0" />}
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate font-medium">{e.title}</span>
                                            <span className="text-muted-foreground block truncate text-xs">
                                                {e.path}
                                                {!allowed(e) && ' · tanpa izin (tidak akan tampil)'}
                                            </span>
                                        </span>
                                        {canManage && (
                                            <>
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-7"
                                                    disabled={i === 0}
                                                    onClick={() => move(i, -1)}
                                                    aria-label="Naik"
                                                >
                                                    <ArrowUp />
                                                </Button>
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-7"
                                                    disabled={i === kasirKeys.length - 1}
                                                    onClick={() => move(i, 1)}
                                                    aria-label="Turun"
                                                >
                                                    <ArrowDown />
                                                </Button>
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    className="text-destructive size-7"
                                                    disabled={kasirKeys.length <= 1}
                                                    onClick={() =>
                                                        form.setData(
                                                            'kasir',
                                                            kasirKeys.filter((x) => x !== k),
                                                        )
                                                    }
                                                    aria-label="Sembunyikan dari sidebar kasir"
                                                >
                                                    <X />
                                                </Button>
                                            </>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                        {canManage && (
                            <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                                <SelectInput
                                    className="sm:max-w-md"
                                    value={adding}
                                    onChange={setAdding}
                                    placeholder="Tambah menu ke sidebar kasir…"
                                    options={candidates
                                        .filter((c) => !kasirKeys.includes(c.key))
                                        .map((c) => ({ value: c.key, label: `${c.path}${allowed(c) ? '' : ' (tanpa izin)'}` }))}
                                />
                                <Button
                                    variant="outline"
                                    disabled={!adding}
                                    onClick={() => {
                                        form.setData('kasir', [...kasirKeys, adding]);
                                        setAdding('');
                                    }}
                                >
                                    <Plus /> Tambah
                                </Button>
                            </div>
                        )}
                    </TabsContent>
                </Tabs>
                {Object.values(form.errors)[0] && <p className="text-destructive text-sm">{Object.values(form.errors)[0]}</p>}
            </div>
        </Panel>
    );
}
