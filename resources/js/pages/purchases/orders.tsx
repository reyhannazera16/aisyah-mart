import { DocStatus, poTone } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ClipboardList, Plus } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    expected_date: string | null;
    supplier: string;
    total: string;
    status: string;
    status_label: string;
    items_count: number;
}
export default function Orders({
    orders,
    filters,
    statuses,
    can,
}: {
    orders: Paginated<Row>;
    filters: { q: string; status: string };
    statuses: Option[];
    can: { create: boolean };
}) {
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pembelian', href: '/purchases/orders' },
                { title: 'Purchase Order', href: '/purchases/orders' },
            ]}
        >
            <Head title="Purchase Order" />
            <PageHeader
                icon={ClipboardList}
                title="Purchase Order"
                description="Pesanan barang ke supplier. Setelah disetujui, barang bisa diterima sekaligus atau bertahap."
                actions={
                    can.create && (
                        <>
                            <Button variant="outline" asChild>
                                <Link href="/purchases/receipts/create">Terima tanpa PO</Link>
                            </Button>
                            <Button asChild>
                                <Link href="/purchases/orders/create">
                                    <Plus /> Buat PO
                                </Link>
                            </Button>
                        </>
                    )
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. PO atau supplier…" />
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
                {orders.data.length === 0 ? (
                    <EmptyState
                        icon={ClipboardList}
                        title="Belum ada PO"
                        action={
                            can.create && (
                                <Button asChild>
                                    <Link href="/purchases/orders/create">
                                        <Plus /> Buat PO
                                    </Link>
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. PO</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Supplier</TableHead>
                                <TableHead className="text-right">Barang</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {orders.data.map((o) => (
                                <TableRow key={o.id} className="cursor-pointer" onClick={() => router.visit(`/purchases/orders/${o.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{o.number}</TableCell>
                                    <TableCell>
                                        {date(o.date, 'short')}
                                        {o.expected_date && (
                                            <div className="text-muted-foreground text-xs">tiba {date(o.expected_date, 'short')}</div>
                                        )}
                                    </TableCell>
                                    <TableCell>{o.supplier}</TableCell>
                                    <TableCell className="tabular text-right">{o.items_count}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(o.total)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={poTone[o.status]} label={o.status_label} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={orders} />
            </Panel>
        </AppLayout>
    );
}
