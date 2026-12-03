import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, router } from '@inertiajs/react';
import { Truck } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    customer: string;
    order: string;
    sale: string | null;
    status: string;
    status_label: string;
    tracking_number: string | null;
}

export default function Deliveries({
    rows,
    filters,
    statuses,
}: {
    rows: Paginated<Row>;
    filters: { q: string; status: string };
    statuses: Option[];
}) {
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title: 'Pengiriman', href: '/deliveries' },
            ]}
        >
            <Head title="Pengiriman" />
            <PageHeader
                icon={Truck}
                title="Pengiriman (Delivery Order)"
                description="Barang yang dikirim dari Sales Order. Yang berstatus “belum ditagih” perlu dibuatkan faktur."
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Nomor atau pelanggan…" />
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
                    <EmptyState icon={Truck} title="Belum ada pengiriman" description="Pengiriman dibuat dari halaman Sales Order." />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. DO</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Pelanggan</TableHead>
                                <TableHead>Sales Order</TableHead>
                                <TableHead>Faktur</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((d) => (
                                <TableRow key={d.id} className="cursor-pointer" onClick={() => router.visit(`/deliveries/${d.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{d.number}</TableCell>
                                    <TableCell>{date(d.date, 'short')}</TableCell>
                                    <TableCell>{d.customer}</TableCell>
                                    <TableCell className="font-mono text-xs">{d.order}</TableCell>
                                    <TableCell className="font-mono text-xs">{d.sale ?? '—'}</TableCell>
                                    <TableCell>
                                        <DocStatus
                                            status={d.status === 'invoiced' ? 'posted' : d.status === 'void' ? 'void' : 'submitted'}
                                            label={d.status_label}
                                        />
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
