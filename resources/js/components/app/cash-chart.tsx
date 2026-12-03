import { rupiah, rupiahCompact } from '@/lib/format';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type Point = { period: string; in: string; out: string };

const label = (p: string) =>
    /^\d{4}-\d{2}$/.test(p)
        ? new Date(p + '-01').toLocaleDateString('id-ID', { month: 'short', year: '2-digit' })
        : new Date(p).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });

/**
 * Uang masuk vs keluar per periode. Dua seri (palet tervalidasi, token --series-in/--series-out),
 * legenda selalu tampil, tooltip per periode, grid samar.
 */
export function CashChart({ data, height = 240 }: { data: Point[]; height?: number }) {
    const rows = data.map((d) => ({ period: label(d.period), in: Number(d.in), out: Number(d.out) }));
    if (rows.length === 0) return <p className="text-muted-foreground py-10 text-center text-sm">Belum ada mutasi kas pada periode ini.</p>;
    return (
        <div>
            <div className="text-muted-foreground mb-2 flex gap-4 text-xs" aria-hidden>
                <span className="flex items-center gap-1.5">
                    <span className="size-2.5 rounded-sm" style={{ background: 'var(--series-in)' }} />
                    Uang masuk
                </span>
                <span className="flex items-center gap-1.5">
                    <span className="size-2.5 rounded-sm" style={{ background: 'var(--series-out)' }} />
                    Uang keluar
                </span>
            </div>
            <ResponsiveContainer width="100%" height={height}>
                <BarChart data={rows} barGap={2} barCategoryGap="24%" margin={{ top: 4, right: 4, bottom: 0, left: 0 }}>
                    <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="0" />
                    <XAxis
                        dataKey="period"
                        tickLine={false}
                        axisLine={false}
                        tick={{ fontSize: 11, fill: 'var(--muted-foreground)' }}
                        interval="preserveStartEnd"
                    />
                    <YAxis
                        tickLine={false}
                        axisLine={false}
                        width={56}
                        tick={{ fontSize: 11, fill: 'var(--muted-foreground)' }}
                        tickFormatter={(v) => rupiahCompact(v)}
                    />
                    <Tooltip
                        cursor={{ fill: 'var(--muted)', opacity: 0.6 }}
                        contentStyle={{
                            background: 'var(--popover)',
                            border: '1px solid var(--border)',
                            borderRadius: 8,
                            fontSize: 12,
                            color: 'var(--foreground)',
                        }}
                        formatter={(v, name) => [rupiah(Number(v ?? 0)), name === 'in' ? 'Uang masuk' : 'Uang keluar']}
                    />
                    <Bar dataKey="in" name="in" fill="var(--series-in)" radius={[4, 4, 0, 0]} maxBarSize={28} />
                    <Bar dataKey="out" name="out" fill="var(--series-out)" radius={[4, 4, 0, 0]} maxBarSize={28} />
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}
