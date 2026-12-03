import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { Plus, Undo2 } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    date: string;
    invoice: string | null;
    invoice_url: string;
    party: string | null;
    reason: string;
    items: number;
    total: string;
    settlement: string;
    user: string | null;
}
interface Props {
    type: 'sale' | 'purchase';
    rows: Paginated<Row>;
    filters: { q: string; settlement: string; from: string; to: string };
    total: string;
    settlements: Option[];
}

/** Daftar retur penjualan / pembelian. Retur baru dibuat dari halaman faktur asal (tombol Retur). */
export default function Returns({ type, rows, filters, total, settlements }: Props) {
    const sale = type === 'sale';
    const [f, setF] = useFilters(filters);
    const title = sale ? 'Retur penjualan' : 'Retur pembelian';

    return (
        <AppLayout
            breadcrumbs={[
                { title: sale ? 'Penjualan' : 'Pembelian', href: sale ? '/sales' : '/purchases/invoices' },
                { title, href: sale ? '/sales-returns' : '/purchase-returns' },
            ]}
        >
            <Head title={title} />
            <PageHeader
                icon={Undo2}
                title={title}
                description={
                    sale
                        ? 'Barang yang dikembalikan pelanggan. Untuk membuat retur, buka faktur penjualannya lalu tekan tombol Retur.'
                        : 'Barang yang dikembalikan ke supplier. Untuk membuat retur, buka faktur pembeliannya lalu tekan tombol Retur.'
                }
                actions={
                    <Button asChild>
                        <Link href={sale ? '/sales' : '/purchases/invoices'}>
                            <Plus /> Buat retur dari faktur
                        </Link>
                    </Button>
                }
            />
            <div className="bg-card rounded-xl border p-4">
                <div className="text-muted-foreground text-sm">Total nilai retur {f.from || f.to ? 'pada periode ini' : 'seluruhnya'}</div>
                <div className="tabular mt-1 text-xl font-semibold">{rupiah(total)}</div>
            </div>
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 lg:flex-row lg:items-center">
                    <SearchInput
                        value={f.q}
                        onChange={(q) => setF({ q })}
                        placeholder={`No. retur, faktur, alasan, atau ${sale ? 'pelanggan' : 'supplier'}…`}
                    />
                    <SelectInput
                        className="lg:w-48"
                        value={f.settlement}
                        onChange={(settlement) => setF({ settlement })}
                        options={settlements}
                        allowEmpty
                        emptyLabel="Semua penyelesaian"
                        placeholder="Penyelesaian"
                    />
                    <div className="flex items-center gap-1.5">
                        <Input type="date" className="h-9 w-[9.5rem]" value={f.from} onChange={(e) => setF({ from: e.target.value })} />
                        <span className="text-muted-foreground text-sm">–</span>
                        <Input type="date" className="h-9 w-[9.5rem]" value={f.to} onChange={(e) => setF({ to: e.target.value })} />
                    </div>
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={Undo2} title="Belum ada retur" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. retur</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Faktur asal</TableHead>
                                <TableHead>{sale ? 'Pelanggan' : 'Supplier'}</TableHead>
                                <TableHead>Alasan</TableHead>
                                <TableHead>Penyelesaian</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell className="font-mono text-xs font-medium">
                                        {r.number}
                                        <div className="text-muted-foreground font-sans">{r.items} barang</div>
                                    </TableCell>
                                    <TableCell className="text-xs whitespace-nowrap">{dateTime(r.date)}</TableCell>
                                    <TableCell>
                                        <Link href={r.invoice_url} className="text-primary font-mono text-xs hover:underline">
                                            {r.invoice}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{r.party}</TableCell>
                                    <TableCell className="max-w-56 truncate" title={r.reason}>
                                        {r.reason}
                                    </TableCell>
                                    <TableCell className="text-xs">
                                        {r.settlement}
                                        {r.user && <div className="text-muted-foreground">oleh {r.user}</div>}
                                    </TableCell>
                                    <TableCell className="tabular text-right font-medium">{rupiah(r.total)}</TableCell>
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
