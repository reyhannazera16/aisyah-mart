import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, Plus, Truck } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    from: string | null;
    to: string | null;
    items_count: number;
    status: string;
    status_label: string;
}

export default function TransfersIndex({
    transfers,
    filters,
    statuses,
    can,
}: {
    transfers: Paginated<Row>;
    filters: { q: string; status: string };
    statuses: Option[];
    can: { create: boolean };
}) {
    const [f, setF] = useFilters(filters);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Transfer gudang', href: '/inventory/transfers' },
            ]}
        >
            <Head title="Transfer gudang" />
            <PageHeader
                icon={Truck}
                title="Transfer gudang"
                description="Pindahkan stok antar gudang melalui 5 tahap: pengajuan, persetujuan, pengiriman, penerimaan, dan rekonsiliasi selisih. Transfer tidak dihitung sebagai penjualan atau pembelian."
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/inventory/transfers/create">
                                <Plus /> Buat transfer
                            </Link>
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. transfer…" />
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
                {transfers.data.length === 0 ? (
                    <EmptyState
                        icon={Truck}
                        title="Belum ada transfer"
                        action={
                            can.create && (
                                <Button asChild>
                                    <Link href="/inventory/transfers/create">
                                        <Plus /> Buat transfer
                                    </Link>
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. transfer</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Rute</TableHead>
                                <TableHead className="text-right">Barang</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {transfers.data.map((t) => (
                                <TableRow key={t.id} className="cursor-pointer" onClick={() => router.visit(`/inventory/transfers/${t.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{t.number}</TableCell>
                                    <TableCell>{date(t.date, 'short')}</TableCell>
                                    <TableCell>
                                        <span className="inline-flex items-center gap-1.5">
                                            {t.from} <ArrowRight className="text-muted-foreground size-3.5" /> {t.to}
                                        </span>
                                    </TableCell>
                                    <TableCell className="tabular text-right">{t.items_count}</TableCell>
                                    <TableCell>
                                        <DocStatus status={t.status} label={t.status_label} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={transfers} />
            </Panel>
        </AppLayout>
    );
}
