import { PageHeader, Panel } from '@/components/app/page';
import { PeriodFilter } from '@/components/app/report';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { Head } from '@inertiajs/react';
import { Percent } from 'lucide-react';

type Row = { date: string; debit: string; credit: string; number: string; reference_number: string | null; description: string };
interface Props {
    summary: { output: string; input: string; payable: string };
    output: Row[];
    input: Row[];
    filters: { from: string; to: string };
}

function Rows({ title, rows, credit }: { title: string; rows: Row[]; credit: boolean }) {
    return (
        <Panel title={title}>
            <table className="w-full text-sm">
                <tbody className="divide-y">
                    {rows.length === 0 && (
                        <tr>
                            <td className="text-muted-foreground px-4 py-4">Tidak ada transaksi.</td>
                        </tr>
                    )}
                    {rows.map((r, i) => {
                        const amt = credit ? Number(r.credit) - Number(r.debit) : Number(r.debit) - Number(r.credit);
                        return (
                            <tr key={i}>
                                <td className="px-4 py-1.5 whitespace-nowrap">{date(r.date, 'short')}</td>
                                <td className="px-4 py-1.5">
                                    {r.description}
                                    <div className="text-muted-foreground font-mono text-xs">{r.reference_number}</div>
                                </td>
                                <td className={`tabular px-4 py-1.5 text-right ${amt < 0 ? 'text-destructive' : ''}`}>{rupiah(amt)}</td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </Panel>
    );
}

export default function Tax({ summary, output, input, filters }: Props) {
    const pay = Number(summary.payable);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'PPN', href: '#' },
            ]}
        >
            <Head title="Laporan PPN" />
            <PageHeader
                icon={Percent}
                title="Laporan PPN"
                description="PPN keluaran (dipungut dari pelanggan) adalah titipan negara, bukan pendapatan. PPN masukan (dibayar ke supplier) dapat dikreditkan."
                actions={<PeriodFilter url="/accounting/tax" {...filters} />}
            />
            <div className="grid gap-3 sm:grid-cols-3">
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">PPN keluaran</div>
                    <div className="tabular text-xl font-semibold">{rupiah(summary.output)}</div>
                </div>
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">PPN masukan</div>
                    <div className="tabular text-xl font-semibold">{rupiah(summary.input)}</div>
                </div>
                <div className="bg-primary text-primary-foreground rounded-xl p-4">
                    <div className="text-sm opacity-80">{pay >= 0 ? 'PPN kurang bayar (disetor)' : 'PPN lebih bayar'}</div>
                    <div className="tabular text-xl font-semibold">{rupiah(Math.abs(pay))}</div>
                </div>
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
                <Rows title="Riwayat PPN keluaran" rows={output} credit />
                <Rows title="Riwayat PPN masukan" rows={input} credit={false} />
            </div>
        </AppLayout>
    );
}
