import { Direction, DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime } from '@/lib/format';
import { getJson } from '@/lib/http';
import { type Option, type Paginated } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { ScanBarcode } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    serial: string;
    product: { id: number; sku: string; name: string } | null;
    warehouse: string | null;
    status: 'in_stock' | 'out';
    status_label: string;
    is_generated: boolean;
    first_in_at: string | null;
    last_reference_number: string | null;
    last_type: string | null;
    updated_at: string;
}
interface History {
    serial: string;
    product: { sku: string; name: string } | null;
    history: {
        date: string;
        direction: 'in' | 'out';
        type: string;
        warehouse: string | null;
        number: string | null;
        url: string | null;
        party: string | null;
    }[];
}
interface Props {
    rows: Paginated<Row>;
    filters: { q: string; product_id: string; warehouse_id: string; status: string };
    summary: { in_stock: number; out: number; products: number };
    options: { products: Option[]; warehouses: Option[] };
}

export default function Serials({ rows, filters, summary, options }: Props) {
    const [f, setF] = useFilters(filters);
    const [detail, setDetail] = useState<History | null>(null);
    const open = (r: Row) => getJson<History>(`/inventory/serials/${r.id}`).then(setDetail);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Persediaan', href: '/inventory' },
                { title: 'Nomor seri', href: '/inventory/serials' },
            ]}
        >
            <Head title="Nomor seri" />
            <PageHeader
                icon={ScanBarcode}
                title="Nomor seri"
                description="Lacak setiap unit (IMEI, nomor mesin, SN): sedang di gudang mana, dibeli dari mana, dan dijual ke siapa. Aktifkan nomor seri di form produk."
            />
            <div className="grid gap-3 sm:grid-cols-3">
                {[
                    ['Unit di gudang', summary.in_stock],
                    ['Unit sudah keluar', summary.out],
                    ['Produk bernomor seri', summary.products],
                ].map(([k, v]) => (
                    <div key={k} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">{k}</div>
                        <div className="tabular mt-1 text-xl font-semibold">{v}</div>
                    </div>
                ))}
            </div>
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 lg:flex-row lg:items-center">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Scan / ketik nomor seri…" />
                    <SelectInput
                        className="lg:w-64"
                        value={f.product_id}
                        onChange={(product_id) => setF({ product_id })}
                        options={options.products}
                        allowEmpty
                        emptyLabel="Semua produk"
                        placeholder="Produk"
                    />
                    <SelectInput
                        className="lg:w-48"
                        value={f.warehouse_id}
                        onChange={(warehouse_id) => setF({ warehouse_id })}
                        options={options.warehouses}
                        allowEmpty
                        emptyLabel="Semua gudang"
                        placeholder="Gudang"
                    />
                    <SelectInput
                        className="lg:w-40"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={[
                            { value: 'in_stock', label: 'Di gudang' },
                            { value: 'out', label: 'Sudah keluar' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState
                        icon={ScanBarcode}
                        title="Belum ada nomor seri"
                        description={
                            summary.products === 0
                                ? 'Belum ada produk yang memakai nomor seri. Nyalakan "Gunakan nomor seri produk" di Pengaturan, lalu aktifkan "Pakai nomor seri" di form produk (bagian stok).'
                                : 'Nomor seri tercatat saat barang diterima (penerimaan, barang masuk, retur, produksi).'
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor seri</TableHead>
                                <TableHead>Produk</TableHead>
                                <TableHead>Posisi</TableHead>
                                <TableHead>Transaksi terakhir</TableHead>
                                <TableHead>Masuk pertama</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id} className="hover:bg-muted/50 cursor-pointer" onClick={() => open(r)}>
                                    <TableCell>
                                        <span className="font-mono font-medium">{r.serial}</span>
                                        {r.is_generated && <span className="text-muted-foreground ml-1 text-xs">(otomatis)</span>}
                                    </TableCell>
                                    <TableCell>
                                        {r.product?.name}
                                        <div className="text-muted-foreground text-xs">{r.product?.sku}</div>
                                    </TableCell>
                                    <TableCell>
                                        <DocStatus
                                            status={r.status === 'in_stock' ? 'posted' : 'draft'}
                                            label={r.status === 'in_stock' ? (r.warehouse ?? r.status_label) : r.status_label}
                                        />
                                    </TableCell>
                                    <TableCell className="text-xs">
                                        {r.last_type}
                                        {r.last_reference_number ? ` · ${r.last_reference_number}` : ''}
                                    </TableCell>
                                    <TableCell className="text-xs">{date(r.first_in_at, 'short')}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>
            <Dialog open={!!detail} onOpenChange={(v) => !v && setDetail(null)}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle className="font-mono">{detail?.serial}</DialogTitle>
                        <DialogDescription>
                            {detail?.product?.name} ({detail?.product?.sku}) — riwayat unit ini
                        </DialogDescription>
                    </DialogHeader>
                    <ol className="divide-y text-sm">
                        {detail?.history.map((h, i) => (
                            <li key={i} className="flex items-start justify-between gap-3 py-2">
                                <span className="flex items-start gap-2">
                                    <Direction direction={h.direction} />
                                    <span>
                                        {h.type} · {h.warehouse}
                                        <span className="text-muted-foreground block text-xs">
                                            {h.url ? (
                                                <Link href={h.url} className="text-primary font-mono hover:underline">
                                                    {h.number}
                                                </Link>
                                            ) : (
                                                <span className="font-mono">{h.number}</span>
                                            )}
                                            {h.party ? ` · ${h.party}` : ''}
                                        </span>
                                    </span>
                                </span>
                                <span className="text-muted-foreground shrink-0 text-xs">{dateTime(h.date)}</span>
                            </li>
                        ))}
                    </ol>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
