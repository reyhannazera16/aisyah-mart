import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ClipboardPen, Plus } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    needed_date: string | null;
    warehouse: string;
    items_count: number;
    creator: string | null;
    status: string;
    status_label: string;
}

export const prTone: Record<string, string> = {
    draft: 'draft',
    submitted: 'submitted',
    approved: 'in_transit',
    partial: 'requested',
    ordered: 'posted',
    rejected: 'void',
    cancelled: 'void',
};

export default function PurchaseRequests({
    rows,
    filters,
    statuses,
    can,
}: {
    rows: Paginated<Row>;
    filters: { q: string; status: string };
    statuses: Option[];
    can: { create: boolean };
}) {
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pembelian', href: '/purchases/orders' },
                { title: 'Permintaan pembelian', href: '/purchases/requests' },
            ]}
        >
            <Head title="Permintaan pembelian" />
            <PageHeader
                icon={ClipboardPen}
                title="Permintaan pembelian"
                description="Staf mengajukan kebutuhan barang, atasan menyetujui, lalu bagian pembelian menjadikannya PO per supplier."
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/purchases/requests/create">
                                <Plus /> Buat permintaan
                            </Link>
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Nomor permintaan…" />
                    <SelectInput
                        className="sm:w-56"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={ClipboardPen} title="Belum ada permintaan pembelian" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Gudang</TableHead>
                                <TableHead className="text-right">Barang</TableHead>
                                <TableHead>Diminta oleh</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id} className="cursor-pointer" onClick={() => router.visit(`/purchases/requests/${r.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{r.number}</TableCell>
                                    <TableCell>
                                        {date(r.date, 'short')}
                                        {r.needed_date && <div className="text-muted-foreground text-xs">butuh {date(r.needed_date, 'short')}</div>}
                                    </TableCell>
                                    <TableCell>{r.warehouse}</TableCell>
                                    <TableCell className="tabular text-right">{r.items_count}</TableCell>
                                    <TableCell>{r.creator ?? '—'}</TableCell>
                                    <TableCell>
                                        <DocStatus status={prTone[r.status] ?? 'draft'} label={r.status_label} />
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
