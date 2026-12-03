/**
 * Printer thermal USB langsung dari browser (WebUSB — Chrome/Edge di komputer & Android).
 * Izinkan printer sekali lewat tombol "Hubungkan printer USB"; setelah itu printer dikenali otomatis
 * setiap kali dicolok, dan struk tercetak tanpa jendela dialog.
 */
import { emitDevice } from '@/lib/devices';

/* eslint-disable @typescript-eslint/no-explicit-any */
const usb = (): any => (typeof navigator !== 'undefined' ? (navigator as any).usb : undefined);
export const usbPrintSupported = () => !!usb();

// kelas USB "printer" + produsen printer struk yang umum (banyak printer murah memakai kelas vendor)
const FILTERS = [
    { classCode: 7 },
    ...[0x0416, 0x0483, 0x04b8, 0x0519, 0x0fe6, 0x154f, 0x1fc9, 0x28e9, 0x0dd4, 0x1504, 0x2730, 0x20d1, 0x1a86, 0x6868, 0x1659].map((vendorId) => ({
        vendorId,
    })),
];
let device: any = null;
const WIDTH_KEY = 'usb-printer-width';

const isPrinter = (d: any) =>
    d.configuration?.interfaces?.some((i: any) => i.alternates?.some((a: any) => a.interfaceClass === 7)) ||
    FILTERS.some((f) => 'vendorId' in f && f.vendorId === d.vendorId);

export function usbPrinterName(): string | null {
    return device ? device.productName || 'Printer USB' : null;
}
export const paperWidth = (): 32 | 48 => {
    try {
        return localStorage.getItem(WIDTH_KEY) === '58' ? 32 : 48;
    } catch {
        return 48;
    }
};
export function setPaper(mm: '58' | '80') {
    try {
        localStorage.setItem(WIDTH_KEY, mm);
    } catch {
        /* abaikan */
    }
}

/** Printer yang sudah pernah diizinkan langsung dipakai; printer yang dicolok kemudian dikenali otomatis. */
export async function initUsbPrinter(): Promise<string | null> {
    const u = usb();
    if (!u) return null;
    const list: any[] = await u.getDevices();
    device = list.find(isPrinter) ?? null;
    return usbPrinterName();
}
if (usb()) {
    usb().addEventListener('connect', (e: any) => {
        if (!isPrinter(e.device)) return;
        device = e.device;
        emitDevice({ kind: 'printer', action: 'added', name: usbPrinterName() ?? 'Printer USB', used: true });
    });
    usb().addEventListener('disconnect', (e: any) => {
        if (device && e.device === device) {
            emitDevice({ kind: 'printer', action: 'removed', name: device.productName || 'Printer USB' });
            device = null;
        }
    });
}

export async function requestUsbPrinter(): Promise<string | null> {
    const u = usb();
    if (!u) return null;
    try {
        device = await u.requestDevice({ filters: FILTERS });
        return usbPrinterName();
    } catch {
        return null;
    }
}

async function send(bytes: Uint8Array) {
    if (!device) throw new Error('Printer USB belum tersambung.');
    if (!device.opened) await device.open();
    if (device.configuration === null) await device.selectConfiguration(1);
    const iface = device.configuration.interfaces.find((i: any) =>
        i.alternates.some((a: any) => a.endpoints.some((e: any) => e.direction === 'out')),
    );
    if (!iface) throw new Error('Printer USB tidak punya jalur kirim data.');
    if (!iface.claimed) await device.claimInterface(iface.interfaceNumber);
    const ep = iface.alternates[0].endpoints.find((e: any) => e.direction === 'out');
    for (let i = 0; i < bytes.length; i += 4096) await device.transferOut(ep.endpointNumber, bytes.slice(i, i + 4096));
}
/* eslint-enable @typescript-eslint/no-explicit-any */

type Line = { t: string; b: boolean; a: 'L' | 'C' | 'R'; big: boolean };

/** Baris struk → perintah ESC/POS (teks, rata, tebal, potong kertas). */
function escpos(lines: Line[], drawer = false): Uint8Array {
    const out: number[] = [0x1b, 0x40, 0x1b, 0x74, 0x00];
    const enc = (s: string) => Array.from(s.normalize('NFKD').replace(/[^\x20-\x7e]/g, '')).map((c) => c.charCodeAt(0));
    for (const l of lines) {
        out.push(0x1b, 0x61, l.a === 'C' ? 1 : l.a === 'R' ? 2 : 0);
        out.push(0x1b, 0x45, l.b ? 1 : 0);
        out.push(0x1d, 0x21, l.big ? 0x11 : 0x00);
        out.push(...enc(l.t), 0x0a);
    }
    out.push(0x1b, 0x45, 0, 0x1d, 0x21, 0, 0x1b, 0x61, 0, 0x1b, 0x64, 4, 0x1d, 0x56, 0x42, 0x00);
    if (drawer) out.push(0x1b, 0x70, 0x00, 0x19, 0xfa);
    return new Uint8Array(out);
}

/** Cetak struk penjualan ke printer USB. url = alamat struk HTML (berisi /sales/{id}/print). */
export async function printSaleUsb(url: string): Promise<{ ok: boolean; error?: string }> {
    const m = url.match(/\/sales\/(\d+)\/print/);
    if (!m) return { ok: false, error: 'Alamat struk tidak dikenali.' };
    try {
        const res = await fetch(`/sales/${m[1]}/receipt-text?width=${paperWidth()}${url.includes('reprint') ? '&reprint=1' : ''}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!res.ok) throw new Error('Struk tidak bisa dimuat dari server.');
        const { lines } = (await res.json()) as { lines: Line[] };
        await send(escpos(lines));
        return { ok: true };
    } catch (e) {
        return { ok: false, error: (e as Error).message };
    }
}

export async function testUsbPrinter(): Promise<{ ok: boolean; error?: string }> {
    try {
        await send(
            escpos([
                { t: 'TES PRINTER', b: true, a: 'C', big: true },
                { t: 'Aisyah Mart', b: false, a: 'C', big: false },
                { t: new Date().toLocaleString('id-ID'), b: false, a: 'C', big: false },
            ]),
        );
        return { ok: true };
    } catch (e) {
        return { ok: false, error: (e as Error).message };
    }
}
