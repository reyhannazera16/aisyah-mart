import { DocStatus } from '@/components/app/inventory';
import { PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { Clock, Printer } from 'lucide-react';

interface Props {
    session: {
        id: number;
        number: string;
        status: string;
        opened_at: string;
        closed_at: string | null;
        opening_cash: string;
        expected_cash: string | null;
        counted_cash: string | null;
        difference: string | null;
        closing_note: string | null;
        user: { name: string };
        warehouse: { name: string };
        cash_account: { name: string };
        summary: { transactions: number; omzet: string; credit: string; voided: number; by_method: Record<string, string>; expected_cash: string };
    };
    sales: { id: number; number: string; date: string; total: string; status: string; payment_status: string; customer: { name: string } | null }[];
}

export default function PosSession({ session: s, sales }: Props) {
    const rows: [string, string, string?][] = [
        ['Kasir', s.user.name],
        ['Gudang', s.warehouse.name],
        ['Laci / akun kas', s.cash_account.name],
        ['Dibuka', dateTime(s.opened_at)],
        ['Ditutup', s.closed_at ? dateTime(s.closed_at) : 'Masih buka'],
        ['Jumlah transaksi', String(s.summary.transactions)],
        ['Transaksi dibatalkan', String(s.summary.voided)],
        ['Omzet', rupiah(s.summary.omzet)],
        ['Penjualan kredit', rupiah(s.summary.credit)],
        ...Object.entries(s.summary.by_method).map(([k, v]) => [`Diterima via ${k}`, rupiah(v)] as [string, string]),
        ['Modal awal', rupiah(s.opening_cash)],
        ['Uang tunai seharusnya', rupiah(s.expected_cash ?? s.summary.expected_cash)],
        ['Uang tunai dihitung', s.counted_cash ? rupiah(s.counted_cash) : '—'],
        [
            'Selisih',
            s.difference === null ? '—' : rupiah(s.difference),
            Number(s.difference) < 0 ? 'text-destructive font-semibold' : Number(s.difference) > 0 ? 'text-warning font-semibold' : '',
        ],
    ];
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Sesi kasir', href: '/pos/sessions' },
                { title: s.number, href: '#' },
            ]}
        >
            <Head title={s.number} />
            <PageHeader
                icon={Clock}
                title={`Laporan setoran ${s.number}`}
                description={
                    <DocStatus
                        status={s.status === 'open' ? 'requested' : 'posted'}
                        label={s.status === 'open' ? 'Sesi masih buka' : 'Sesi ditutup'}
                    />
                }
                actions={
                    <Button variant="outline" onClick={() => window.print()}>
                        <Printer /> Cetak setoran
                    </Button>
                }
            />
            <div className="grid gap-4 lg:grid-cols-[380px_1fr]">
                <Panel title="Ringkasan">
                    <dl className="divide-y text-sm">
                        {rows.map(([k, v, c]) => (
                            <div key={k} className="flex justify-between px-4 py-2">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd className={cn('tabular', c)}>{v}</dd>
                            </div>
                        ))}
                    </dl>
                    {s.closing_note && <p className="border-t px-4 py-2 text-sm">Catatan: {s.closing_note}</p>}
                </Panel>
                <Panel title="Transaksi">
                    <ul className="divide-y text-sm">
                        {sales.map((x) => (
                            <li key={x.id}>
                                <Link href={`/sales/${x.id}`} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-2">
                                    <span className="font-mono text-xs">{x.number}</span>
                                    <span className="text-muted-foreground flex-1 text-xs">
                                        {dateTime(x.date)} · {x.customer?.name ?? 'Umum'}
                                    </span>
                                    <span className={cn('tabular font-medium', x.status === 'void' && 'text-muted-foreground line-through')}>
                                        {rupiah(x.total)}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            </div>
        </AppLayout>
    );
}
