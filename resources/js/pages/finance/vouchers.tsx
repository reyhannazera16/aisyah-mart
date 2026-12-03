import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { VoucherSheet, type VoucherOptions } from '@/components/app/voucher-form';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, router } from '@inertiajs/react';
import { ArrowRightLeft, HandCoins, Receipt } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    number: string;
    type: string;
    type_label: string;
    date: string;
    amount: string;
    description: string;
    status: string;
    status_label: string;
    account: string;
    category: string | null;
    creator: string | null;
}
interface Props {
    vouchers: Paginated<Row>;
    summary: Record<string, string>;
    filters: { type: string; status: string; q: string; from: string; to: string };
    options: VoucherOptions & { types: Option[]; statuses: Option[] };
    can: { create: boolean };
}
const tone: Record<string, string> = { posted: 'posted', pending: 'requested', rejected: 'void', void: 'void' };

export default function Vouchers({ vouchers, summary, filters, options, can }: Props) {
    const [f, setF] = useFilters(filters);
    const [sheet, setSheet] = useState<string | null>(null);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: 'Biaya & kas lainnya', href: '/finance/vouchers' },
            ]}
        >
            <Head title="Biaya & kas lainnya" />
            <PageHeader
                icon={Receipt}
                title="Biaya & kas lainnya"
                description="Biaya operasional, pendapatan di luar penjualan, transfer antar kas, dan saldo awal. Semua tercatat otomatis ke jurnal."
                actions={
                    can.create && (
                        <>
                            <Button variant="outline" onClick={() => setSheet('transfer')}>
                                <ArrowRightLeft /> Transfer
                            </Button>
                            <Button variant="outline" onClick={() => setSheet('income')}>
                                <HandCoins /> Pendapatan lain
                            </Button>
                            <Button onClick={() => setSheet('expense')}>
                                <Receipt /> Catat biaya
                            </Button>
                        </>
                    )
                }
            />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {options.types.map((t) => (
                    <button
                        key={t.value}
                        type="button"
                        onClick={() => setF({ type: f.type === t.value ? '' : t.value })}
                        className={`bg-card rounded-xl border p-4 text-left ${f.type === t.value ? 'ring-primary ring-2' : ''}`}
                    >
                        <div className="text-muted-foreground text-sm">{t.label}</div>
                        <div className="tabular text-lg font-semibold">{rupiah(summary[t.value])}</div>
                    </button>
                ))}
            </div>
            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. voucher, keterangan…" />
                    <SelectInput
                        className="lg:w-52"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={options.statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} />
                    </div>
                </div>
                {vouchers.data.length === 0 ? (
                    <EmptyState icon={Receipt} title="Belum ada catatan" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No.</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Jenis</TableHead>
                                <TableHead>Keterangan</TableHead>
                                <TableHead>Akun</TableHead>
                                <TableHead className="text-right">Jumlah</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {vouchers.data.map((v) => (
                                <TableRow key={v.id} className="cursor-pointer" onClick={() => router.visit(`/finance/vouchers/${v.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{v.number}</TableCell>
                                    <TableCell>{date(v.date, 'short')}</TableCell>
                                    <TableCell>
                                        {v.type_label}
                                        {v.category && <div className="text-muted-foreground text-xs">{v.category}</div>}
                                    </TableCell>
                                    <TableCell className="max-w-xs truncate">{v.description}</TableCell>
                                    <TableCell className="text-sm">{v.account}</TableCell>
                                    <TableCell className="tabular text-right font-medium">{rupiah(v.amount)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={tone[v.status]} label={v.status_label} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={vouchers} />
            </Panel>
            <VoucherSheet type={sheet} onClose={() => setSheet(null)} options={options} />
        </AppLayout>
    );
}
