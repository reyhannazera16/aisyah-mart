import { PageHeader, Panel } from '@/components/app/page';
import { Change, PeriodFilter, SectionRows, TotalRow, type Section } from '@/components/app/report';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { Head } from '@inertiajs/react';
import { Lightbulb, TrendingUp } from 'lucide-react';

type PL = {
    gross_sales: Section;
    discounts: Section;
    returns: Section;
    net_sales: string;
    cogs: Section;
    gross_profit: string;
    operating_expenses: Section;
    admin_expenses: Section;
    other_expenses: Section;
    operating_profit: string;
    non_operating_income: Section;
    non_operating_expense: Section;
    net_profit: string;
    total_expenses: string;
};
interface Props {
    report: PL;
    previous: PL;
    explanation: string[];
    filters: { from: string; to: string };
    period_label: string;
    previous_label: string;
}

export default function ProfitLoss({ report: r, previous: p, explanation, filters, period_label, previous_label }: Props) {
    const margin = (v: string) => (Number(r.net_sales) ? ` (${((Number(v) / Number(r.net_sales)) * 100).toFixed(1)}%)` : '');
    const cards = [
        ['Penjualan bersih', r.net_sales, p.net_sales],
        ['Laba kotor', r.gross_profit, p.gross_profit],
        ['Total beban', r.total_expenses, p.total_expenses],
        ['Laba bersih', r.net_profit, p.net_profit],
    ];
    const s = { from: filters.from, to: filters.to };
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Laba rugi', href: '/accounting/profit-loss' },
            ]}
        >
            <Head title="Laba rugi" />
            <PageHeader
                icon={TrendingUp}
                title="Laporan laba rugi"
                description={period_label}
                actions={<PeriodFilter url="/accounting/profit-loss" {...filters} />}
            />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {cards.map(([l, v, pv]) => (
                    <div key={l} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">{l}</div>
                        <div className={`tabular mt-1 text-xl font-semibold ${l === 'Laba bersih' && Number(v) < 0 ? 'text-destructive' : ''}`}>
                            {rupiah(v)}
                        </div>
                        <div className="text-muted-foreground mt-1 flex items-center gap-2 text-xs">
                            <Change now={v} prev={pv} /> vs {rupiah(pv)}
                        </div>
                    </div>
                ))}
            </div>

            <div className="bg-accent/50 flex gap-3 rounded-xl border p-4 text-sm leading-relaxed">
                <Lightbulb className="text-primary mt-0.5 size-5 shrink-0" />
                <div className="grid gap-1">
                    {explanation.map((e, i) => (
                        <p key={i} className={i === explanation.length - 1 ? 'font-medium' : ''}>
                            {e}
                        </p>
                    ))}
                </div>
            </div>

            <Panel>
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[560px] text-sm">
                        <thead className="text-muted-foreground text-xs uppercase">
                            <tr className="border-b">
                                <th className="px-4 py-2 text-left">Keterangan</th>
                                <th className="px-4 py-2 text-right">Periode ini</th>
                                <th className="px-4 py-2 text-right">{previous_label}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <SectionRows title="Penjualan kotor" section={r.gross_sales} compare={p.gross_sales} {...s} />
                            <SectionRows title="Diskon penjualan" section={r.discounts} compare={p.discounts} sign="−" {...s} />
                            <SectionRows title="Retur penjualan" section={r.returns} compare={p.returns} sign="−" {...s} />
                            <TotalRow label="Penjualan bersih" value={r.net_sales} compare={p.net_sales} />
                            <SectionRows title="Harga pokok penjualan (HPP)" section={r.cogs} compare={p.cogs} sign="−" {...s} />
                            <TotalRow label={`Laba kotor${margin(r.gross_profit)}`} value={r.gross_profit} compare={p.gross_profit} tone />
                            <SectionRows title="Beban operasional" section={r.operating_expenses} compare={p.operating_expenses} sign="−" {...s} />
                            <SectionRows title="Beban administrasi" section={r.admin_expenses} compare={p.admin_expenses} sign="−" {...s} />
                            {r.other_expenses.accounts.length > 0 && (
                                <SectionRows title="Beban lainnya" section={r.other_expenses} compare={p.other_expenses} sign="−" {...s} />
                            )}
                            <TotalRow label="Laba bersih operasional" value={r.operating_profit} compare={p.operating_profit} tone />
                            <SectionRows
                                title="Pendapatan non-operasional"
                                section={r.non_operating_income}
                                compare={p.non_operating_income}
                                sign="+"
                                {...s}
                            />
                            <SectionRows
                                title="Beban non-operasional"
                                section={r.non_operating_expense}
                                compare={p.non_operating_expense}
                                sign="−"
                                {...s}
                            />
                            <TotalRow
                                label={`Laba bersih (net profit)${margin(r.net_profit)}`}
                                value={r.net_profit}
                                compare={p.net_profit}
                                strong
                                tone
                            />
                        </tbody>
                    </table>
                </div>
                <p className="text-muted-foreground border-t px-4 py-3 text-xs">
                    PPN keluaran tidak dihitung sebagai pendapatan. Nilai persediaan yang belum terjual tidak masuk HPP. Klik nama akun untuk melihat
                    rincian transaksinya.
                </p>
            </Panel>
        </AppLayout>
    );
}
