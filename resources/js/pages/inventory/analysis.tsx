import { qty } from '@/components/app/inventory';
import { EmptyState, Field, InfoTip, PageHeader, Panel, SearchInput, SelectInput, SwitchField, useFilters } from '@/components/app/page';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { LineChart } from 'lucide-react';

interface Row {
    id: number;
    sku: string;
    name: string;
    unit: string | null;
    category: string | null;
    sold: string;
    avg_per_day: string;
    stock: string;
    min_stock: string;
    lead_time: number;
    needed: string;
    recommend: string;
    days_left: number | null;
}

interface Props {
    rows: Row[];
    total: number;
    filters: { days: string; cover_days: string; warehouse_id: string; category_id: string; only_need: string; q: string };
    options: { warehouses: Option[]; categories: Option[] };
}

export default function Analysis({ rows, total, filters, options }: Props) {
    const [f, setF] = useFilters(filters);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Analisa stok', href: '/inventory/analysis' },
            ]}
        >
            <Head title="Analisa stok" />
            <PageHeader
                icon={LineChart}
                title="Analisa stok & rekomendasi order"
                description="Menghitung rata-rata penjualan harian lalu menyarankan jumlah yang perlu dipesan agar stok cukup untuk beberapa hari ke depan (ditambah lama pengiriman supplier)."
            />
            <Panel>
                <div className="grid gap-3 border-b p-3 sm:grid-cols-2 lg:grid-cols-6">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Cari produk…" className="sm:w-full lg:col-span-2" />
                    <Field label="Data penjualan">
                        <SelectInput
                            value={f.days}
                            onChange={(days) => setF({ days })}
                            options={[7, 14, 30, 60, 90].map((d) => ({ value: String(d), label: `${d} hari terakhir` }))}
                        />
                    </Field>
                    <Field label="Stok untuk (hari)" tip="Target stok cukup untuk berapa hari ke depan, belum termasuk lama pengiriman supplier.">
                        <SelectInput
                            value={f.cover_days}
                            onChange={(cover_days) => setF({ cover_days })}
                            options={[7, 14, 21, 30, 45, 60].map((d) => ({ value: String(d), label: `${d} hari` }))}
                        />
                    </Field>
                    <Field label="Gudang">
                        <SelectInput
                            value={f.warehouse_id}
                            onChange={(warehouse_id) => setF({ warehouse_id })}
                            options={options.warehouses}
                            allowEmpty
                            emptyLabel="Semua gudang"
                        />
                    </Field>
                    <Field label="Kategori">
                        <SelectInput
                            value={f.category_id}
                            onChange={(category_id) => setF({ category_id })}
                            options={options.categories}
                            allowEmpty
                            emptyLabel="Semua"
                        />
                    </Field>
                    <div className="sm:col-span-2 lg:col-span-6">
                        <SwitchField
                            label="Hanya tampilkan yang perlu dipesan"
                            checked={f.only_need === '1'}
                            onChange={(v) => setF({ only_need: v ? '1' : '0' })}
                        />
                    </div>
                </div>
                {rows.length === 0 ? (
                    <EmptyState
                        icon={LineChart}
                        title={f.only_need === '1' ? 'Semua stok masih mencukupi' : 'Tidak ada produk'}
                        description="Rekomendasi dihitung dari data penjualan (aktif setelah modul Penjualan/POS dipakai) dan stok minimum produk."
                    />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[860px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Produk</th>
                                    <th className="px-3 py-2 text-right">Terjual</th>
                                    <th className="px-3 py-2 text-right">Rata² / hari</th>
                                    <th className="px-3 py-2 text-right">Stok</th>
                                    <th className="px-3 py-2 text-right">
                                        Cukup untuk <InfoTip text="Perkiraan berapa hari lagi stok habis dengan rata-rata penjualan saat ini." />
                                    </th>
                                    <th className="px-3 py-2 text-right">Kebutuhan</th>
                                    <th className="px-3 py-2 text-right">Saran order</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rows.map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-3 py-2">
                                            <Link href={`/inventory/card/${r.id}`} className="hover:text-primary font-medium">
                                                {r.name}
                                            </Link>
                                            <div className="text-muted-foreground text-xs">
                                                {r.sku}
                                                {r.category ? ` · ${r.category}` : ''}
                                                {r.lead_time ? ` · kirim ${r.lead_time} hari` : ''}
                                            </div>
                                        </td>
                                        <td className="tabular px-3 py-2 text-right">{qty(r.sold)}</td>
                                        <td className="tabular px-3 py-2 text-right">{qty(r.avg_per_day)}</td>
                                        <td className={cn('tabular px-3 py-2 text-right', Number(r.stock) <= 0 && 'text-destructive font-medium')}>
                                            {qty(r.stock)} {r.unit}
                                        </td>
                                        <td
                                            className={cn(
                                                'tabular px-3 py-2 text-right',
                                                r.days_left !== null && r.days_left < 7 && 'text-warning font-medium',
                                            )}
                                        >
                                            {r.days_left === null ? '—' : `${r.days_left} hari`}
                                        </td>
                                        <td className="tabular text-muted-foreground px-3 py-2 text-right">{qty(r.needed)}</td>
                                        <td className="tabular px-3 py-2 text-right text-base font-semibold">
                                            {Number(r.recommend) > 0 ? `${qty(r.recommend)} ${r.unit ?? ''}` : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {total > rows.length && (
                    <p className="text-muted-foreground border-t px-4 py-2 text-xs">
                        Menampilkan {rows.length} dari {total} produk. Persempit dengan filter.
                    </p>
                )}
            </Panel>
        </AppLayout>
    );
}
