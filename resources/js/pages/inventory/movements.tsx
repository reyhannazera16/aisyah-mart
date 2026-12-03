import { Direction, qty } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';

interface Row {
    id: number;
    date: string;
    product_id: number;
    product: string;
    sku: string;
    unit: string | null;
    warehouse: string | null;
    direction: 'in' | 'out';
    type_label: string;
    qty: string;
    total_cost: string | null;
    reference_number: string | null;
    reference_url: string | null;
    reason: string | null;
    user: string | null;
    is_reversed: boolean;
}

interface Props {
    movements: Paginated<Row>;
    summary: { count: number; value_in: string | number | null; value_out: string | number | null };
    filters: { q: string; direction: string; type: string; warehouse_id: string; from: string; to: string };
    options: { warehouses: Option[]; types: Option[] };
}

export default function Movements({ movements, summary, filters, options }: Props) {
    const [f, setF] = useFilters(filters);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Riwayat keluar-masuk', href: '/inventory/movements' },
            ]}
        >
            <Head title="Riwayat keluar-masuk" />
            <PageHeader
                icon={ArrowLeftRight}
                title="Riwayat keluar-masuk barang"
                description="Semua pergerakan stok dari seluruh transaksi: barang masuk, keluar, transfer, opname, dan pembatalan."
            />

            <div className="grid grid-cols-3 gap-3">
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">Jumlah pergerakan</div>
                    <div className="tabular text-xl font-semibold">{summary.count.toLocaleString('id-ID')}</div>
                </div>
                {summary.value_in !== null && (
                    <div className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">Nilai barang masuk</div>
                        <div className="tabular text-success text-xl font-semibold">{rupiah(summary.value_in)}</div>
                    </div>
                )}
                {summary.value_out !== null && (
                    <div className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">Nilai barang keluar (HPP)</div>
                        <div className="tabular text-destructive text-xl font-semibold">{rupiah(summary.value_out)}</div>
                    </div>
                )}
            </div>

            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex lg:flex-wrap">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Produk, SKU, no. referensi…" />
                    <SelectInput
                        className="lg:w-32"
                        value={f.direction}
                        onChange={(direction) => setF({ direction })}
                        options={[
                            { value: 'in', label: 'Masuk' },
                            { value: 'out', label: 'Keluar' },
                        ]}
                        allowEmpty
                        emptyLabel="Masuk & keluar"
                        placeholder="Arah"
                    />
                    <SelectInput
                        className="lg:w-48"
                        value={f.type}
                        onChange={(type) => setF({ type })}
                        options={options.types}
                        allowEmpty
                        emptyLabel="Semua jenis"
                        placeholder="Jenis"
                    />
                    <SelectInput
                        className="lg:w-40"
                        value={f.warehouse_id}
                        onChange={(warehouse_id) => setF({ warehouse_id })}
                        options={options.warehouses}
                        allowEmpty
                        emptyLabel="Semua gudang"
                        placeholder="Gudang"
                    />
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} aria-label="Dari" />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} aria-label="Sampai" />
                    </div>
                </div>
                {movements.data.length === 0 ? (
                    <EmptyState icon={ArrowLeftRight} title="Tidak ada pergerakan" description="Ubah filter atau rentang tanggal." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[860px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Waktu</th>
                                    <th className="px-3 py-2 text-left">Barang</th>
                                    <th className="px-3 py-2 text-left">Jenis</th>
                                    <th className="px-3 py-2 text-left">Gudang</th>
                                    <th className="px-3 py-2 text-right">Qty</th>
                                    {summary.value_in !== null && <th className="px-3 py-2 text-right">Nilai</th>}
                                    <th className="px-3 py-2 text-left">Referensi</th>
                                    <th className="px-3 py-2 text-left">Petugas</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {movements.data.map((m) => (
                                    <tr key={m.id} className={cn(m.is_reversed && 'text-muted-foreground')}>
                                        <td className="px-3 py-2 whitespace-nowrap">{dateTime(m.date)}</td>
                                        <td className="px-3 py-2">
                                            <Link href={`/inventory/card/${m.product_id}`} className="hover:text-primary font-medium">
                                                {m.product}
                                            </Link>
                                            <div className="text-muted-foreground text-xs">{m.sku}</div>
                                        </td>
                                        <td className="px-3 py-2">
                                            <Direction direction={m.direction} label={m.type_label} />
                                            {m.is_reversed && <div className="text-xs">(sudah dibatalkan)</div>}
                                        </td>
                                        <td className="px-3 py-2">{m.warehouse}</td>
                                        <td
                                            className={cn(
                                                'tabular px-3 py-2 text-right font-medium',
                                                m.direction === 'in' ? 'text-success' : 'text-destructive',
                                            )}
                                        >
                                            {m.direction === 'in' ? '+' : '−'}
                                            {qty(m.qty)} <span className="text-muted-foreground text-xs font-normal">{m.unit}</span>
                                        </td>
                                        {summary.value_in !== null && <td className="tabular px-3 py-2 text-right">{rupiah(m.total_cost)}</td>}
                                        <td className="px-3 py-2 font-mono text-xs">
                                            {m.reference_url ? (
                                                <Link className="text-primary hover:underline" href={m.reference_url}>
                                                    {m.reference_number}
                                                </Link>
                                            ) : (
                                                (m.reference_number ?? '—')
                                            )}
                                        </td>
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
