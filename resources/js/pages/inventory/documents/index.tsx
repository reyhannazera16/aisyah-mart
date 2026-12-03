import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { PackageMinus, PackagePlus, Plus } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    source: string;
    source_label: string;
    warehouse: string | null;
    partner: string | null;
    reference: string | null;
    items_count: number;
    total: string;
    status: string;
    creator: string | null;
}

interface Props {
    direction: 'in' | 'out';
    documents: Paginated<Row>;
    filters: { q: string; status: string; source: string; warehouse_id: string; from: string; to: string };
    options: { sources: Option[]; warehouses: Option[]; statuses: Option[] };
    can: { create: boolean; view_cost: boolean };
}

export default function StockDocumentsIndex({ direction, documents, filters, options, can }: Props) {
    const isIn = direction === 'in';
    const title = isIn ? 'Barang Masuk' : 'Barang Keluar';
    const [f, setF] = useFilters(filters);
    const Icon = isIn ? PackagePlus : PackageMinus;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title, href: `/inventory/${direction}` },
            ]}
        >
            <Head title={title} />
            <PageHeader
                icon={Icon}
                title={title}
                description={
                    isIn
                        ? 'Catat stok awal, pembelian, retur pelanggan, hasil produksi, dan penyesuaian. Stok & HPP diperbarui saat dokumen diposting.'
                        : 'Catat pemakaian internal, barang rusak/hilang, retur ke supplier, dan penyesuaian. Setiap barang keluar wajib ada alasannya.'
                }
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href={`/inventory/${direction}/create`}>
                                <Plus /> Catat {title.toLowerCase()}
                            </Link>
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex lg:flex-wrap">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. dokumen, referensi, produk…" />
                    <SelectInput
                        className="lg:w-48"
                        value={f.source}
                        onChange={(source) => setF({ source })}
                        options={options.sources}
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
                    <SelectInput
                        className="lg:w-36"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={options.statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} aria-label="Dari" />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} aria-label="Sampai" />
                    </div>
                </div>
                {documents.data.length === 0 ? (
                    <EmptyState
                        icon={Icon}
                        title={`Belum ada ${title.toLowerCase()}`}
                        description={
                            isIn
                                ? 'Mulai dengan mencatat stok awal agar kartu stok dan HPP terbentuk.'
                                : 'Barang keluar karena penjualan akan tercatat otomatis dari modul penjualan.'
                        }
                        action={
                            can.create && (
                                <Button asChild>
                                    <Link href={`/inventory/${direction}/create${isIn ? '?source=opening' : ''}`}>
                                        <Plus /> {isIn ? 'Catat stok awal' : 'Catat barang keluar'}
                                    </Link>
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. dokumen</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Jenis</TableHead>
                                <TableHead className="hidden md:table-cell">Gudang</TableHead>
                                <TableHead className="hidden lg:table-cell">{isIn ? 'Supplier / pelanggan' : 'Referensi'}</TableHead>
                                <TableHead className="text-right">Barang</TableHead>
                                {can.view_cost && <TableHead className="hidden text-right sm:table-cell">Nilai</TableHead>}
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {documents.data.map((d) => (
                                <TableRow key={d.id} className="cursor-pointer" onClick={() => router.visit(`/inventory/${direction}/${d.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{d.number}</TableCell>
                                    <TableCell className="whitespace-nowrap">{date(d.date, 'short')}</TableCell>
                                    <TableCell>{d.source_label}</TableCell>
                                    <TableCell className="hidden md:table-cell">{d.warehouse}</TableCell>
                                    <TableCell className="text-muted-foreground hidden lg:table-cell">
                                        {(isIn ? d.partner : d.reference) ?? '—'}
                                    </TableCell>
                                    <TableCell className="tabular text-right">{d.items_count}</TableCell>
                                    {can.view_cost && (
                                        <TableCell className="tabular hidden text-right sm:table-cell">
                                            {d.status === 'draft' && !isIn ? '—' : rupiah(d.total)}
                                        </TableCell>
                                    )}
                                    <TableCell>
                                        <DocStatus status={d.status} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={documents} />
            </Panel>
        </AppLayout>
    );
}
