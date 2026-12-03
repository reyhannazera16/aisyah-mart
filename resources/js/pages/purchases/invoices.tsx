import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Paginated } from '@/types';
import { Head, router } from '@inertiajs/react';
import { FileText } from 'lucide-react';

interface Row {
    id: number;
    number: string;
    supplier_invoice_number: string | null;
    supplier: string;
    date: string;
    due_date: string | null;
    total: string;
    paid_amount: string;
    balance_due: string;
    payment_status: string;
}
const pay: Record<string, [string, string]> = { paid: ['Lunas', 'posted'], partial: ['Sebagian', 'requested'], unpaid: ['Belum bayar', 'void'] };

export default function Invoices({
    invoices,
    summary,
    filters,
}: {
    invoices: Paginated<Row>;
    summary: { payable: string; overdue: string; due_week: string };
    filters: { q: string; payment_status: string; overdue: string };
}) {
    const [f, setF] = useFilters(filters);
    const today = new Date().toISOString().slice(0, 10);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pembelian', href: '/purchases/orders' },
                { title: 'Faktur & hutang', href: '/purchases/invoices' },
            ]}
        >
            <Head title="Faktur & hutang" />
            <PageHeader
                icon={FileText}
                title="Faktur pembelian & hutang"
                description="Faktur dibuat otomatis saat barang diterima. Catat pembayaran ke supplier di sini."
            />
            <div className="grid gap-3 sm:grid-cols-3">
                <button type="button" onClick={() => setF({ overdue: '', payment_status: '' })} className="bg-card rounded-xl border p-4 text-left">
                    <div className="text-muted-foreground text-sm">Total hutang</div>
                    <div className="tabular text-xl font-semibold">{rupiah(summary.payable)}</div>
                </button>
                <button type="button" onClick={() => setF({ overdue: '1' })} className="bg-card rounded-xl border p-4 text-left">
                    <div className="text-muted-foreground text-sm">Sudah jatuh tempo</div>
                    <div className="tabular text-destructive text-xl font-semibold">{rupiah(summary.overdue)}</div>
                </button>
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">Jatuh tempo 7 hari ke depan</div>
                    <div className="tabular text-warning text-xl font-semibold">{rupiah(summary.due_week)}</div>
                </div>
            </div>
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. faktur, faktur supplier, supplier…" />
                    <SelectInput
                        className="sm:w-44"
                        value={f.payment_status}
                        onChange={(payment_status) => setF({ payment_status })}
                        options={[
                            { value: 'unpaid', label: 'Belum bayar' },
                            { value: 'partial', label: 'Sebagian' },
                            { value: 'paid', label: 'Lunas' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua"
                        placeholder="Status bayar"
                    />
                </div>
                {invoices.data.length === 0 ? (
                    <EmptyState icon={FileText} title="Tidak ada faktur" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. faktur</TableHead>
                                <TableHead>Supplier</TableHead>
                                <TableHead>Jatuh tempo</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                                <TableHead className="text-right">Sisa</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {invoices.data.map((i) => {
                                const late = Number(i.balance_due) > 0 && i.due_date && i.due_date.slice(0, 10) < today;
                                return (
                                    <TableRow key={i.id} className="cursor-pointer" onClick={() => router.visit(`/purchases/invoices/${i.id}`)}>
                                        <TableCell>
                                            <div className="font-mono text-xs font-medium">{i.number}</div>
                                            {i.supplier_invoice_number && (
                                                <div className="text-muted-foreground text-xs">{i.supplier_invoice_number}</div>
                                            )}
                                        </TableCell>
                                        <TableCell>{i.supplier}</TableCell>
                                        <TableCell className={cn(late && 'text-destructive font-medium')}>
                                            {i.due_date ? date(i.due_date, 'short') : '—'}
                                            {late && <div className="text-xs">terlambat</div>}
                                        </TableCell>
                                        <TableCell className="tabular text-right">{rupiah(i.total)}</TableCell>
                                        <TableCell className="tabular text-right font-medium">{rupiah(i.balance_due)}</TableCell>
                                        <TableCell>
                                            <DocStatus status={pay[i.payment_status][1]} label={pay[i.payment_status][0]} />
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={invoices} />
            </Panel>
        </AppLayout>
    );
}
