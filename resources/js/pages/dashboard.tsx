import { qty } from '@/components/app/inventory';
import { EmptyState, PageHeader, Panel } from '@/components/app/page';
import { SalesOverview, type SalesData } from '@/components/app/sales-overview';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import { relativeTime, rupiah } from '@/lib/format';
import { debounce, useRealtime } from '@/lib/realtime';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, ArrowRight, Building2, CheckCircle2, Circle, LayoutDashboard, Package, Truck, UsersRound } from 'lucide-react';
import { useMemo } from 'react';

interface Props {
    stats: { products: number; products_without_price: number; suppliers: number; customers: number; warehouses: number };
    setup: { key: string; label: string; done: boolean; href: string; perm: string | null }[];
    recent_activity: { id: number; user: string | null; description: string; created_at: string }[];
    recent_products: { id: number; sku: string; name: string; selling_price: string; created_at: string }[];
    inventory: InventoryData | null;
    sales: SalesData | null;
}

type Move = {
    id: number;
    date: string;
    product_id: number;
    product: string;
    type_label: string;
    qty: string;
    total_cost: string | null;
    reference_number: string | null;
};
interface InventoryData {
    value: string | null;
    low_count: number;
    empty_count: number;
    low_stock: { id: number; name: string; sku: string; qty: string; min: string; unit: string | null }[];
    recent_in: Move[];
    recent_out: Move[];
}

function InventoryPanel({ data }: { data: InventoryData }) {
    const list = (rows: Move[], dir: 'in' | 'out') =>
        rows.length === 0 ? (
            <p className="text-muted-foreground px-4 py-6 text-center text-sm">Belum ada barang {dir === 'in' ? 'masuk' : 'keluar'}.</p>
        ) : (
            <ul className="divide-y">
                {rows.map((m) => (
                    <li key={m.id}>
                        <Link href={`/inventory/card/${m.product_id}`} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-2.5">
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-sm font-medium">{m.product}</div>
                                <div className="text-muted-foreground text-xs">
                                    {m.type_label} · {m.reference_number} · {relativeTime(m.date)}
                                </div>
                            </div>
                            <div className="text-right">
                                <div className={cn('tabular text-sm font-semibold', dir === 'in' ? 'text-success' : 'text-destructive')}>
                                    {dir === 'in' ? '+' : '−'}
                                    {qty(m.qty)}
                                </div>
                                {m.total_cost !== null && <div className="tabular text-muted-foreground text-xs">{rupiah(m.total_cost)}</div>}
                            </div>
                        </Link>
                    </li>
                ))}
            </ul>
        );

    return (
        <div className="grid gap-4 lg:grid-cols-3">
            <Panel
                title="Persediaan"
                description={data.value !== null ? `Nilai barang di gudang ${rupiah(data.value)}` : undefined}
                actions={
                    <Link href="/inventory" className="text-primary text-xs font-medium hover:underline">
                        Lihat stok
                    </Link>
                }
            >
                <div className="grid grid-cols-2 border-b">
                    <Link href="/inventory?status=low" className="hover:bg-muted/50 border-r px-4 py-3">
                        <div className="text-muted-foreground text-xs">Stok menipis</div>
                        <div className={cn('tabular text-xl font-semibold', data.low_count > 0 && 'text-warning')}>{data.low_count}</div>
                    </Link>
                    <Link href="/inventory?status=empty" className="hover:bg-muted/50 px-4 py-3">
                        <div className="text-muted-foreground text-xs">Stok habis</div>
                        <div className={cn('tabular text-xl font-semibold', data.empty_count > 0 && 'text-destructive')}>{data.empty_count}</div>
                    </Link>
                </div>
                {data.low_stock.length === 0 ? (
                    <p className="text-muted-foreground px-4 py-6 text-center text-sm">Tidak ada stok di bawah minimum.</p>
                ) : (
                    <ul className="divide-y">
                        {data.low_stock.map((p) => (
                            <li key={p.id}>
                                <Link href={`/inventory/card/${p.id}`} className="hover:bg-muted/50 flex items-center gap-2 px-4 py-2.5 text-sm">
                                    <AlertTriangle className={cn('size-4 shrink-0', Number(p.qty) <= 0 ? 'text-destructive' : 'text-warning')} />
                                    <span className="flex-1 truncate">{p.name}</span>
                                    <span className="tabular text-xs">
                                        <b>{qty(p.qty)}</b> / min {qty(p.min)} {p.unit}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
            <Panel
                title="Barang masuk terakhir"
                actions={
                    <Link href="/inventory/in" className="text-primary text-xs font-medium hover:underline">
                        Semua
                    </Link>
                }
            >
                {list(data.recent_in, 'in')}
            </Panel>
            <Panel
                title="Barang keluar terakhir"
                actions={
                    <Link href="/inventory/movements?direction=out" className="text-primary text-xs font-medium hover:underline">
                        Semua
                    </Link>
                }
            >
                {list(data.recent_out, 'out')}
            </Panel>
        </div>
    );
}

export default function Dashboard({ stats, setup, recent_activity, recent_products, inventory, sales }: Props) {
    useRealtime(
        ['sale.*', 'stock.changed'],
        useMemo(() => debounce(() => router.reload(), 2500), []),
    );
    const { auth } = usePage<SharedData>().props;
    const can = useCan();
    const steps = setup.filter((s) => s.perm === null || can(s.perm));
    const done = steps.filter((s) => s.done).length;
    const hour = new Date().getHours();
    const greet = hour < 11 ? 'Selamat pagi' : hour < 15 ? 'Selamat siang' : hour < 19 ? 'Selamat sore' : 'Selamat malam';

    const cards = [
        {
            label: 'Produk aktif',
            value: stats.products,
            icon: Package,
            href: '/products',
            perm: 'product.view',
            note: stats.products_without_price > 0 ? `${stats.products_without_price} produk belum punya harga jual` : 'Siap dijual',
        },
        { label: 'Supplier aktif', value: stats.suppliers, icon: Truck, href: '/partners/suppliers', perm: 'supplier.view', note: 'Pemasok barang' },
        {
            label: 'Pelanggan aktif',
            value: stats.customers,
            icon: UsersRound,
            href: '/partners/customers',
            perm: 'customer.view',
            note: 'Termasuk pelanggan tempo',
        },
        {
            label: 'Gudang aktif',
            value: stats.warehouses,
            icon: Building2,
            href: '/master/warehouses',
            perm: 'warehouse.view',
            note: 'Lokasi penyimpanan stok',
        },
    ].filter((c) => can(c.perm));

    return (
        <AppLayout breadcrumbs={[{ title: 'Dashboard', href: '/dashboard' }]}>
            <Head title="Dashboard" />
            <PageHeader
                icon={LayoutDashboard}
                title={`${greet}, ${auth.user.name.split(' ')[0]}`}
                description="Ringkasan kondisi bisnis Anda hari ini."
            />

            {steps.length > 0 && done < steps.length && (
                <Panel title="Mulai gunakan Aisyah Mart" description={`${done} dari ${steps.length} langkah selesai`}>
                    <div className="bg-muted mx-4 mt-3 h-1.5 overflow-hidden rounded-full md:mx-5">
                        <div className="bg-primary h-full rounded-full transition-all" style={{ width: `${(done / steps.length) * 100}%` }} />
                    </div>
                    <ul className="grid gap-1 p-3 md:grid-cols-2 md:p-4">
                        {steps.map((s) => (
                            <li key={s.key}>
                                <Link
                                    href={s.href}
                                    className={cn(
                                        'hover:bg-muted flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm transition-colors',
                                        s.done && 'text-muted-foreground',
                                    )}
                                >
                                    {s.done ? (
                                        <CheckCircle2 className="text-success size-5 shrink-0" />
                                    ) : (
                                        <Circle className="text-muted-foreground/50 size-5 shrink-0" />
                                    )}
                                    <span className={cn('flex-1', s.done && 'line-through')}>{s.label}</span>
                                    {!s.done && <ArrowRight className="text-muted-foreground size-4" />}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            {sales && <SalesOverview data={sales} />}

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {cards.map((c) => (
                    <Link key={c.label} href={c.href} className="bg-card group rounded-xl border p-4 transition-shadow hover:shadow-sm">
                        <div className="flex items-center justify-between">
                            <span className="text-muted-foreground text-sm">{c.label}</span>
                            <div className="bg-accent text-accent-foreground flex size-8 items-center justify-center rounded-lg">
                                <c.icon className="size-4" />
                            </div>
                        </div>
                        <div className="tabular mt-2 text-2xl font-semibold">{c.value.toLocaleString('id-ID')}</div>
                        <div
                            className={cn(
                                'mt-1 flex items-center gap-1 text-xs',
                                c.note.includes('belum') ? 'text-warning' : 'text-muted-foreground',
                            )}
                        >
                            {c.note.includes('belum') && <AlertTriangle className="size-3" />}
                            {c.note}
                        </div>
                    </Link>
                ))}
            </div>

            {inventory && <InventoryPanel data={inventory} />}

            <div className="grid gap-4 lg:grid-cols-2">
                {can('product.view') && (
                    <Panel
                        title="Produk terbaru"
                        actions={
                            <Link href="/products" className="text-primary text-xs font-medium hover:underline">
                                Lihat semua
                            </Link>
                        }
                    >
                        {recent_products.length === 0 ? (
                            <EmptyState
                                icon={Package}
                                title="Belum ada produk"
                                description="Tambahkan produk agar bisa mulai mencatat stok dan penjualan."
                            />
                        ) : (
                            <ul className="divide-y">
                                {recent_products.map((p) => (
                                    <li key={p.id}>
                                        <Link href={`/products/${p.id}`} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-3 md:px-5">
                                            <div className="min-w-0 flex-1">
                                                <div className="truncate text-sm font-medium">{p.name}</div>
                                                <div className="text-muted-foreground text-xs">{p.sku}</div>
                                            </div>
                                            <div className="tabular text-sm">{rupiah(p.selling_price)}</div>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                )}
                {can('audit.view') && (
                    <Panel
                        title="Aktivitas terakhir"
                        actions={
                            <Link href="/admin/audit-logs" className="text-primary text-xs font-medium hover:underline">
                                Audit log
                            </Link>
                        }
                    >
                        {recent_activity.length === 0 ? (
                            <EmptyState title="Belum ada aktivitas" />
                        ) : (
                            <ul className="divide-y">
                                {recent_activity.map((a) => (
                                    <li key={a.id} className="flex items-start gap-3 px-4 py-3 md:px-5">
                                        <div className="bg-primary mt-1.5 size-1.5 shrink-0 rounded-full" />
                                        <div className="min-w-0 flex-1 text-sm">
                                            <span className="font-medium">{a.user ?? 'Sistem'}</span>{' '}
                                            <span className="text-muted-foreground">— {a.description}</span>
                                        </div>
                                        <div className="text-muted-foreground shrink-0 text-xs">{relativeTime(a.created_at)}</div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                )}
            </div>
        </AppLayout>
    );
}
