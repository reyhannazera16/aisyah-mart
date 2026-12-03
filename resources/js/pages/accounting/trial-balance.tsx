import { EmptyState, PageHeader, Panel } from '@/components/app/page';
import { PeriodFilter } from '@/components/app/report';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { Head, Link } from '@inertiajs/react';
import { CheckCircle2, ListChecks } from 'lucide-react';

interface Props {
    report: {
        rows: { id: number; code: string; name: string; opening: string; debit: string; credit: string; ending: string }[];
        total_debit: string;
        total_credit: string;
        ending_debit: string;
        ending_credit: string;
    };
    filters: { from: string; to: string };
}
const side = (v: string) => (Number(v) >= 0 ? [rupiah(v), ''] : ['', rupiah(Math.abs(Number(v)))]);

export default function TrialBalance({ report: r, filters }: Props) {
    const ok = r.total_debit === r.total_credit && r.ending_debit === r.ending_credit;
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Neraca saldo', href: '#' },
            ]}
        >
            <Head title="Neraca saldo" />
            <PageHeader
                icon={ListChecks}
                title="Neraca saldo"
                description="Saldo awal, mutasi, dan saldo akhir setiap akun. Total debit harus sama dengan total kredit."
                actions={<PeriodFilter url="/accounting/trial-balance" {...filters} />}
            />
            {ok && (
                <div className="bg-success/10 text-success flex items-center gap-2 rounded-lg px-4 py-3 text-sm">
                    <CheckCircle2 className="size-4" />
                    Seimbang — debit dan kredit sama.
                </div>
            )}
            <Panel>
                {r.rows.length === 0 ? (
                    <EmptyState icon={ListChecks} title="Belum ada jurnal" />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[860px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Akun</th>
                                    <th className="px-3 py-2 text-right">Saldo awal D</th>
                                    <th className="px-3 py-2 text-right">Saldo awal K</th>
                                    <th className="px-3 py-2 text-right">Mutasi D</th>
                                    <th className="px-3 py-2 text-right">Mutasi K</th>
                                    <th className="px-3 py-2 text-right">Saldo akhir D</th>
                                    <th className="px-3 py-2 text-right">Saldo akhir K</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {r.rows.map((x) => {
                                    const [od, oc] = side(x.opening);
                                    const [ed, ec] = side(x.ending);
                                    return (
                                        <tr key={x.id}>
                                            <td className="px-3 py-1.5">
                                                <Link
                                                    className="hover:text-primary"
                                                    href={`/accounting/ledger?account_id=${x.id}&from=${filters.from}&to=${filters.to}`}
                                                >
                                                    {x.code} · {x.name}
                                                </Link>
                                            </td>
                                            <td className="tabular text-muted-foreground px-3 py-1.5 text-right">{od}</td>
                                            <td className="tabular text-muted-foreground px-3 py-1.5 text-right">{oc}</td>
                                            <td className="tabular px-3 py-1.5 text-right">{Number(x.debit) ? rupiah(x.debit) : ''}</td>
                                            <td className="tabular px-3 py-1.5 text-right">{Number(x.credit) ? rupiah(x.credit) : ''}</td>
                                            <td className="tabular px-3 py-1.5 text-right font-medium">{ed}</td>
                                            <td className="tabular px-3 py-1.5 text-right font-medium">{ec}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                            <tfoot>
                                <tr className="border-t-2 font-semibold">
                                    <td className="px-3 py-2">Total</td>
                                    <td />
                                    <td />
                                    <td className="tabular px-3 py-2 text-right">{rupiah(r.total_debit)}</td>
                                    <td className="tabular px-3 py-2 text-right">{rupiah(r.total_credit)}</td>
                                    <td className="tabular px-3 py-2 text-right">{rupiah(r.ending_debit)}</td>
                                    <td className="tabular px-3 py-2 text-right">{rupiah(r.ending_credit)}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                )}
            </Panel>
        </AppLayout>
    );
}
