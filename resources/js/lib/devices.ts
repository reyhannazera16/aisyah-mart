/**
 * Kabar perangkat kasir (dicolok / dicabut): printer, scanner, monitor kedua.
 * Sumbernya: aplikasi desktop (martDesktop.onDevice), aplikasi Android & modul browser (event "mart-device").
 */
import { desktop } from '@/lib/desktop';

export type DeviceEvent = { kind: 'printer' | 'scanner' | 'display'; action: 'added' | 'removed'; name: string; used?: boolean };

export function emitDevice(d: DeviceEvent) {
    window.dispatchEvent(new CustomEvent('mart-device', { detail: d }));
}

export function onDevice(cb: (d: DeviceEvent) => void): () => void {
    const fn = (e: Event) => cb((e as CustomEvent<DeviceEvent>).detail);
    window.addEventListener('mart-device', fn);
    const off = desktop?.onDevice?.(cb);
    return () => {
        window.removeEventListener('mart-device', fn);
        off?.();
    };
}

export function deviceMessage(d: DeviceEvent): { text: string; ok: boolean } {
    const n = d.name ? ` "${d.name}"` : '';
    if (d.kind === 'printer')
        return d.action === 'added'
            ? { ok: true, text: `Printer${n} terdeteksi${d.used ? ' dan dipakai untuk struk' : ''}.` }
            : { ok: false, text: `Printer${n} terputus. Struk belum bisa dicetak sampai printer tersambung lagi.` };
    if (d.kind === 'scanner')
        return d.action === 'added' ? { ok: true, text: `Scanner${n} tersambung — siap dipakai.` } : { ok: false, text: `Scanner${n} terputus.` };
    return d.action === 'added'
        ? { ok: true, text: 'Monitor kedua terdeteksi — layar pelanggan ditampilkan.' }
        : { ok: false, text: 'Monitor kedua dilepas.' };
}

// ── Browser: monitor kedua (Window Management API, Chrome/Edge) ──
/* eslint-disable @typescript-eslint/no-explicit-any */
export const hasSecondScreen = () => typeof window !== 'undefined' && !!(window.screen as any).isExtended;

export function onScreensChange(cb: (extended: boolean) => void): () => void {
    const s = window.screen as any;
    if (!s.addEventListener) return () => undefined;
    const fn = () => cb(!!s.isExtended);
    s.addEventListener('change', fn);
    return () => s.removeEventListener('change', fn);
}

/** Buka layar pelanggan di monitor kedua (harus dari klik pengguna). */
export async function openCustomerDisplayWindow(): Promise<boolean> {
    let features = 'width=1024,height=640';
    try {
        if ('getScreenDetails' in window) {
            const details = await (window as any).getScreenDetails();
            const other =
                details.screens.find((sc: any) => !sc.isPrimary && sc !== details.currentScreen) ??
                details.screens.find((sc: any) => sc !== details.currentScreen);
            if (other) features = `left=${other.availLeft},top=${other.availTop},width=${other.availWidth},height=${other.availHeight}`;
        }
    } catch {
        /* izin ditolak — buka jendela biasa */
    }
    return !!window.open('/pos/display', 'layar-pelanggan', features);
}
/* eslint-enable @typescript-eslint/no-explicit-any */
