import { Direction, qty } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SwitchField, useFilters } from '@/components/app/page';
import { ProductPicker } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Paginated } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { Calculator, TrendingDown, TrendingUp, X } from 'lucide-react';

interface Row {
    id: number;
    created_at: string;
    product_id: number;
    product: string;
    sku: string;
    method: string;
    type_label: string;
    direction: 'in' | 'out';
    qty: string;
    unit_cost: string;
    reference_number: string | null;
    reference_url: string | null;
    qty_before: string;
    cost_before: string;
    qty_after: string;
    cost_after: string;
    value_after: string;
}

interface Props {
    rows: Paginated<Row>;
    filters: { product_id: string; from: string; to: string; changed_only: string };
    selected_product: { id: number; sku: string; name: string } | null;
}

export default function CostHistory({ rows, filters, selected_product }: Props) {
    const [f, setF] = useFilters(filters);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Riwayat HPP', href: '/inventory/cost-history' },
            ]}
        >
            <Head title="Riwayat HPP" />
            <PageHeader
                icon={Calculator}
                title="Riwayat HPP produk"
                description="Perubahan modal per unit (HPP) sebelum dan sesudah setiap transaksi, berurutan sesuai waktu input. HPP naik/turun karena harga beli baru."
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 lg:flex-row lg:items-center">
                    {selected_product ? (
                        <div className="bg-accent text-accent-foreground flex items-center gap-2 rounded-md px-3 py-1.5 text-sm">
                            {selected_product.name}
                            <button type="button" onClick={() => setF({ product_id: '' })} aria-label="Hapus filter produk">
                                <X className="size-4" />
                            </button>
                        </div>
                    ) : (
                        <ProductPicker stock label="Filter produk" onPick={(p) => setF({ product_id: String(p.id) })} />
                    )}
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} aria-label="Dari" />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} aria-label="Sampai" />
                    </div>
                    <div className="lg:ml-auto lg:w-72">
                        <SwitchField
                            label="Hanya yang HPP-nya berubah"
                            checked={f.changed_only === '1'}
                            onChange={(v) => setF({ changed_only: v ? '1' : '0' })}
                        />
                    </div>
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState
                        icon={Calculator}
                        title="Belum ada perubahan HPP"
                        description="HPP terbentuk dan berubah saat barang masuk dengan harga berbeda."
                        action={
                            <Button variant="outline" asChild>
                                <Link href="/inventory/in/create">Catat barang masuk</Link>
                            </Button>
                        }
                    />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[920px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Waktu</th>
                                    <th className="px-3 py-2 text-left">Produk</th>
                                    <th className="px-3 py-2 text-left">Transaksi</th>
                                    <th className="px-3 py-2 text-right">Qty × harga</th>
                                    <th className="px-3 py-2 text-right">Stok & HPP sebelum</th>
                                    <th className="px-3 py-2 text-right">Stok & HPP sesudah</th>
                                    <th className="px-3 py-2 text-right">Perubahan</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rows.data.map((r) => {
                                    const delta = Number(r.cost_after) - Number(r.cost_before);
                                    return (
                                        <tr key={r.id}>
                                            <td className="px-3 py-2 whitespace-nowrap">{dateTime(r.created_at)}</td>
                                            <td className="px-3 py-2">
                                                <Link href={`/inventory/card/${r.product_id}`} className="hover:text-primary font-medium">
                                                    {r.product}
                                                </Link>
                                                <div className="text-muted-foreground text-xs">
                                                    {r.sku} · {r.method === 'fifo' ? 'FIFO' : 'Rata-rata'}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                <Direction direction={r.direction} label={r.type_label} />
                                                <div className="font-mono text-xs">
                                                    {r.reference_url ? (
                                                        <Link href={r.reference_url} className="text-primary hover:underline">
                                                            {r.reference_number}
                                                        </Link>
                                                    ) : (
                                                        r.reference_number
                                                    )}
                                                </div>
                                            </td>
                                            <td className="tabular px-3 py-2 text-right">
                                                {qty(r.qty)} × {rupiah(r.unit_cost)}
                                            </td>
                                            <td className="tabular text-muted-foreground px-3 py-2 text-right">
                                                {qty(r.qty_before)} @ {rupiah(r.cost_before, true)}
                                            </td>
                                            <td className="tabular px-3 py-2 text-right font-medium">
                                                {qty(r.qty_after)} @ {rupiah(r.cost_after, true)}
                                            </td>
                                            <td
                                                className={cn(
                                                    'tabular px-3 py-2 text-right whitespace-nowrap',
                                                    delta > 0 ? 'text-destructive' : delta < 0 ? 'text-success' : 'text-muted-foreground',
                                                )}
                                            >
                                                {delta > 0 ? (
                                                    <TrendingUp className="mr-1 inline size-3.5" />
                                                ) : delta < 0 ? (
                                                    <TrendingDown className="mr-1 inline size-3.5" />
                                                ) : null}
                                                {delta === 0 ? 'tetap' : `${delta > 0 ? '+' : ''}${rupiah(delta, true)}`}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination data={rows} />
            </Panel>
        </AppLayout>
    );
}
