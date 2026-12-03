import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { FileSignature, Plus } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    customer: string;
    total: string;
    status: string;
    status_label: string;
    valid_until: string | null;
    expected_date: string | null;
}

export const orderTone: Record<string, string> = {
    pending: 'requested',
    draft: 'draft',
    sent: 'submitted',
    accepted: 'posted',
    rejected: 'void',
    open: 'in_transit',
    partial: 'requested',
    delivered: 'posted',
    closed: 'posted',
    cancelled: 'void',
};

export default function SalesOrders({
    kind,
    rows,
    filters,
    statuses,
    can,
}: {
    kind: 'quotation' | 'order';
    rows: Paginated<Row>;
    filters: { q: string; status: string };
    statuses: Option[];
    can: { create: boolean };
}) {
    const [f, setF] = useFilters(filters);
    const q = kind === 'quotation';
    const slug = q ? 'quotations' : 'orders';
    const title = q ? 'Penawaran' : 'Sales Order';
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title, href: `/sales-docs/${slug}` },
            ]}
        >
            <Head title={title} />
            <PageHeader
                icon={FileSignature}
                title={title}
                description={
                    q
                        ? 'Penawaran harga ke pelanggan. Jika disetujui, jadikan Sales Order tanpa mengetik ulang.'
                        : 'Pesanan pelanggan. Barang dikirim lewat Pengiriman (boleh bertahap), lalu ditagih dengan faktur.'
                }
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href={`/sales-docs/${slug}/create`}>
                                <Plus /> Buat {q ? 'penawaran' : 'Sales Order'}
                            </Link>
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(v) => setF({ q: v })} placeholder="Nomor atau pelanggan…" />
                    <SelectInput
                        className="sm:w-52"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={FileSignature} title={`Belum ada ${title.toLowerCase()}`} />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Pelanggan</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((o) => (
                                <TableRow key={o.id} className="cursor-pointer" onClick={() => router.visit(`/sales-orders/${o.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{o.number}</TableCell>
                                    <TableCell>
                                        {date(o.date, 'short')}
                                        {(o.valid_until || o.expected_date) && (
                                            <div className="text-muted-foreground text-xs">
                                                {q ? 'berlaku s/d ' : 'kirim '}
                                                {date((o.valid_until ?? o.expected_date) as string, 'short')}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>{o.customer}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(o.total)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={orderTone[o.status] ?? 'draft'} label={o.status_label} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>
        </AppLayout>
    );
}
