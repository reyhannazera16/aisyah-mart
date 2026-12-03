import { PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProductPicker } from '@/components/app/product-picker';
import { PeriodFilter } from '@/components/app/report';
import { ReportChart } from '@/components/app/report-chart';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { dateTime, date as fmtDate, number, percent, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, BarChart3, FileDown, FileSpreadsheet, FileText, Info, Printer, X } from 'lucide-react';
import { useMemo, useState } from 'react';

type ColType = 'text' | 'money' | 'qty' | 'int' | 'pct' | 'change' | 'date' | 'datetime' | 'level' | 'auto';
type Column = { key: string; label: string; type: ColType };
type Row = Record<string, string | number | null> & { _link?: string | null; _type?: ColType; sub?: string | null };

interface Props {
    report: {
        key: string;
        title: string;
        description: string;
        group: string;
        group_title: string;
        filters: string[];
        chart: string | null;
        no_period?: boolean;
        requires?: string;
    };
    result: {
        columns: Column[];
        rows: Row[];
        totals: Row;
        chart: { type: 'bar' | 'line'; x: string; y: string; y2?: string; limit?: number } | null;
        notes: string[];
    };
    filters: Record<string, string>;
    period: string;
    options: Record<string, Option[]>;
    can: { export: boolean };
}

const numeric: ColType[] = ['money', 'qty', 'int', 'pct', 'change', 'auto'];
const filterLabels: Record<string, string> = {
    branch: 'Cabang',
    warehouse: 'Gudang',
    customer: 'Pelanggan',
    supplier: 'Supplier',
    salesman: 'Salesman',
    channel: 'Channel',
    category: 'Kategori',
    brand: 'Merek',
    cash_account: 'Akun kas',
    terminal: 'Terminal kasir',
};

function Cell({ col, row }: { col: Column; row: Row }) {
    const v = row[col.key];
    const type = col.type === 'auto' ? (row._type ?? 'text') : col.type;
    if (v === null || v === undefined || v === '') return <span className="text-muted-foreground">–</span>;
    switch (type) {
        case 'money':
            return <>{rupiah(v)}</>;
        case 'qty':
        case 'int':
            return <>{number(v)}</>;
        case 'pct':
            return <>{percent(v)}</>;
        case 'change': {
            const n = Number(v);
            return (
                <span className={cn('font-medium', n >= 0 ? 'text-success' : 'text-destructive')}>
                    {n >= 0 ? '▲' : '▼'} {percent(Math.abs(n))}
                </span>
            );
        }
        case 'date':
            return <>{fmtDate(String(v), 'short')}</>;
        case 'datetime':
            return <>{dateTime(String(v))}</>;
        case 'level': {
            const tone = v === 'Tinggi' ? 'bg-destructive/10 text-destructive' : v === 'Sedang' ? 'bg-warning/15 text-warning' : 'bg-muted text-muted-foreground';
            return <span className={cn('rounded px-1.5 py-0.5 text-xs font-semibold', tone)}>{String(v)}</span>;
        }
        default:
            return (
                <>
                    {String(v)}
                    {col.key === 'label' && row.sub && <span className="text-muted-foreground ml-1 text-xs">{row.sub}</span>}
                </>
            );
    }
}

export default function ReportShow({ report, result, filters, period, options, can }: Props) {
    const url = `/reports/${report.key}`;
    const [sort, setSort] = useState<{ key: string; dir: 1 | -1 } | null>(null);
    const apply = (patch: Record<string, string>) =>
        router.get(url, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v !== '')), {
            preserveState: true,
            preserveScroll: true,
        });
    const query = new URLSearchParams(Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== ''))).toString();
    const used = report.filters.filter((f) => f in filterLabels);
    const hasFilters = used.some((f) => filters[f]) || !!filters.product;

    const rows = useMemo(() => {
        if (!sort) return result.rows;
        const col = result.columns.find((c) => c.key === sort.key);
        const isNum = col && numeric.includes(col.type);
        return [...result.rows].sort((a, b) => {
            const x = a[sort.key];
            const y = b[sort.key];
            const r = isNum ? Number(x ?? 0) - Number(y ?? 0) : String(x ?? '').localeCompare(String(y ?? ''), 'id');
            return r * sort.dir;
        });
    }, [result, sort]);

    const chart = result.chart;
    const chartRows = chart
        ? result.rows.slice(0, chart.limit ?? 31).map((r) => ({
              label: String(r[chart.x] ?? ''),
              a: Number(r[chart.y] ?? 0),
              b: chart.y2 && r[chart.y2] !== undefined ? Number(r[chart.y2]) : undefined,
              link: r._link ?? null,
          }))
        : [];
    const colLabel = (k?: string) => result.columns.find((c) => c.key === k)?.label;
    const isDay = report.key === 'sales-by-day';

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Laporan', href: '/reports' },
                { title: report.group_title, href: '/reports' },
                { title: report.title, href: url },
            ]}
        >
            <Head title={report.title} />
            <PageHeader
                icon={BarChart3}
                title={report.title}
                description={
                    <>
                        {report.description} <span className="text-foreground font-medium">{report.no_period ? 'Posisi saat ini.' : period}</span>
                    </>
                }
                actions={
                    can.export && (
                        <>
                            <Button size="sm" variant="outline" asChild>
                                <a href={`${url}/export/print?${query}`} target="_blank" rel="noreferrer">
                                    <Printer /> Cetak
                                </a>
                            </Button>
                            <Button size="sm" variant="outline" asChild>
                                <a href={`${url}/export/xlsx?${query}`}>
                                    <FileSpreadsheet /> Excel
                                </a>
                            </Button>
                            <Button size="sm" variant="outline" asChild>
                                <a href={`${url}/export/csv?${query}`}>
                                    <FileDown /> CSV
                                </a>
                            </Button>
                            <Button size="sm" variant="outline" asChild>
                                <a href={`${url}/export/pdf?${query}`}>
                                    <FileText /> PDF
                                </a>
                            </Button>
                        </>
                    )
                }
            />

            <Panel className="p-3 md:p-4">
                <div className="flex flex-col gap-3">
                    {!report.no_period && (
                        <PeriodFilter
                            print={false}
                            url={url}
                            from={filters.from}
                            to={filters.to}
                            extra={Object.fromEntries(Object.entries(filters).filter(([k, v]) => k !== 'from' && k !== 'to' && v !== ''))}
                        />
                    )}
                    {(used.length > 0 || report.filters.includes('product')) && (
                        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            {report.filters.includes('product') && (
                                <div className="flex items-center gap-2">
                                    {filters.product ? (
                                        <div className="bg-muted flex h-9 min-w-0 flex-1 items-center gap-2 rounded-md px-3 text-sm">
                                            <span className="truncate">{options.product?.[0]?.label ?? 'Produk'}</span>
                                            <button
                                                className="text-muted-foreground hover:text-foreground ml-auto"
                                                onClick={() => apply({ product: '' })}
                                                aria-label="Hapus filter produk"
                                            >
                                                <X className="size-4" />
                                            </button>
                                        </div>
                                    ) : (
                                        <ProductPicker label="Pilih produk" onPick={(p) => apply({ product: String(p.id) })} />
                                    )}
                                </div>
                            )}
                            {used.map((f) => (
                                <SelectInput
                                    key={f}
                                    value={filters[f] ?? ''}
                                    onChange={(v) => apply({ [f]: v })}
                                    options={options[f] ?? []}
                                    allowEmpty
                                    emptyLabel={`Semua ${filterLabels[f].toLowerCase()}`}
                                    placeholder={`Semua ${filterLabels[f].toLowerCase()}`}
                                />
                            ))}
                        </div>
                    )}
                    {hasFilters && (
                        <div>
                            <Button size="sm" variant="ghost" onClick={() => apply(Object.fromEntries([...used, 'product'].map((k) => [k, ''])))}>
                                <X /> Hapus filter
                            </Button>
                        </div>
                    )}
                </div>
            </Panel>

            {chart && chartRows.length > 1 && (
                <Panel
                    title={chartRows.length < result.rows.length ? `${chartRows.length} teratas` : 'Grafik'}
                    description="Arahkan kursor untuk melihat angka; klik untuk membuka rinciannya."
                >
                    <div className="p-3 md:p-4">
                        <ReportChart
                            rows={chartRows}
                            type={chart.type}
                            aLabel={colLabel(chart.y) ?? ''}
                            bLabel={chart.y2 ? colLabel(chart.y2) : undefined}
                            shortLabel={
                                isDay
                                    ? (l) => new Date(l).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' })
                                    : (l) => (l.length > 14 ? l.slice(0, 13) + '…' : l)
                            }
                        />
                    </div>
                </Panel>
            )}

            <Panel>
                {report.requires === 'product' && !filters.product ? (
                    <p className="text-muted-foreground px-4 py-12 text-center text-sm">Pilih produk di atas untuk melihat riwayat penjualannya.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    {result.columns.map((c) => {
                                        const active = sort?.key === c.key;
                                        return (
                                            <th
                                                key={c.key}
                                                className={cn(
                                                    'px-3 py-2 font-medium whitespace-nowrap',
                                                    numeric.includes(c.type) ? 'text-right' : 'text-left',
                                                )}
                                            >
                                                <button
                                                    className="hover:text-foreground inline-flex items-center gap-1"
                                                    onClick={() =>
                                                        setSort(
                                                            active && sort?.dir === -1
                                                                ? { key: c.key, dir: 1 }
                                                                : active
                                                                  ? null
                                                                  : { key: c.key, dir: -1 },
                                                        )
                                                    }
                                                >
                                                    {c.label}
                                                    {active && (sort?.dir === -1 ? <ArrowDown className="size-3" /> : <ArrowUp className="size-3" />)}
                                                </button>
                                            </th>
                                        );
                                    })}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rows.length === 0 && (
                                    <tr>
                                        <td colSpan={result.columns.length} className="text-muted-foreground px-4 py-12 text-center">
                                            Tidak ada data untuk filter ini.
                                        </td>
                                    </tr>
                                )}
                                {rows.map((r, i) => (
                                    <tr
                                        key={i}
                                        className={cn(r._link && 'hover:bg-muted/50 cursor-pointer')}
                                        onClick={(e) => r._link && !(e.target as HTMLElement).closest('a') && router.visit(r._link)}
                                    >
                                        {result.columns.map((c, ci) => (
                                            <td
                                                key={c.key}
                                                className={cn(
                                                    'px-3 py-2',
                                                    numeric.includes(c.type) ? 'tabular text-right whitespace-nowrap' : 'text-left',
                                                )}
                                            >
                                                {ci === 0 && r._link ? (
                                                    <Link href={r._link} className="hover:text-primary font-medium">
                                                        <Cell col={c} row={r} />
                                                    </Link>
                                                ) : (
                                                    <Cell col={c} row={r} />
                                                )}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                            {rows.length > 0 && Object.keys(result.totals).length > 0 && (
                                <tfoot className="border-t-2 font-semibold">
                                    <tr>
                                        {result.columns.map((c) => (
                                            <td
                                                key={c.key}
                                                className={cn('px-3 py-2.5', numeric.includes(c.type) ? 'tabular text-right whitespace-nowrap' : '')}
                                            >
                                                {result.totals[c.key] !== undefined && result.totals[c.key] !== null ? (
                                                    <Cell col={c} row={result.totals} />
                                                ) : (
                                                    ''
                                                )}
                                            </td>
                                        ))}
                                    </tr>
                                </tfoot>
                            )}
                        </table>
                    </div>
                )}
            </Panel>

            {result.notes.length > 0 && (
                <div className="text-muted-foreground flex gap-2 text-xs">
                    <Info className="mt-0.5 size-3.5 shrink-0" />
                    <div className="space-y-0.5">
                        {result.notes.map((n) => (
                            <p key={n}>{n}</p>
                        ))}
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
