import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { PackageCheck, Plus } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    supplier: string;
    po: string | null;
    warehouse: string;
    items_count: number;
    invoice_id: number | null;
    invoice: string | null;
    total: string | null;
    status: string;
}

export default function GoodsReceipts({ receipts, filters, can }: { receipts: Paginated<Row>; filters: { q: string }; can: { create: boolean } }) {
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pembelian', href: '/purchases/orders' },
                { title: 'Penerimaan barang', href: '/purchases/receipts' },
            ]}
        >
            <Head title="Penerimaan barang" />
            <PageHeader
                icon={PackageCheck}
                title="Penerimaan barang"
                description="Setiap penerimaan menambah stok, memperbarui HPP, dan otomatis membuat faktur pembelian (hutang)."
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/purchases/receipts/create">
                                <Plus /> Terima barang
                            </Link>
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="border-b p-3">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. penerimaan, surat jalan, supplier…" />
                </div>
                {receipts.data.length === 0 ? (
                    <EmptyState icon={PackageCheck} title="Belum ada penerimaan barang" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No.</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Supplier</TableHead>
                                <TableHead>PO</TableHead>
                                <TableHead>Faktur</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {receipts.data.map((r) => (
                                <TableRow
                                    key={r.id}
                                    className="cursor-pointer"
                                    onClick={() => r.invoice_id && router.visit(`/purchases/invoices/${r.invoice_id}`)}
                                >
                                    <TableCell className="font-mono text-xs font-medium">{r.number}</TableCell>
                                    <TableCell>{dateTime(r.date)}</TableCell>
                                    <TableCell>{r.supplier}</TableCell>
                                    <TableCell className="font-mono text-xs">{r.po ?? '—'}</TableCell>
                                    <TableCell className="font-mono text-xs">{r.invoice}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.total)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={r.status} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={receipts} />
            </Panel>
        </AppLayout>
    );
}
