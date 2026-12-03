import { EmptyState, PageHeader, Panel } from '@/components/app/page';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { CalendarClock } from 'lucide-react';

type Bucket = 'current' | 'd30' | 'd60' | 'd90' | 'over90';
interface Props {
    kind: 'receivable' | 'payable';
    as_of: string;
    report: {
        parties: ({ party: string; count: number; total: string } & Record<Bucket, string>)[];
        documents: {
            id: number;
            number: string;
            party: string;
            date: string;
            due_date: string;
            amount: string;
            bucket: Bucket;
            days_overdue: number;
        }[];
        totals: Record<Bucket | 'total', string>;
    };
}
const cols: [Bucket, string][] = [
    ['current', 'Belum jatuh tempo'],
    ['d30', '1–30 hari'],
    ['d60', '31–60 hari'],
    ['d90', '61–90 hari'],
    ['over90', '> 90 hari'],
];

export default function Aging({ kind, as_of, report }: Props) {
    const isAr = kind === 'receivable';
    const title = isAr ? 'Umur piutang' : 'Umur hutang';
    const url = (id: number) => (isAr ? `/sales/${id}` : `/purchases/invoices/${id}`);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title, href: '#' },
            ]}
        >
            <Head title={title} />
            <PageHeader
                icon={CalendarClock}
                title={title}
                description={
                    isAr
                        ? 'Tagihan pelanggan yang belum dibayar, dikelompokkan menurut lamanya lewat jatuh tempo. Prioritaskan penagihan kolom paling kanan.'
                        : 'Kewajiban ke supplier yang belum dibayar, menurut lamanya lewat jatuh tempo.'
                }
                actions={
                    <div className="flex items-center gap-2 text-sm">
                        Per tanggal{' '}
                        <Input
                            type="date"
                            className="h-9 w-40"
                            value={as_of}
                            onChange={(e) => router.get(`/finance/aging/${kind}`, { as_of: e.target.value }, { preserveState: true })}
                        />
                    </div>
                }
            />
            <div className="grid grid-cols-2 gap-3 md:grid-cols-6">
                {cols.map(([k, l]) => (
                    <div key={k} className="bg-card rounded-xl border p-3">
                        <div className="text-muted-foreground text-xs">{l}</div>
                        <div className={cn('tabular font-semibold', k !== 'current' && Number(report.totals[k]) > 0 && 'text-destructive')}>
                            {rupiah(report.totals[k])}
                        </div>
                    </div>
                ))}
                <div className="bg-primary text-primary-foreground rounded-xl p-3">
                    <div className="text-xs opacity-80">Total</div>
                    <div className="tabular font-semibold">{rupiah(report.totals.total)}</div>
                </div>
            </div>
            <Panel title={isAr ? 'Per pelanggan' : 'Per supplier'}>
                {report.parties.length === 0 ? (
                    <EmptyState icon={CalendarClock} title={isAr ? 'Tidak ada piutang' : 'Tidak ada hutang'} />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">{isAr ? 'Pelanggan' : 'Supplier'}</th>
                                    {cols.map(([k, l]) => (
                                        <th key={k} className="px-4 py-2 text-right">
                                            {l}
                                        </th>
                                    ))}
                                    <th className="px-4 py-2 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {report.parties.map((p) => (
                                    <tr key={p.party}>
                                        <td className="px-4 py-2 font-medium">
                                            {p.party}
                                            <div className="text-muted-foreground text-xs">{p.count} dokumen</div>
                                        </td>
                                        {cols.map(([k]) => (
                                            <td
                                                key={k}
                                                className={cn(
                                                    'tabular px-4 py-2 text-right',
                                                    k !== 'current' && Number(p[k]) > 0 && 'text-destructive',
                                                )}
                                            >
                                                {Number(p[k]) ? rupiah(p[k]) : '—'}
                                            </td>
                                        ))}
                                        <td className="tabular px-4 py-2 text-right font-semibold">{rupiah(p.total)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>
            {report.documents.length > 0 && (
                <Panel title="Dokumen terlama lewat jatuh tempo">
                    <ul className="divide-y text-sm">
                        {report.documents.slice(0, 50).map((d) => (
                            <li key={d.id}>
                                <Link href={url(d.id)} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-2">
                                    <span className="font-mono text-xs">{d.number}</span>
                                    <span className="flex-1">{d.party}</span>
                                    <span className="text-muted-foreground text-xs">jatuh tempo {date(d.due_date, 'short')}</span>
                                    <span
                                        className={cn(
                                            'w-24 text-right text-xs',
                                            d.days_overdue > 0 ? 'text-destructive font-medium' : 'text-muted-foreground',
                                        )}
                                    >
                                        {d.days_overdue > 0 ? `${d.days_overdue} hari lewat` : 'belum'}
                                    </span>
                                    <span className="tabular w-28 text-right font-medium">{rupiah(d.amount)}</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}
        </AppLayout>
    );
}
