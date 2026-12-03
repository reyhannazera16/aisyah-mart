import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { ArrowDownLeft, ArrowUpRight } from 'lucide-react';
import { useRef } from 'react';

const tones: Record<string, string> = {
    draft: 'bg-muted text-muted-foreground',
    posted: 'bg-success/10 text-success',
    completed: 'bg-success/10 text-success',
    approved: 'bg-success/10 text-success',
    void: 'bg-destructive/10 text-destructive',
    cancelled: 'bg-destructive/10 text-destructive',
    rejected: 'bg-destructive/10 text-destructive',
    requested: 'bg-warning/10 text-warning',
    submitted: 'bg-warning/10 text-warning',
    received: 'bg-warning/10 text-warning',
    in_transit: 'bg-accent text-accent-foreground',
};

const labels: Record<string, string> = { draft: 'Draft', posted: 'Diposting', void: 'Dibatalkan' };

export function DocStatus({ status, label }: { status: string; label?: string }) {
    return (
        <span className={cn('inline-flex rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap', tones[status] ?? 'bg-muted')}>
            {label ?? labels[status] ?? status}
        </span>
    );
}

export function Direction({ direction, label }: { direction: 'in' | 'out' | string; label?: string }) {
    const isIn = direction === 'in';
    return (
        <span className={cn('inline-flex items-center gap-1 text-xs font-medium whitespace-nowrap', isIn ? 'text-success' : 'text-destructive')}>
            {isIn ? <ArrowDownLeft className="size-3.5" /> : <ArrowUpRight className="size-3.5" />}
            {label ?? (isIn ? 'Masuk' : 'Keluar')}
        </span>
    );
}

/** Format qty: tanpa desimal berlebih (10.0000 → 10, 2.5000 → 2,5). */
export function qty(v: string | number | null | undefined): string {
    if (v === null || v === undefined || v === '') return '—';
    const n = Number(v);
    return Number.isFinite(n) ? n.toLocaleString('id-ID', { maximumFractionDigits: 4 }) : '—';
}

/**
 * Kunci idempotensi per aksi: dikirim sebagai header agar klik ganda / retry tidak membuat transaksi dobel.
 * Panggil renew() setelah aksi berhasil agar aksi berikutnya memakai kunci baru.
 */
export function useIdempotency() {
    const key = useRef<string>(uuid());
    return {
        headers: () => ({ 'X-Idempotency-Key': key.current }),
        renew: () => {
            key.current = uuid();
        },
    };
}

/** Label & warna status pembayaran (penjualan / faktur). */
export const payLabel: Record<string, [string, string]> = {
    paid: ['Lunas', 'posted'],
    partial: ['Sebagian', 'requested'],
    unpaid: ['Belum bayar', 'void'],
};

/** Warna status resi. */
export const receiptTone = (s: string) =>
    ['completed', 'paid'].includes(s) ? 'posted' : ['cancelled', 'returned'].includes(s) ? 'void' : s === 'shipped' ? 'in_transit' : 'requested';

/** Warna status Purchase Order. */
export const poTone: Record<string, string> = {
    draft: 'draft',
    approved: 'in_transit',
    partial: 'requested',
    received: 'posted',
    closed: 'posted',
    cancelled: 'void',
};
