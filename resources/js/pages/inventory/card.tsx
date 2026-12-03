import { Direction, qty } from '@/components/app/inventory';
import { EmptyState, InfoTip, PageHeader, Pagination, Panel, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { History, Package, Printer } from 'lucide-react';

interface Movement {
    id: number;
    date: string;
    type: string;
    type_label: string;
    direction: 'in' | 'out';
    reference_number: string | null;
    reference_url: string | null;
    reason: string | null;
    warehouse: string | null;
    qty: string;
    before: string;
    after: string;
    unit_cost: string | null;
    total_cost: string | null;
    avg_cost_after: string | null;
    user: string | null;
    is_reversed: boolean;
    is_reversal: boolean;
}

interface Props {
    product: {
        id: number;
        sku: string;
        name: string;
        unit: string | null;
        stock_qty: string;
        current_cost: string | null;
        stock_value: string | null;
    };
    warehouse_stocks: { id: number; name: string; is_transit: number | boolean; qty: string }[];
    opening_qty: string;
    totals: { qty_in: string | number; qty_out: string | number; value_in: string | number | null; value_out: string | number | null };
    movements: Paginated<Movement>;
    filters: { warehouse_id: string; from: string; to: string };
    warehouses: Option[];
    can: { view_cost: boolean };
}

export default function StockCard({ product, warehouse_stocks, opening_qty, totals, movements, filters, warehouses, can }: Props) {
    const [f, setF] = useFilters(filters);
    const closing = Number(opening_qty) + Number(totals.qty_in) - Number(totals.qty_out);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Kartu stok', href: '#' },
                { title: product.name, href: '#' },
            ]}
        >
            <Head title={`Kartu stok ${product.name}`} />
            <PageHeader
                icon={History}
                title={`Kartu stok — ${product.name}`}
                description={<span>{product.sku} · semua pergerakan stok tercatat di sini dan tidak dapat dihapus.</span>}
                actions={
                    <>
                        <Button variant="outline" onClick={() => window.print()}>
                            <Printer /> Cetak
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={`/products/${product.id}`}>
                                <Package /> Detail produk
                            </Link>
                        </Button>
                    </>
                }
            />

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Stat label="Stok total saat ini" value={`${qty(product.stock_qty)} ${product.unit ?? ''}`} />
                {can.view_cost && (
                    <Stat
                        label="HPP saat ini"
                        value={rupiah(product.current_cost, true)}
                        tip="Modal rata-rata per unit untuk barang yang masih ada."
                    />
                )}
                {can.view_cost && <Stat label="Nilai persediaan" value={rupiah(product.stock_value)} />}
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">Per gudang</div>
                    <div className="mt-1 flex flex-wrap gap-1">
                        {warehouse_stocks.length === 0 && <span className="text-muted-foreground text-sm">Belum ada stok</span>}
                        {warehouse_stocks.map((w) => (
                            <button
                                key={w.id}
                                type="button"
                                onClick={() => setF({ warehouse_id: w.is_transit ? '' : String(w.id) })}
                                className={cn(
                                    'bg-muted hover:bg-accent rounded px-2 py-0.5 text-xs',
                                    f.warehouse_id === String(w.id) && 'bg-accent text-accent-foreground',
                                )}
                            >
                                {w.is_transit ? 'Dalam perjalanan' : w.name}: <b className="tabular">{qty(w.qty)}</b>
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center">
                    <SelectInput
                        className="sm:w-52"
                        value={f.warehouse_id}
                        onChange={(warehouse_id) => setF({ warehouse_id })}
                        options={warehouses}
                        allowEmpty
                        emptyLabel="Semua gudang"
                    />
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} aria-label="Dari" />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} aria-label="Sampai" />
                    </div>
                    {!f.warehouse_id && (
                        <p className="text-muted-foreground text-xs sm:ml-auto">
                            Tampilan semua gudang tidak menampilkan perpindahan antar gudang (tidak mengubah stok total).
                        </p>
                    )}
                </div>

                <div className="grid grid-cols-2 gap-px border-b sm:grid-cols-4">
                    <Mini label="Saldo awal periode" value={qty(opening_qty)} />
                    <Mini
                        label="Total masuk"
                        value={`+${qty(totals.qty_in)}`}
                        hint={can.view_cost ? rupiah(totals.value_in) : undefined}
                        tone="text-success"
                    />
                    <Mini
                        label="Total keluar"
                        value={`−${qty(totals.qty_out)}`}
                        hint={can.view_cost ? rupiah(totals.value_out) : undefined}
                        tone="text-destructive"
                    />
                    <Mini label="Saldo akhir periode" value={qty(closing)} />
                </div>

                {movements.data.length === 0 ? (
                    <EmptyState icon={History} title="Tidak ada pergerakan pada periode ini" description="Ubah rentang tanggal atau gudang." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[900px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Tanggal</th>
                                    <th className="px-3 py-2 text-left">Referensi</th>
                                    <th className="px-3 py-2 text-left">Keterangan</th>
                                    <th className="px-3 py-2 text-right">Saldo awal</th>
                                    <th className="px-3 py-2 text-right">Masuk</th>
                                    <th className="px-3 py-2 text-right">Keluar</th>
                                    <th className="px-3 py-2 text-right">Saldo</th>
                                    {can.view_cost && <th className="px-3 py-2 text-right">HPP / unit</th>}
                                    {can.view_cost && <th className="px-3 py-2 text-right">Nilai</th>}
                                    <th className="px-3 py-2 text-left">Petugas</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {movements.data.map((m) => (
                                    <tr
                                        key={m.id}
                                        className={cn(
                                            m.is_reversed && 'text-muted-foreground line-through decoration-1',
                                            m.is_reversal && 'bg-muted/30',
                                        )}
                                    >
                                        <td className="px-3 py-2 whitespace-nowrap">{dateTime(m.date)}</td>
                                        <td className="px-3 py-2 font-mono text-xs">
                                            {m.reference_url ? (
                                                <Link href={m.reference_url} className="text-primary hover:underline">
                                                    {m.reference_number}
                                                </Link>
                                            ) : (
                                                (m.reference_number ?? '—')
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Direction direction={m.direction} label={m.type_label} />
                                            <div className="text-muted-foreground max-w-xs truncate text-xs" title={m.reason ?? ''}>
                                                {!f.warehouse_id && m.warehouse ? `${m.warehouse} · ` : ''}
                                                {m.reason}
                                            </div>
                                        </td>
                                        <td className="tabular text-muted-foreground px-3 py-2 text-right">{qty(m.before)}</td>
                                        <td className="tabular text-success px-3 py-2 text-right">{m.direction === 'in' ? qty(m.qty) : ''}</td>
                                        <td className="tabular text-destructive px-3 py-2 text-right">{m.direction === 'out' ? qty(m.qty) : ''}</td>
                                        <td className="tabular px-3 py-2 text-right font-semibold">{qty(m.after)}</td>
                                        {can.view_cost && <td className="tabular px-3 py-2 text-right">{rupiah(m.unit_cost, true)}</td>}
                                        {can.view_cost && <td className="tabular px-3 py-2 text-right">{rupiah(m.total_cost)}</td>}
                                        <td className="text-muted-foreground px-3 py-2 text-xs">{m.user ?? 'Sistem'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination data={movements} />
            </Panel>
        </AppLayout>
    );
}

function Stat({ label, value, tip }: { label: string; value: string; tip?: string }) {
    return (
        <div className="bg-card rounded-xl border p-4">
            <div className="text-muted-foreground flex items-center gap-1 text-sm">
                {label} {tip && <InfoTip text={tip} />}
            </div>
            <div className="tabular mt-1 text-xl font-semibold">{value}</div>
        </div>
    );
}

function Mini({ label, value, hint, tone }: { label: string; value: string; hint?: string; tone?: string }) {
    return (
        <div className="bg-card px-4 py-3">
            <div className="text-muted-foreground text-xs">{label}</div>
            <div className={cn('tabular text-lg font-semibold', tone)}>{value}</div>
            {hint && <div className="text-muted-foreground tabular text-xs">{hint}</div>}
        </div>
    );
}
