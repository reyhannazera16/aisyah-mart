import { CashChart } from '@/components/app/cash-chart';
import { Direction } from '@/components/app/inventory';
import { PageHeader, Panel } from '@/components/app/page';
import { VoucherSheet, type VoucherOptions } from '@/components/app/voucher-form';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { Head, Link } from '@inertiajs/react';
import { ArrowRightLeft, Banknote, Building, HandCoins, Landmark, Receipt, Smartphone, Wallet } from 'lucide-react';
import { useState } from 'react';

type Totals = { current: string; d30: string; d60: string; d90: string; over90: string; total: string };
interface Props {
    accounts: { id: number; code: string; name: string; type: string; balance: string; is_active: boolean }[];
    month: {
        in: string;
        out: string;
        series: { period: string; in: string; out: string }[];
        by_type: { direction: string; label: string; amount: string }[];
    };
    recent: {
        id: number;
        date: string;
        account: string;
        direction: string;
        type: string;
        amount: string;
        reference_number: string | null;
        description: string | null;
    }[];
    receivable: Totals;
    payable: Totals;
    pending: number;
    options: VoucherOptions;
    can: { create: boolean };
}
const icon = { cash: Banknote, bank: Landmark, ewallet: Smartphone } as Record<string, typeof Banknote>;

export default function FinanceIndex({ accounts, month, recent, receivable, payable, pending, options, can }: Props) {
    const [sheet, setSheet] = useState<string | null>(null);
    const total = accounts.reduce((s, a) => s + Number(a.balance), 0);
    const overdue = (t: Totals) => Number(t.d30) + Number(t.d60) + Number(t.d90) + Number(t.over90);

    return (
        <AppLayout breadcrumbs={[{ title: 'Keuangan', href: '/finance' }]}>
            <Head title="Keuangan" />
            <PageHeader
                icon={Wallet}
                title="Kas & bank"
                description="Posisi uang saat ini dan arus kas bulan berjalan. Laba (di laporan Laba Rugi) bisa berbeda dengan uang di kas karena ada penjualan kredit, hutang, dan stok."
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
            {pending > 0 && (
                <Link href="/finance/vouchers?status=pending" className="bg-warning/10 text-warning rounded-lg px-4 py-3 text-sm font-medium">
                    {pending} pengajuan biaya menunggu persetujuan →
                </Link>
            )}

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div className="bg-primary text-primary-foreground rounded-xl p-4">
                    <div className="text-sm opacity-80">Total kas & bank</div>
                    <div className="tabular mt-1 text-2xl font-semibold">{rupiah(total)}</div>
                    {can.create && accounts.every((a) => Number(a.balance) === 0) && (
                        <button type="button" onClick={() => setSheet('opening')} className="mt-2 text-xs underline">
                            Isi saldo awal kas
                        </button>
                    )}
                </div>
                {accounts.map((a) => {
                    const Icon = icon[a.type] ?? Building;
                    return (
                        <Link
                            key={a.id}
                            href={`/finance/cash/${a.id}`}
                            className="bg-card hover:border-primary rounded-xl border p-4 transition-colors"
                        >
                            <div className="text-muted-foreground flex items-center justify-between text-sm">
                                {a.name}
                                <Icon className="size-4" />
                            </div>
                            <div className={`tabular mt-1 text-xl font-semibold ${Number(a.balance) < 0 ? 'text-destructive' : ''}`}>
                                {rupiah(a.balance)}
                            </div>
                        </Link>
                    );
                })}
            </div>

            <div className="grid gap-4 lg:grid-cols-[1fr_340px]">
                <Panel
                    title="Arus kas bulan ini"
                    description={`Masuk ${rupiah(month.in)} · keluar ${rupiah(month.out)} · bersih ${rupiah(Number(month.in) - Number(month.out))}`}
                    actions={
                        <Link href="/accounting/cashflow" className="text-primary text-xs font-medium hover:underline">
                            Laporan arus kas
                        </Link>
                    }
                >
                    <div className="p-4">
                        <CashChart data={month.series} />
                    </div>
                    {month.by_type.length > 0 && (
                        <table className="w-full border-t text-sm">
                            <tbody className="divide-y">
                                {month.by_type.map((t) => (
                                    <tr key={t.direction + t.label}>
                                        <td className="px-4 py-1.5">
                                            <Direction direction={t.direction} label={t.label} />
                                        </td>
                                        <td className="tabular px-4 py-1.5 text-right">{rupiah(t.amount)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </Panel>
                <div className="flex flex-col gap-4">
                    <Link href="/finance/aging/receivable" className="bg-card hover:border-primary rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">Piutang pelanggan</div>
                        <div className="tabular text-xl font-semibold">{rupiah(receivable.total)}</div>
                        {overdue(receivable) > 0 && (
                            <div className="text-destructive text-xs">{rupiah(overdue(receivable))} sudah lewat jatuh tempo</div>
                        )}
                    </Link>
                    <Link href="/finance/aging/payable" className="bg-card hover:border-primary rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">Hutang ke supplier</div>
                        <div className="tabular text-xl font-semibold">{rupiah(payable.total)}</div>
                        {overdue(payable) > 0 && <div className="text-destructive text-xs">{rupiah(overdue(payable))} sudah lewat jatuh tempo</div>}
                    </Link>
                    <Panel title="Mutasi terakhir">
                        <ul className="divide-y text-sm">
                            {recent.length === 0 && <li className="text-muted-foreground px-4 py-4">Belum ada mutasi.</li>}
                            {recent.map((r) => (
                                <li key={r.id} className="flex items-center gap-2 px-4 py-2">
                                    <div className="min-w-0 flex-1">
                                        <div className="truncate">{r.description ?? r.reference_number}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {r.account} · {dateTime(r.date)}
                                        </div>
                                    </div>
                                    <span className={`tabular font-medium ${r.direction === 'in' ? 'text-success' : 'text-destructive'}`}>
                                        {r.direction === 'in' ? '+' : '−'}
                                        {rupiah(r.amount)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                </div>
            </div>
            <VoucherSheet type={sheet} onClose={() => setSheet(null)} options={options} />
        </AppLayout>
    );
}
