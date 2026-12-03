import { DocStatus, receiptTone } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ReceiptText, ScanLine } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    status: string;
    status_label: string;
    courier: string | null;
    tracking_number: string | null;
    sale_id: number;
    sale_number: string;
    date: string;
    customer: string;
    total: string;
    updated_at: string;
}

export default function Receipts({
    receipts,
    filters,
    statuses,
}: {
    receipts: Paginated<Row>;
    filters: { q: string; status: string };
    statuses: Option[];
}) {
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout breadcrumbs={[{ title: 'Resi & invoice', href: '/receipts' }]}>
            <Head title="Resi" />
            <PageHeader
                icon={ReceiptText}
                title="Resi & pelacakan"
                description="Setiap transaksi punya resi unik dengan QR code. Status berubah otomatis (lunas, batal, retur) atau manual (diproses, dikemas, dikirim), dan semua perubahan tercatat."
                actions={
                    <Button asChild>
                        <Link href="/receipts/scan">
                            <ScanLine /> Scan resi
                        </Link>
                    </Button>
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. resi, invoice, resi kurir, pelanggan…" />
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
                {receipts.data.length === 0 ? (
                    <EmptyState icon={ReceiptText} title="Belum ada resi" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. resi</TableHead>
                                <TableHead>Transaksi</TableHead>
                                <TableHead>Pelanggan</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                                <TableHead>Pengiriman</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {receipts.data.map((r) => (
                                <TableRow key={r.id} className="cursor-pointer" onClick={() => router.visit(`/sales/${r.sale_id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{r.number}</TableCell>
                                    <TableCell>
                                        <div className="font-mono text-xs">{r.sale_number}</div>
                                        <div className="text-muted-foreground text-xs">{dateTime(r.date)}</div>
                                    </TableCell>
                                    <TableCell>{r.customer}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.total)}</TableCell>
                                    <TableCell className="text-xs">{r.tracking_number ? `${r.courier ?? ''} ${r.tracking_number}` : '—'}</TableCell>
                                    <TableCell>
                                        <DocStatus status={receiptTone(r.status)} label={r.status_label} />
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
