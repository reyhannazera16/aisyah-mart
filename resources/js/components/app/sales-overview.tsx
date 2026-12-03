import { EmptyState, Panel } from '@/components/app/page';
import { Change } from '@/components/app/report';
import { ReportChart } from '@/components/app/report-chart';
import { number, percent, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Link, router } from '@inertiajs/react';
import { BarChart3, Landmark, Lightbulb, ReceiptText, Truck } from 'lucide-react';

type Summary = Record<'trx' | 'net' | 'profit' | 'margin' | 'avg' | 'received' | 'receivable' | 'expenses' | 'net_profit' | 'cogs', string>;

export interface SalesData {
    range: string;
    ranges: Option[];
    from: string;
    to: string;
    period: string;
    prev_period: string;
    now: Summary;
    prev: Summary;
    series: { label: string; net: string; profit: string | null; link: string | null }[];
    series_kind: 'hour' | 'day';
    top_products: { label: string; qty: string; net: string; link: string }[];
    payments: { label: string; amount: string; share: string | null }[];
    cash: string;
    receivable: string;
    payable: string;
    explanation: string[];
}

function Kpi({
    label,
    value,
    prev,
    note,
    href,
    negative,
}: {
    label: string;
    value: string;
    prev?: string;
    note?: string;
    href: string;
    negative?: boolean;
}) {
    return (
        <Link href={href} className="bg-card hover:bg-muted/40 rounded-xl border p-4 transition-colors">
            <div className="text-muted-foreground text-sm">{label}</div>
            <div className={cn('tabular mt-1 text-2xl font-semibold', negative && Number(value) < 0 && 'text-destructive')}>{rupiah(value)}</div>
            <div className="text-muted-foreground mt-1 flex flex-wrap items-center gap-x-2 text-xs">
                {prev !== undefined && <Change now={value} prev={prev} />}
                {note && <span>{note}</span>}
            </div>
        </Link>
    );
}

/** Kinerja penjualan & laba di dashboard: periode terpilih vs periode sebelumnya, grafik, penjelasan, dan posisi uang. */
export function SalesOverview({ data }: { data: SalesData }) {
    const { now, prev } = data;
    const q = `from=${data.from}&to=${data.to}`;
    const empty = Number(now.trx) === 0 && data.series.length === 0;
    const showProfit = data.series.some((s) => s.profit !== null);

    return (
        <section className="space-y-4">
            <div className="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h2 className="font-semibold">Kinerja penjualan</h2>
                    <p className="text-muted-foreground text-xs">
                        {data.period} · dibanding {data.prev_period}
                    </p>
                </div>
                <div className="bg-muted inline-flex flex-wrap rounded-lg p-0.5" role="tablist" aria-label="Periode">
                    {data.ranges.map((r) => (
                        <button
                            key={r.value}
                            role="tab"
                            aria-selected={data.range === r.value}
                            onClick={() =>
                                router.get('/dashboard', { range: r.value }, { preserveScroll: true, preserveState: true, only: ['sales'] })
                            }
                            className={cn(
                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                data.range === r.value ? 'bg-background shadow-sm' : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {r.label}
                        </button>
                    ))}
                </div>
            </div>

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Kpi
                    label="Penjualan bersih"
                    value={now.net}
                    prev={prev.net}
                    note={`${number(now.trx)} transaksi`}
                    href={`/reports/sales-summary?${q}`}
                />
                <Kpi
                    label="Laba kotor"
                    value={now.profit}
                    prev={prev.profit}
                    note={`margin ${percent(now.margin)}`}
                    href={`/reports/sales-by-product?${q}`}
                />
                <Kpi
                    label="Laba bersih"
                    value={now.net_profit}
                    prev={prev.net_profit}
                    note={`biaya ${rupiah(now.expenses)}`}
                    href={`/accounting/profit-loss?${q}`}
                    negative
                />
                <Kpi
                    label="Rata-rata per transaksi"
                    value={now.avg}
                    prev={prev.avg}
                    note={`diterima ${rupiah(now.received)}`}
                    href={`/reports/sales-by-invoice?${q}`}
                />
            </div>

            <div className="grid gap-4 lg:grid-cols-3">
                <Panel
                    className="lg:col-span-2"
                    title={data.series_kind === 'hour' ? 'Penjualan per jam' : 'Penjualan per hari'}
                    description="Klik batang/titik untuk melihat transaksinya."
                    actions={
                        <Link
                            href={`/reports/${data.series_kind === 'hour' ? 'sales-by-hour' : 'sales-by-day'}?${q}`}
                            className="text-primary text-xs font-medium hover:underline"
                        >
                            Laporan lengkap
                        </Link>
                    }
                >
                    <div className="p-3 md:p-4">
                        {empty ? (
                            <EmptyState
                                icon={BarChart3}
                                title="Belum ada penjualan pada periode ini"
                                description="Grafik muncul otomatis dari transaksi kasir & invoice."
                            />
                        ) : (
                            <ReportChart
                                type={data.series_kind === 'day' && data.series.length > 1 ? 'line' : 'bar'}
                                rows={data.series.map((s) => ({
                                    label: s.label,
                                    a: Number(s.net),
                                    b: showProfit && s.profit !== null ? Number(s.profit) : undefined,
                                    link: s.link,
                                }))}
                                aLabel="Penjualan bersih"
                                bLabel={showProfit ? 'Laba kotor' : undefined}
                                height={240}
                                shortLabel={
                                    data.series_kind === 'day'
                                        ? (l) => new Date(l).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' })
                                        : (l) => l.slice(0, 5)
                                }
                            />
                        )}
                    </div>
                </Panel>
                <Panel title="Posisi uang" description={`Per ${data.period.split(' – ').pop()}`}>
                    <ul className="divide-y">
                        {[
                            { label: 'Kas & bank', value: data.cash, href: '/finance', icon: Landmark, note: 'Saldo semua akun kas' },
                            {
                                label: 'Piutang pelanggan',
                                value: data.receivable,
                                href: '/finance/aging/receivable',
                                icon: ReceiptText,
                                note: 'Belum dibayar pelanggan',
                            },
                            {
                                label: 'Hutang ke supplier',
                                value: data.payable,
                                href: '/finance/aging/payable',
                                icon: Truck,
                                note: 'Belum dibayar ke supplier',
                            },
                        ].map((r) => (
                            <li key={r.label}>
                                <Link href={r.href} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-3">
                                    <div className="bg-accent text-accent-foreground flex size-8 shrink-0 items-center justify-center rounded-lg">
                                        <r.icon className="size-4" />
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <div className="text-sm font-medium">{r.label}</div>
                                        <div className="text-muted-foreground text-xs">{r.note}</div>
                                    </div>
                                    <div className="tabular text-sm font-semibold">{rupiah(r.value)}</div>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            </div>

            <div className="bg-accent/40 flex gap-3 rounded-xl border p-4">
                <Lightbulb className="text-primary mt-0.5 size-5 shrink-0" />
                <div className="space-y-1 text-sm">
                    <p className="font-medium">Artinya untuk bisnis Anda</p>
                    {data.explanation.map((l) => (
                        <p key={l} className="text-muted-foreground">
                            {l}
                        </p>
                    ))}
                </div>
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <Panel
                    title="Produk terlaris"
                    actions={
                        <Link href={`/reports/sales-by-product?${q}`} className="text-primary text-xs font-medium hover:underline">
                            Semua produk
                        </Link>
                    }
                >
                    {data.top_products.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-8 text-center text-sm">Belum ada produk terjual.</p>
                    ) : (
                        <ol className="divide-y">
                            {data.top_products.map((p, i) => (
                                <li key={p.link}>
                                    <Link href={p.link} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-2.5">
                                        <span className="text-muted-foreground tabular w-4 text-xs">{i + 1}</span>
                                        <span className="min-w-0 flex-1 truncate text-sm">{p.label}</span>
                                        <span className="text-muted-foreground tabular text-xs">{number(p.qty)} terjual</span>
                                        <span className="tabular w-28 text-right text-sm font-medium">{rupiah(p.net)}</span>
                                    </Link>
                                </li>
                            ))}
                        </ol>
                    )}
                </Panel>
                <Panel
                    title="Cara pembayaran"
                    actions={
                        <Link href={`/reports/sales-by-payment?${q}`} className="text-primary text-xs font-medium hover:underline">
                            Rincian
                        </Link>
                    }
                >
                    {data.payments.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-8 text-center text-sm">Belum ada pembayaran diterima.</p>
                    ) : (
                        <ul className="space-y-3 p-4">
                            {data.payments.map((p) => (
                                <li key={p.label}>
                                    <div className="flex justify-between text-sm">
                                        <span>{p.label}</span>
                                        <span className="tabular font-medium">
                                            {rupiah(p.amount)} <span className="text-muted-foreground text-xs font-normal">· {percent(p.share)}</span>
                                        </span>
                                    </div>
                                    <div className="bg-muted mt-1 h-1.5 overflow-hidden rounded-full">
                                        <div
                                            className="h-full rounded-full"
                                            style={{ width: `${Number(p.share ?? 0)}%`, background: 'var(--series-in)' }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </section>
    );
}
