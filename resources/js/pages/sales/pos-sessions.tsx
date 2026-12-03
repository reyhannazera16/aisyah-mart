import { DocStatus } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { debounce, useRealtime } from '@/lib/realtime';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Clock, Download, MonitorSmartphone } from 'lucide-react';
import { useMemo } from 'react';

interface Row {
    id: number;
    number: string;
    shift: number | null;
    user: string;
    warehouse: string;
    terminal: string | null;
    branch: string | null;
    opened_at: string;
    closed_at: string | null;
    opening_cash: string;
    expected_cash: string | null;
    counted_cash: string | null;
    difference: string | null;
    live_cash: string | null;
    status: string;
    omzet: string;
    received: string;
    count: number;
}
interface Props {
    sessions: Paginated<Row>;
    filters: { tab: 'active' | 'history'; terminal: string; from: string; to: string; q: string };
    totals: { sessions: number; trx: number; omzet: string; received: string; difference: string };
    terminals: Option[];
    can: { monitor: boolean; export: boolean };
}

/** Monitor kasir (sesi aktif) & rekap sesi kasir (riwayat) — seperti menu Kasir di Beecloud. */
export default function PosSessions({ sessions, filters, totals, terminals, can }: Props) {
    const [f, setF] = useFilters(filters);
    useRealtime(
        ['sale.*', 'session.*'],
        useMemo(() => debounce(() => router.reload(), 700), []),
    );
    const active = f.tab === 'active';
    const exportUrl = (format: string) =>
        `/reports/pos-sessions/export/${format}?from=${f.from}&to=${f.to}${f.terminal && f.terminal !== 'none' ? `&terminal=${f.terminal}` : ''}`;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title: 'Sesi kasir', href: '/pos/sessions' },
            ]}
        >
            <Head title="Sesi kasir" />
            <PageHeader
                icon={Clock}
                title={active ? 'Monitor kasir' : 'Rekap sesi kasir'}
                description="Setiap buka-tutup kasir (shift): terminal, cabang, omzet, uang diterima, dan selisih uang di laci."
                actions={
                    <>
                        {can.monitor && (
                            <Button variant="outline" asChild>
                                <Link href="/pos/terminals">
                                    <MonitorSmartphone /> Status terminal
                                </Link>
                            </Button>
                        )}
                        {can.export && !active && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button variant="outline">
                                        <Download /> Ekspor
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem asChild>
                                        <a href={exportUrl('xlsx')}>Excel (.xlsx)</a>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <a href={exportUrl('csv')}>CSV</a>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <a href={exportUrl('pdf')}>PDF</a>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <a href={exportUrl('print')} target="_blank" rel="noreferrer">
                                            Cetak
                                        </a>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </>
                }
            />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {[
                    [active ? 'Sesi sedang buka' : 'Jumlah sesi', String(totals.sessions)],
                    ['Transaksi', String(totals.trx)],
                    ['Omzet', rupiah(totals.omzet)],
                    ['Uang diterima (semua cara bayar)', rupiah(totals.received)],
                ].map(([label, value]) => (
                    <div key={label} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs sm:text-sm">{label}</div>
                        <div className="tabular mt-1 text-lg font-semibold sm:text-xl">{value}</div>
                    </div>
                ))}
            </div>

            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 lg:flex-row lg:items-center">
                    <Tabs value={f.tab} onValueChange={(v) => setF({ tab: v as 'active' | 'history' })}>
                        <TabsList>
                            <TabsTrigger value="active">Sesi aktif</TabsTrigger>
                            <TabsTrigger value="history">Riwayat sesi</TabsTrigger>
                        </TabsList>
                    </Tabs>
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. sesi atau nama kasir…" />
                    <SelectInput
                        className="lg:w-56"
                        value={f.terminal}
                        onChange={(terminal) => setF({ terminal })}
                        options={[...terminals, { value: 'none', label: 'Tanpa terminal' }]}
                        allowEmpty
                        emptyLabel="Semua terminal"
                        placeholder="Terminal kasir"
                    />
                    {!active && (
                        <div className="flex items-center gap-1.5">
                            <Input type="date" className="h-9 w-[9.5rem]" value={f.from} onChange={(e) => setF({ from: e.target.value })} />
                            <span className="text-muted-foreground text-sm">–</span>
                            <Input type="date" className="h-9 w-[9.5rem]" value={f.to} onChange={(e) => setF({ to: e.target.value })} />
                        </div>
                    )}
                </div>
                {sessions.data.length === 0 ? (
                    <EmptyState icon={Clock} title={active ? 'Tidak ada kasir yang sedang buka' : 'Belum ada sesi kasir pada periode ini'} />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. sesi</TableHead>
                                <TableHead>Terminal · cabang</TableHead>
                                <TableHead className="text-center">Shift</TableHead>
                                <TableHead>Kasir</TableHead>
                                <TableHead>Mulai – selesai</TableHead>
                                <TableHead className="text-right">Transaksi</TableHead>
                                <TableHead className="text-right">Omzet</TableHead>
                                <TableHead className="text-right">Uang diterima</TableHead>
                                <TableHead className="text-right">{active ? 'Tunai di laci (seharusnya)' : 'Selisih laci'}</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {sessions.data.map((s) => (
                                <TableRow key={s.id} className="cursor-pointer" onClick={() => router.visit(`/pos/sessions/${s.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{s.number}</TableCell>
                                    <TableCell>
                                        {s.terminal ?? <span className="text-muted-foreground">Tanpa terminal</span>}
                                        <div className="text-muted-foreground text-xs">{s.branch}</div>
                                    </TableCell>
                                    <TableCell className="tabular text-center">{s.shift ?? '—'}</TableCell>
                                    <TableCell>{s.user}</TableCell>
                                    <TableCell className="text-xs whitespace-nowrap">
                                        {dateTime(s.opened_at)}
                                        <br />
                                        {s.closed_at ? dateTime(s.closed_at) : <span className="text-primary font-medium">masih buka</span>}
                                    </TableCell>
                                    <TableCell className="tabular text-right">{s.count}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(s.omzet)}</TableCell>
                                    <TableCell className="tabular text-right font-medium">{rupiah(s.received)}</TableCell>
                                    {active ? (
                                        <TableCell className="tabular text-right">{s.live_cash === null ? '—' : rupiah(s.live_cash)}</TableCell>
                                    ) : (
                                        <TableCell
                                            className={cn(
                                                'tabular text-right',
                                                Number(s.difference) < 0 && 'text-destructive',
                                                Number(s.difference) > 0 && 'text-warning',
                                            )}
                                        >
                                            {s.difference === null ? '—' : rupiah(s.difference)}
                                        </TableCell>
                                    )}
                                    <TableCell>
                                        <DocStatus
                                            status={s.status === 'open' ? 'requested' : 'posted'}
                                            label={s.status === 'open' ? 'Buka' : 'Tutup'}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                {!active && sessions.data.length > 0 && (
                    <div className="text-muted-foreground flex flex-wrap justify-end gap-x-6 gap-y-1 border-t px-4 py-3 text-sm">
                        <span>
                            Total uang diterima <b className="text-foreground tabular">{rupiah(totals.received)}</b>
                        </span>
                        <span>
                            Total selisih laci{' '}
                            <b className={cn('tabular', Number(totals.difference) < 0 ? 'text-destructive' : 'text-foreground')}>
                                {rupiah(totals.difference)}
                            </b>
                        </span>
                    </div>
                )}
                <Pagination data={sessions} />
            </Panel>
        </AppLayout>
    );
}
