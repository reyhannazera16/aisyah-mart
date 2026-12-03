import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { Printer } from 'lucide-react';

/** Filter periode + pintasan (bulan ini, bulan lalu, tahun ini) + tombol cetak. */
export function PeriodFilter({
    url,
    from,
    to,
    extra = {},
    print = true,
}: {
    url: string;
    from: string;
    to: string;
    extra?: Record<string, string>;
    print?: boolean;
}) {
    const go = (f: string, t: string) => router.get(url, { ...extra, from: f, to: t }, { preserveState: true, preserveScroll: true });
    const iso = (d: Date) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    const now = new Date();
    const presets: [string, () => void][] = [
        ['Hari ini', () => go(iso(now), iso(now))],
        ['Bulan ini', () => go(iso(new Date(now.getFullYear(), now.getMonth(), 1)), iso(now))],
        ['Bulan lalu', () => go(iso(new Date(now.getFullYear(), now.getMonth() - 1, 1)), iso(new Date(now.getFullYear(), now.getMonth(), 0)))],
        ['Tahun ini', () => go(iso(new Date(now.getFullYear(), 0, 1)), iso(now))],
    ];
    return (
        <div className="flex flex-wrap items-center gap-2 print:hidden">
            {presets.map(([l, fn]) => (
                <Button key={l} size="sm" variant="ghost" onClick={fn}>
                    {l}
                </Button>
            ))}
            <Input type="date" className="h-9 w-36" value={from} onChange={(e) => go(e.target.value, to)} aria-label="Dari" />
            <span className="text-muted-foreground text-xs">s/d</span>
            <Input type="date" className="h-9 w-36" value={to} onChange={(e) => go(from, e.target.value)} aria-label="Sampai" />
            {print && (
                <Button size="sm" variant="outline" onClick={() => window.print()}>
                    <Printer /> Cetak
                </Button>
            )}
        </div>
    );
}

export type Section = { total: string; accounts: { id: number; code: string; name: string; amount: string }[] };

/** Baris laporan: judul kelompok, rincian akun (bisa diklik ke buku besar), dan total. */
export function SectionRows({
    title,
    section,
    sign = '',
    compare,
    from,
    to,
}: {
    title: string;
    section: Section;
    sign?: string;
    compare?: Section;
    from?: string;
    to?: string;
}) {
    return (
        <>
            <tr className="bg-muted/30">
                <td className="px-4 py-2 font-medium">{title}</td>
                <td className="tabular px-4 py-2 text-right font-medium">
                    {sign}
                    {rupiah(section.total)}
                </td>
                {compare && (
                    <td className="tabular text-muted-foreground px-4 py-2 text-right">
                        {sign}
                        {rupiah(compare.total)}
                    </td>
                )}
            </tr>
            {section.accounts.map((a) => (
                <tr key={a.id} className="text-muted-foreground">
                    <td className="py-1 pr-4 pl-8 text-sm">
                        <Link className="hover:text-primary" href={`/accounting/ledger?account_id=${a.id}${from ? `&from=${from}&to=${to}` : ''}`}>
                            {a.code} · {a.name}
                        </Link>
                    </td>
                    <td className="tabular px-4 py-1 text-right text-sm">{rupiah(a.amount)}</td>
                    {compare && (
                        <td className="tabular px-4 py-1 text-right text-sm">{rupiah(compare.accounts.find((x) => x.id === a.id)?.amount ?? 0)}</td>
                    )}
                </tr>
            ))}
        </>
    );
}

export function TotalRow({
    label,
    value,
    compare,
    strong,
    tone,
}: {
    label: string;
    value: string;
    compare?: string;
    strong?: boolean;
    tone?: boolean;
}) {
    const n = Number(value);
    return (
        <tr className={cn('border-t-2', strong && 'text-base')}>
            <td className={cn('px-4 py-2.5 font-semibold')}>{label}</td>
            <td className={cn('tabular px-4 py-2.5 text-right font-semibold', tone && (n < 0 ? 'text-destructive' : 'text-success'))}>
                {rupiah(value)}
            </td>
            {compare !== undefined && <td className="tabular text-muted-foreground px-4 py-2.5 text-right font-medium">{rupiah(compare)}</td>}
        </tr>
    );
}

export function Change({ now, prev }: { now: string; prev: string }) {
    const a = Number(now);
    const b = Number(prev);
    if (!b) return null;
    const pct = ((a - b) / Math.abs(b)) * 100;
    return (
        <span className={cn('text-xs font-medium', pct >= 0 ? 'text-success' : 'text-destructive')}>
            {pct >= 0 ? '▲' : '▼'} {Math.abs(pct).toFixed(1)}%
        </span>
    );
}
