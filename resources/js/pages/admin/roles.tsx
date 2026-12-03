import { PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { Head, router } from '@inertiajs/react';
import { LoaderCircle, Lock, ShieldCheck } from 'lucide-react';
import { useState } from 'react';

interface Role {
    id: number;
    name: string;
    label: string;
    description: string;
    users_count: number;
    permissions: string[];
    area: 'admin' | 'kasir';
}

const moduleLabel: Record<string, string> = {
    dashboard: 'Dashboard',
    product: 'Produk',
    master: 'Data master',
    warehouse: 'Gudang & cabang',
    supplier: 'Supplier',
    customer: 'Pelanggan',
    employee: 'Pegawai',
    inventory: 'Inventory',
    purchase: 'Pembelian',
    sale: 'Penjualan & POS',
    receipt: 'Resi & invoice',
    finance: 'Keuangan',
    report: 'Laporan',
    user: 'Pengguna',
    audit: 'Audit log',
    settings: 'Pengaturan',
};

export default function Roles({
    roles,
    modules,
    can,
}: {
    roles: Role[];
    modules: { module: string; permissions: { name: string; label: string }[] }[];
    can: { manage: boolean };
}) {
    const [selected, setSelected] = useState<number>(roles[0]?.id);
    const role = roles.find((r) => r.id === selected)!;
    const [perms, setPerms] = useState<string[]>(role.permissions);
    const [saving, setSaving] = useState(false);
    const locked = role.name === 'super_admin' || !can.manage;
    const dirty = JSON.stringify([...perms].sort()) !== JSON.stringify([...role.permissions].sort());

    const choose = (id: number) => {
        setSelected(id);
        setPerms(roles.find((r) => r.id === id)!.permissions);
    };
    const toggle = (name: string, on: boolean) => setPerms((p) => (on ? [...new Set([...p, name])] : p.filter((x) => x !== name)));

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pengguna', href: '/admin/users' },
                { title: 'Role & hak akses', href: '/admin/roles' },
            ]}
        >
            <Head title="Role & hak akses" />
            <PageHeader
                icon={ShieldCheck}
                title="Role & hak akses"
                description="Atur apa saja yang boleh dilihat dan dilakukan setiap peran. Izin diperiksa di server untuk setiap permintaan."
            />
            <div className="grid gap-4 lg:grid-cols-[280px_1fr]">
                <Panel className="h-fit">
                    <ul className="p-2">
                        {roles.map((r) => (
                            <li key={r.id}>
                                <button
                                    type="button"
                                    onClick={() => choose(r.id)}
                                    className={cn(
                                        'w-full rounded-lg px-3 py-2.5 text-left transition-colors',
                                        r.id === selected ? 'bg-accent text-accent-foreground' : 'hover:bg-muted',
                                    )}
                                >
                                    <div className="flex items-center justify-between gap-2 text-sm font-medium">
                                        <span className="flex items-center gap-1.5">
                                            {r.label}
                                            <span
                                                className={cn(
                                                    'rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase',
                                                    r.area === 'kasir' ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground',
                                                )}
                                            >
                                                {r.area === 'kasir' ? 'Kasir' : 'Back office'}
                                            </span>
                                        </span>
                                        <span className="text-muted-foreground text-xs font-normal">{r.users_count} user</span>
                                    </div>
                                    <div className="text-muted-foreground line-clamp-1 text-xs">{r.description}</div>
                                </button>
                            </li>
                        ))}
                    </ul>
                </Panel>

                <Panel
                    title={role.label}
                    description={
                        role.name === 'super_admin'
                            ? 'Super Administrator selalu memiliki semua izin dan tidak dapat diubah.'
                            : `${perms.length} izin aktif`
                    }
                    actions={
                        !locked && (
                            <Button
                                size="sm"
                                disabled={!dirty || saving}
                                onClick={() =>
                                    router.put(
                                        `/admin/roles/${role.id}`,
                                        { permissions: perms },
                                        { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) },
                                    )
                                }
                            >
                                {saving && <LoaderCircle className="animate-spin" />} Simpan perubahan
                            </Button>
                        )
                    }
                >
                    {locked && role.name === 'super_admin' && (
                        <div className="text-muted-foreground flex items-center gap-2 border-b px-5 py-2 text-xs">
                            <Lock className="size-3.5" /> Terkunci
                        </div>
                    )}
                    <div className="grid gap-px md:grid-cols-2">
                        {modules.map((m) => {
                            const all = m.permissions.every((p) => role.name === 'super_admin' || perms.includes(p.name));
                            return (
                                <div key={m.module} className="border-b p-4 md:odd:border-r">
                                    <label className="mb-2 flex items-center gap-2 text-sm font-semibold">
                                        <Checkbox
                                            disabled={locked}
                                            checked={all}
                                            onCheckedChange={(v) => m.permissions.forEach((p) => toggle(p.name, v === true))}
                                        />
                                        {moduleLabel[m.module] ?? m.module}
                                    </label>
                                    <div className="grid gap-1.5 pl-6">
                                        {m.permissions.map((p) => (
                                            <label key={p.name} className="flex items-center gap-2 text-sm">
                                                <Checkbox
                                                    disabled={locked}
                                                    checked={role.name === 'super_admin' || perms.includes(p.name)}
                                                    onCheckedChange={(v) => toggle(p.name, v === true)}
                                                />
                                                <span>{p.label}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </Panel>
            </div>
        </AppLayout>
    );
}
