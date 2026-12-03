const idr = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0, maximumFractionDigits: 0 });
const idrDecimal = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0, maximumFractionDigits: 2 });
const num = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 });
const compact = new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 });

type Num = number | string | null | undefined;

const toNumber = (v: Num): number | null => {
    if (v === null || v === undefined || v === '') return null;
    const n = typeof v === 'number' ? v : Number(v);
    return Number.isFinite(n) ? n : null;
};

/** Rp25.000.000 */
export function rupiah(value: Num, withDecimals = false): string {
    const n = toNumber(value);
    if (n === null) return '—';
    return (withDecimals ? idrDecimal : idr).format(n).replace(/\s/g, '');
}

/** Rp25,3 jt */
export function rupiahCompact(value: Num): string {
    const n = toNumber(value);
    if (n === null) return '—';
    return 'Rp' + compact.format(n);
}

export function number(value: Num): string {
    const n = toNumber(value);
    return n === null ? '—' : num.format(n);
}

export function percent(value: Num, digits = 1): string {
    const n = toNumber(value);
    return n === null ? '—' : `${n.toLocaleString('id-ID', { maximumFractionDigits: digits })}%`;
}

/** 29 November 2026 */
export function date(value: string | Date | null | undefined, style: 'long' | 'short' = 'long'): string {
    if (!value) return '—';
    const d = typeof value === 'string' ? new Date(value) : value;
    return d.toLocaleDateString(
        'id-ID',
        style === 'long' ? { day: 'numeric', month: 'long', year: 'numeric' } : { day: '2-digit', month: '2-digit', year: 'numeric' },
    );
}

/** 29 Nov 2026, 14.05 */
export function dateTime(value: string | Date | null | undefined): string {
    if (!value) return '—';
    const d = typeof value === 'string' ? new Date(value) : value;
    return d.toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

export function relativeTime(value: string | Date | null | undefined): string {
    if (!value) return '—';
    const d = typeof value === 'string' ? new Date(value) : value;
    const diff = (Date.now() - d.getTime()) / 1000;
    const rtf = new Intl.RelativeTimeFormat('id-ID', { numeric: 'auto' });
    if (diff < 60) return 'baru saja';
    if (diff < 3600) return rtf.format(-Math.floor(diff / 60), 'minute');
    if (diff < 86400) return rtf.format(-Math.floor(diff / 3600), 'hour');
    if (diff < 86400 * 7) return rtf.format(-Math.floor(diff / 86400), 'day');
    return dateTime(d);
}
