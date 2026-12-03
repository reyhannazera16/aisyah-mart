/**
 * Perubahan realtime antar perangkat (web, kasir desktop, kasir Android).
 * Satu pembaca per tab meminta /realtime?after=<posisi> tiap ±3 detik selama tab terlihat,
 * lalu meneruskan kejadian ke pelanggan (mis. layar kasir memperbarui stok & ringkasan sesi).
 * Tidak butuh server WebSocket — berjalan di hosting biasa.
 */
import { useEffect, useRef } from 'react';

export interface RealtimeEvent {
    id: number;
    type: 'sale.created' | 'sale.voided' | 'sale.paid' | 'session.opened' | 'session.closed' | 'stock.changed' | string;
    subject_id: number | null;
    payload: Record<string, unknown> & { device?: 'android' | 'desktop' | 'web' | null; by?: string | null };
    mine: boolean;
    at: string;
}
type Listener = (events: RealtimeEvent[]) => void;

const listeners = new Set<Listener>();
let cursor: number | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;
let failures = 0;
let running = false;

async function tick() {
    timer = null;
    if (!listeners.size) return;
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
        schedule(5000);
        return;
    }
    try {
        const res = await fetch(`/realtime${cursor === null ? '' : `?after=${cursor}`}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (!res.ok) throw new Error(String(res.status));
        const data = (await res.json()) as { cursor: number; events: RealtimeEvent[] };
        const first = cursor === null;
        cursor = data.cursor;
        failures = 0;
        if (!first && data.events.length) listeners.forEach((l) => l(data.events));
    } catch {
        failures++;
    }
    schedule(failures ? Math.min(30000, 3000 * 2 ** failures) : 3000);
}

function schedule(ms: number) {
    if (timer || !listeners.size) return;
    timer = setTimeout(tick, ms);
}

function start() {
    if (running) return;
    running = true;
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && listeners.size) {
            if (timer) clearTimeout(timer);
            timer = null;
            tick();
        }
    });
}

export function subscribeRealtime(fn: Listener): () => void {
    listeners.add(fn);
    start();
    schedule(cursor === null ? 0 : 3000);
    return () => {
        listeners.delete(fn);
        if (!listeners.size && timer) {
            clearTimeout(timer);
            timer = null;
        }
    };
}

/** Pakai di komponen: handler dipanggil dengan kejadian baru yang cocok dengan jenisnya. */
export function useRealtime(types: string[], handler: (events: RealtimeEvent[]) => void) {
    const ref = useRef(handler);
    ref.current = handler;
    const key = types.join(',');
    useEffect(() => {
        const wanted = new Set(key.split(','));
        return subscribeRealtime((events) => {
            const hit = events.filter((e) => wanted.has(e.type) || wanted.has(e.type.split('.')[0] + '.*'));
            if (hit.length) ref.current(hit);
        });
    }, [key]);
}

/** Tunda pemanggilan berulang (mis. muat ulang data) menjadi satu. */
export function debounce<T extends unknown[]>(fn: (...a: T) => void, ms = 600) {
    let t: ReturnType<typeof setTimeout> | undefined;
    return (...a: T) => {
        if (t) clearTimeout(t);
        t = setTimeout(() => fn(...a), ms);
    };
}

export const deviceLabel = (d?: string | null) => (d === 'android' ? 'HP Android' : d === 'desktop' ? 'aplikasi desktop' : 'browser');
