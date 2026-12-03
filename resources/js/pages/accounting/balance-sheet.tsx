import { PageHeader, Panel } from '@/components/app/page';
import { SectionRows, TotalRow, type Section } from '@/components/app/report';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { Head, router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Printer, Scale } from 'lucide-react';

interface Props {
    report: {
        assets: Section;
        liabilities: Section;
        equity: Section;
        current_earnings: string;
        total_equity: string;
        total_liabilities_equity: string;
        balanced: boolean;
    };
    as_of: string;
}

export default function BalanceSheet({ report: r, as_of }: Props) {
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Neraca', href: '/accounting/balance-sheet' },
            ]}
        >
            <Head title="Neraca" />
            <PageHeader
                icon={Scale}
                title="Neraca"
                description={`Posisi harta, kewajiban, dan modal per ${date(as_of)}.`}
                actions={
                    <div className="flex items-center gap-2 print:hidden">
                        <Input
                            type="date"
                            className="h-9 w-40"
                            value={as_of}
                            onChange={(e) => router.get('/accounting/balance-sheet', { as_of: e.target.value }, { preserveState: true })}
                        />
                        <Button size="sm" variant="outline" onClick={() => window.print()}>
                            <Printer /> Cetak
                        </Button>
                    </div>
                }
            />
            <div
                className={`flex items-center gap-2 rounded-lg px-4 py-3 text-sm ${r.balanced ? 'bg-success/10 text-success' : 'bg-destructive/10 text-destructive'}`}
            >
                {r.balanced ? <CheckCircle2 className="size-4" /> : <AlertTriangle className="size-4" />}
                {r.balanced
                    ? `Seimbang: total aset ${rupiah(r.assets.total)} = kewajiban + ekuitas.`
                    : 'Neraca tidak seimbang — hubungi administrator.'}
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
                <Panel title="Aset (harta)">
                    <table className="w-full text-sm">
                        <tbody>
                            <SectionRows title="Aset" section={r.assets} />
                            <TotalRow label="Total aset" value={r.assets.total} strong />
                        </tbody>
                    </table>
                </Panel>
                <Panel title="Kewajiban & ekuitas">
                    <table className="w-full text-sm">
                        <tbody>
                            <SectionRows title="Kewajiban (hutang)" section={r.liabilities} />
                            <SectionRows title="Ekuitas (modal)" section={r.equity} />
                            <tr className="text-muted-foreground">
                                <td className="py-1 pr-4 pl-8">Laba berjalan (belum dibagi)</td>
                                <td className="tabular px-4 py-1 text-right">{rupiah(r.current_earnings)}</td>
                            </tr>
                            <TotalRow label="Total ekuitas" value={r.total_equity} />
                            <TotalRow label="Total kewajiban + ekuitas" value={r.total_liabilities_equity} strong />
                        </tbody>
                    </table>
                </Panel>
            </div>
        </AppLayout>
    );
}
