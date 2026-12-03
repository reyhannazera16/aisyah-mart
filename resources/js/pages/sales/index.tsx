import { DocStatus, payLabel } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { debounce, useRealtime } from '@/lib/realtime';
import { type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { FilePlus2, ShoppingCart } from 'lucide-react';
import { useMemo } from 'react';

interface Row {
    id: number;
    number: string;
    date: string;
    source: string;
    customer: string;
    total: string;
    balance_due: string;
    gross_profit: string | null;
    payment_status: string;
    status: string;
    cashier: string | null;
    receipt: string | null;
}
interface Props {
    sales: Paginated<Row>;
    summary: { count: number; total: string | number; net: string | number; gross_profit: string | number | null; due: string | number };
    filters: { q: string; status: string; payment_status: string; source: string; from: string; to: string };
    can: { create: boolean; pos: boolean };
}

export default function SalesIndex({ sales, summary, filters, can }: Props) {
    useRealtime(
        ['sale.*'],
        useMemo(() => debounce(() => router.reload(), 800), []),
    );
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout breadcrumbs={[{ title: 'Penjualan', href: '/sales' }]}>
            <Head title="Penjualan" />
            <PageHeader
                icon={ShoppingCart}
                title="Penjualan"
                description="Semua transaksi kasir & invoice. Omzet, HPP, dan laba dihitung dari transaksi yang tidak dibatalkan."
                actions={
                    <>
                        {can.create && (
                            <Button variant="outline" asChild>
                                <Link href="/sales/create">
                                    <FilePlus2 /> Buat invoice
                                </Link>
                            </Button>
                        )}
                        {can.pos && (
                            <Button asChild>
                                <Link href="/pos">
                                    <ShoppingCart /> Buka kasir
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Card label="Jumlah transaksi" value={summary.count.toLocaleString('id-ID')} />
                <Card label="Omzet (termasuk PPN)" value={rupiah(summary.total)} />
                {summary.gross_profit !== null && <Card label="Laba kotor" value={rupiah(summary.gross_profit)} tone="text-success" />}
                <Card label="Belum dibayar (piutang)" value={rupiah(summary.due)} tone={Number(summary.due) > 0 ? 'text-warning' : ''} />
            </div>
            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex lg:flex-wrap">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. transaksi, resi, pelanggan…" />
                    <SelectInput
                        className="lg:w-36"
                        value={f.source}
                        onChange={(source) => setF({ source })}
                        options={[
                            { value: 'pos', label: 'Kasir' },
                            { value: 'invoice', label: 'Invoice' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua sumber"
                        placeholder="Sumber"
                    />
                    <SelectInput
                        className="lg:w-40"
                        value={f.payment_status}
                        onChange={(payment_status) => setF({ payment_status })}
                        options={[
                            { value: 'paid', label: 'Lunas' },
                            { value: 'partial', label: 'Bayar sebagian' },
                            { value: 'unpaid', label: 'Belum bayar' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua pembayaran"
                        placeholder="Pembayaran"
                    />
                    <SelectInput
                        className="lg:w-36"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={[
                            { value: 'posted', label: 'Aktif' },
                            { value: 'void', label: 'Dibatalkan' },
                        ]}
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
                {sales.data.length === 0 ? (
                    <EmptyState icon={ShoppingCart} title="Belum ada penjualan pada periode ini" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. transaksi</TableHead>
                                <TableHead>Waktu</TableHead>
                                <TableHead>Pelanggan</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                                {summary.gross_profit !== null && <TableHead className="hidden text-right md:table-cell">Laba kotor</TableHead>}
                                <TableHead>Pembayaran</TableHead>
                                <TableHead className="hidden lg:table-cell">Kasir</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {sales.data.map((s) => (
                                <TableRow key={s.id} className="cursor-pointer" onClick={() => router.visit(`/sales/${s.id}`)}>
                                    <TableCell>
                                        <div className="font-mono text-xs font-medium">{s.number}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {s.source === 'pos' ? 'Kasir' : 'Invoice'}
                                            {s.receipt ? ` · ${s.receipt}` : ''}
                                        </div>
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">{dateTime(s.date)}</TableCell>
                                    <TableCell>{s.customer}</TableCell>
                                    <TableCell className="tabular text-right font-medium">
                                        {rupiah(s.total)}
                                        {Number(s.balance_due) > 0 && s.status === 'posted' && (
                                            <div className="text-warning text-xs">sisa {rupiah(s.balance_due)}</div>
                                        )}
                                    </TableCell>
                                    {summary.gross_profit !== null && (
                                        <TableCell className="tabular hidden text-right md:table-cell">{rupiah(s.gross_profit)}</TableCell>
                                    )}
                                    <TableCell>
                                        {s.status === 'void' ? (
                                            <DocStatus status="void" label="Dibatalkan" />
                                        ) : (
                                            <DocStatus status={payLabel[s.payment_status][1]} label={payLabel[s.payment_status][0]} />
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground hidden text-xs lg:table-cell">{s.cashier}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={sales} />
            </Panel>
        </AppLayout>
    );
}

function Card({ label, value, tone }: { label: string; value: string; tone?: string }) {
    return (
        <div className="bg-card rounded-xl border p-4">
            <div className="text-muted-foreground text-sm">{label}</div>
            <div className={`tabular mt-1 text-xl font-semibold ${tone ?? ''}`}>{value}</div>
        </div>
    );
}
