import { rupiah, rupiahCompact } from '@/lib/format';
import { router } from '@inertiajs/react';
import { Bar, BarChart, CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

export type ChartRow = { label: string; a: number; b?: number; link?: string | null };

const tooltipStyle = { background: 'var(--popover)', border: '1px solid var(--border)', borderRadius: 8, fontSize: 12, color: 'var(--foreground)' };

/**
 * Grafik laporan: satu atau dua seri (palet tervalidasi --series-in / --series-out), satu sumbu rupiah,
 * legenda selalu tampil untuk 2 seri, tooltip per titik, klik batang/titik → drill-down ke transaksinya.
 */
export function ReportChart({
    rows,
    type,
    aLabel,
    bLabel,
    height = 260,
    shortLabel,
}: {
    rows: ChartRow[];
    type: 'bar' | 'line';
    aLabel: string;
    bLabel?: string;
    height?: number;
    shortLabel?: (l: string) => string;
}) {
    if (rows.length === 0) return null;
    const two = bLabel !== undefined && rows.some((r) => r.b !== undefined);
    const data = rows.map((r) => ({ ...r, x: shortLabel ? shortLabel(r.label) : r.label }));
    const go = (d: { payload?: ChartRow }) => d?.payload?.link && router.visit(d.payload.link);
    const names: Record<string, string> = { a: aLabel, b: bLabel ?? '' };
    const axis = { tickLine: false, axisLine: false, tick: { fontSize: 11, fill: 'var(--muted-foreground)' } };
    const common = {
        data,
        margin: { top: 4, right: 8, bottom: 0, left: 0 },
    };

    return (
        <div>
            {two && (
                <div className="text-muted-foreground mb-2 flex gap-4 text-xs" aria-hidden>
                    <span className="flex items-center gap-1.5">
                        <span className="size-2.5 rounded-sm" style={{ background: 'var(--series-in)' }} />
                        {aLabel}
                    </span>
                    <span className="flex items-center gap-1.5">
                        <span className="size-2.5 rounded-sm" style={{ background: 'var(--series-out)' }} />
                        {bLabel}
                    </span>
                </div>
            )}
            <ResponsiveContainer width="100%" height={height}>
                {type === 'line' ? (
                    <LineChart {...common}>
                        <CartesianGrid vertical={false} stroke="var(--border)" />
                        <XAxis dataKey="x" {...axis} interval="preserveStartEnd" minTickGap={16} />
                        <YAxis {...axis} width={60} tickFormatter={(v) => rupiahCompact(v)} />
                        <Tooltip contentStyle={tooltipStyle} formatter={(v, n) => [rupiah(Number(v ?? 0)), names[String(n)]]} />
                        <Line
                            dataKey="a"
                            name="a"
                            stroke="var(--series-in)"
                            strokeWidth={2}
                            dot={data.length <= 31 ? { r: 3 } : false}
                            activeDot={{ r: 5, onClick: (_, e) => go(e as never), cursor: 'pointer' }}
                        />
                        {two && <Line dataKey="b" name="b" stroke="var(--series-out)" strokeWidth={2} dot={data.length <= 31 ? { r: 3 } : false} />}
                    </LineChart>
                ) : (
                    <BarChart {...common} barGap={2} barCategoryGap="22%">
                        <CartesianGrid vertical={false} stroke="var(--border)" />
                        <XAxis dataKey="x" {...axis} interval={data.length > 12 ? 'preserveStartEnd' : 0} />
                        <YAxis {...axis} width={60} tickFormatter={(v) => rupiahCompact(v)} />
                        <Tooltip
                            cursor={{ fill: 'var(--muted)', opacity: 0.6 }}
                            contentStyle={tooltipStyle}
                            labelFormatter={(_, p) => (p?.[0]?.payload as ChartRow | undefined)?.label ?? ''}
                            formatter={(v, n) => [rupiah(Number(v ?? 0)), names[String(n)]]}
                        />
                        <Bar dataKey="a" name="a" fill="var(--series-in)" radius={[4, 4, 0, 0]} maxBarSize={32} cursor="pointer" onClick={go} />
                        {two && (
                            <Bar dataKey="b" name="b" fill="var(--series-out)" radius={[4, 4, 0, 0]} maxBarSize={32} cursor="pointer" onClick={go} />
                        )}
                    </BarChart>
                )}
            </ResponsiveContainer>
        </div>
    );
}
