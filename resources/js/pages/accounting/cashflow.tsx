import { CashChart } from '@/components/app/cash-chart';
import { Direction } from '@/components/app/inventory';
import { PageHeader, Panel, SelectInput } from '@/components/app/page';
import { PeriodFilter } from '@/components/app/report';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { Head, router } from '@inertiajs/react';
import { Waves } from 'lucide-react';

interface Props {
    report: {
        opening: string;
        in: string;
        out: string;
        closing: string;
        by_type: { direction: string; label: string; amount: string }[];
        series: { period: string; in: string; out: string }[];
        accounts: { id: number; name: string }[];
    };
    filters: { from: string; to: string; group: string; cash_account_id: string };
}

export default function Cashflow({ report: r, filters }: Props) {
    const set = (patch: Partial<Props['filters']>) =>
        router.get('/accounting/cashflow', { ...filters, ...patch }, { preserveState: true, preserveScroll: true });
    const net = Number(r.in) - Number(r.out);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Arus kas', href: '#' },
            ]}
        >
            <Head title="Arus kas" />
            <PageHeader
                icon={Waves}
                title="Arus kas"
                description="Uang yang benar-benar masuk dan keluar. Penjualan kredit baru dihitung saat dibayar; transfer antar kas tidak dihitung."
                actions={
                    <PeriodFilter
                        url="/accounting/cashflow"
                        from={filters.from}
                        to={filters.to}
                        extra={{ group: filters.group, cash_account_id: filters.cash_account_id }}
                    />
                }
            />
            <div className="flex flex-wrap gap-2">
                <SelectInput
                    className="w-48"
                    value={filters.group}
                    onChange={(group) => set({ group })}
                    options={[
                        { value: 'day', label: 'Harian' },
                        { value: 'week', label: 'Mingguan' },
                        { value: 'month', label: 'Bulanan' },
                    ]}
                />
                <SelectInput
                    className="w-56"
                    value={filters.cash_account_id}
                    onChange={(cash_account_id) => set({ cash_account_id })}
                    options={r.accounts.map((a) => ({ value: String(a.id), label: a.name }))}
                    allowEmpty
                    emptyLabel="Semua akun kas & bank"
                />
            </div>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {[
                    ['Saldo awal', r.opening, ''],
                    ['Uang masuk', r.in, 'text-success'],
                    ['Uang keluar', r.out, 'text-destructive'],
                    ['Saldo akhir', r.closing, ''],
                ].map(([l, v, c]) => (
                    <div key={l} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">{l}</div>
                        <div className={`tabular text-xl font-semibold ${c}`}>{rupiah(v)}</div>
                    </div>
                ))}
            </div>
            <p className="bg-accent/50 rounded-lg px-4 py-3 text-sm">
                {net >= 0
                    ? `Kas bertambah ${rupiah(net)} pada periode ini.`
                    : `Kas berkurang ${rupiah(Math.abs(net))} pada periode ini — uang keluar lebih besar dari uang masuk.`}
            </p>
            <div className="grid gap-4 lg:grid-cols-[1fr_380px]">
                <Panel title="Masuk vs keluar">
                    <div className="p-4">
                        <CashChart data={r.series} height={280} />
                    </div>
                </Panel>
                <Panel title="Rincian per sumber">
                    <table className="w-full text-sm">
                        <tbody className="divide-y">
                            {r.by_type.length === 0 && (
                                <tr>
                                    <td className="text-muted-foreground px-4 py-4">Tidak ada mutasi.</td>
                                </tr>
                            )}
                            {r.by_type.map((t) => (
                                <tr key={t.direction + t.label}>
                                    <td className="px-4 py-2">
                                        <Direction direction={t.direction} label={t.label} />
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">{rupiah(t.amount)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </Panel>
            </div>
            <Panel title="Tabel per periode">
                <table className="w-full text-sm">
                    <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                        <tr>
                            <th className="px-4 py-2 text-left">Periode</th>
                            <th className="px-4 py-2 text-right">Masuk</th>
                            <th className="px-4 py-2 text-right">Keluar</th>
                            <th className="px-4 py-2 text-right">Bersih</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {r.series.map((s) => (
                            <tr key={s.period}>
                                <td className="px-4 py-1.5">{s.period}</td>
                                <td className="tabular px-4 py-1.5 text-right">{rupiah(s.in)}</td>
                                <td className="tabular px-4 py-1.5 text-right">{rupiah(s.out)}</td>
                                <td className="tabular px-4 py-1.5 text-right font-medium">{rupiah(Number(s.in) - Number(s.out))}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Panel>
        </AppLayout>
    );
}
