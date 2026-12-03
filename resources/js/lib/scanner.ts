/**
 * Pembaca scanner universal untuk kasir. Mendukung semua jenis alat yang umum dipakai toko:
 *
 *  1. Keyboard wedge (mode HID keyboard) — USB kabel, wireless 2.4 GHz, Bluetooth HID. Kode "diketik" sangat cepat
 *     lalu Enter/Tab. Dideteksi dari kecepatan ketikan, bahkan saat kursor tidak berada di kolom scan.
 *  2. Serial / COM — RS-232, USB virtual COM (CDC), Bluetooth SPP. Dibaca lewat Web Serial.
 *  3. USB HID POS (usage page 0x8C, "HID POS barcode scanner") — dibaca lewat WebHID.
 *  4. Kamera (webcam / kamera HP / tablet) — dibaca lewat ZXing (EAN, UPC, Code128, Code39, QR, dll.).
 *
 * Di aplikasi desktop Aisyah Mart, scanner COM & HID tersambung otomatis (izin diberikan aplikasi).
 * Di browser biasa (Chrome/Edge), tekan "Hubungkan" sekali — browser mengingat izinnya.
 */

export type ScanSource = 'keyboard' | 'serial' | 'hid' | 'camera' | 'native';
type Listener = (code: string, source: ScanSource) => void;

const listeners = new Set<Listener>();
export function onScan(fn: Listener): () => void {
    listeners.add(fn);
    return () => listeners.delete(fn);
}
function emit(raw: string, source: ScanSource) {
    // buang karakter kontrol & awalan AIM (]E0, ]C1, …) yang dikirim sebagian scanner
    const code = Array.from(raw)
        .filter((c) => c.charCodeAt(0) >= 0x20 && c.charCodeAt(0) !== 0x7f)
        .join('')
        .replace(/^\][A-Za-z]\d/, '')
        .trim();
    if (code.length >= 3) listeners.forEach((l) => l(code, source));
}

/**
 * Pemindai kamera bawaan aplikasi kasir Android: setiap barcode dikirim sebagai event `mart-native-scan`
 * (tidak butuh https, beda dengan kamera browser).
 */
export function attachNativeScan(): () => void {
    const fn = (e: Event) => emit(String((e as CustomEvent<string>).detail ?? ''), 'native');
    window.addEventListener('mart-native-scan', fn);
    return () => window.removeEventListener('mart-native-scan', fn);
}

// ── 1. Keyboard wedge ──
const isEditable = (el: Element | null) =>
    !!el &&
    (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement || (el as HTMLElement).isContentEditable);

let kbAttached = false;
/**
 * Menangkap scan dari scanner keyboard saat fokus tidak di kolom isian (mis. setelah klik tombol/produk).
 * Ketikan manusia (> ~50 md antar tombol) diabaikan, jadi pintasan F2/F9 dll. tetap berfungsi.
 */
export function attachKeyboardWedge(): () => void {
    if (kbAttached) return () => undefined;
    kbAttached = true;
    let buf = '';
    let last = 0;
    let fastKeys = 0;
    let timer: ReturnType<typeof setTimeout> | null = null;
    const flush = () => {
        if (buf.length >= 4 && fastKeys >= buf.length - 2) emit(buf, 'keyboard');
        buf = '';
        fastKeys = 0;
    };
    const onKey = (e: KeyboardEvent) => {
        if (isEditable(document.activeElement) || e.ctrlKey || e.altKey || e.metaKey) return;
        const now = performance.now();
        const gap = now - last;
        last = now;
        if (e.key === 'Enter' || e.key === 'Tab') {
            if (buf.length >= 4) {
                e.preventDefault();
                e.stopPropagation();
            }
            if (timer) clearTimeout(timer);
            flush();
            return;
        }
        if (e.key.length !== 1) return;
        if (gap > 120) {
            buf = '';
            fastKeys = 0;
        } else if (gap < 50) fastKeys++;
        buf += e.key;
        if (timer) clearTimeout(timer);
        // scanner tanpa sufiks Enter: anggap selesai setelah 100 md hening
        timer = setTimeout(flush, 100);
    };
    window.addEventListener('keydown', onKey, true);
    return () => {
        window.removeEventListener('keydown', onKey, true);
        kbAttached = false;
    };
}

// ── 2. Serial / COM ──
/* eslint-disable @typescript-eslint/no-explicit-any */
const nav = navigator as any;
export const serialSupported = () => typeof navigator !== 'undefined' && 'serial' in navigator;
export const hidSupported = () => typeof navigator !== 'undefined' && 'hid' in navigator;

const openSerial = new Set<any>();
async function readSerial(port: any, baudRate: number) {
    if (openSerial.has(port)) return;
    try {
        await port.open({ baudRate });
    } catch {
        return; // dipakai aplikasi lain / dicabut
    }
    openSerial.add(port);
    const decoder = new TextDecoder();
    let buf = '';
    try {
        while (port.readable) {
            const reader = port.readable.getReader();
            try {
                for (;;) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buf += decoder.decode(value, { stream: true });
                    const parts = buf.split(/[\r\n]+/);
                    buf = parts.pop() ?? '';
                    parts.forEach((p) => emit(p, 'serial'));
                }
            } finally {
                reader.releaseLock();
            }
        }
    } catch {
        /* port terputus */
    } finally {
        openSerial.delete(port);
        try {
            await port.close();
        } catch {
            /* sudah tertutup */
        }
    }
}

/** Sambungkan semua port serial yang sudah diizinkan (otomatis di aplikasi desktop). */
export async function connectSerialPorts(baudRate = 9600): Promise<string[]> {
    if (!serialSupported()) return [];
    const ports: any[] = await nav.serial.getPorts();
    ports.forEach((p) => readSerial(p, baudRate));
    return ports.map((p, i) => {
        const info = p.getInfo?.() ?? {};
        return info.usbVendorId ? `COM USB ${info.usbVendorId.toString(16)}:${(info.usbProductId ?? 0).toString(16)}` : `COM ${i + 1}`;
    });
}

/** Pilih port serial baru (browser menampilkan daftar; di desktop dipilih otomatis). Harus dari klik pengguna. */
export async function requestSerialPort(baudRate = 9600): Promise<boolean> {
    if (!serialSupported()) return false;
    try {
        const port = await nav.serial.requestPort();
        readSerial(port, baudRate);
        return true;
    } catch {
        return false;
    }
}

// ── 3. USB HID POS ──
const HID_POS = 0x8c;
const openHid = new Set<any>();
function decodeHidReport(data: DataView): string {
    const bytes = new Uint8Array(data.buffer, data.byteOffset, data.byteLength);
    // Laporan "Scanned Data": [panjang][3 byte simbologi][data…]; bila tidak sesuai, ambil karakter cetak saja
    const len = bytes[0];
    const body = len > 0 && len + 4 <= bytes.length + 1 ? bytes.slice(4, 4 + len) : bytes;
    return Array.from(body)
        .filter((b) => b >= 0x20 && b < 0x7f)
        .map((b) => String.fromCharCode(b))
        .join('');
}
async function readHid(device: any) {
    if (openHid.has(device)) return;
    try {
        if (!device.opened) await device.open();
    } catch {
        return;
    }
    openHid.add(device);
    device.addEventListener('inputreport', (e: any) => emit(decodeHidReport(e.data), 'hid'));
}
const isPosScanner = (d: any) => (d.collections ?? []).some((c: any) => c.usagePage === HID_POS);

export async function connectHidScanners(): Promise<string[]> {
    if (!hidSupported()) return [];
    const devices: any[] = (await nav.hid.getDevices()).filter(isPosScanner);
    devices.forEach(readHid);
    return devices.map((d) => d.productName || 'Scanner HID');
}

export async function requestHidScanner(): Promise<boolean> {
    if (!hidSupported()) return false;
    try {
        const devices: any[] = await nav.hid.requestDevice({ filters: [{ usagePage: HID_POS }] });
        devices.forEach(readHid);
        return devices.length > 0;
    } catch {
        return false;
    }
}

if (typeof navigator !== 'undefined') {
    // scanner yang dicolok ulang tersambung lagi otomatis
    const note = (action: 'added' | 'removed', name: string) =>
        window.dispatchEvent(new CustomEvent('mart-device', { detail: { kind: 'scanner', action, name } }));
    nav.serial?.addEventListener?.('connect', (e: any) => {
        readSerial(e.target ?? e.port, 9600);
        note('added', 'COM');
    });
    nav.serial?.addEventListener?.('disconnect', () => note('removed', 'COM'));
    nav.hid?.addEventListener?.('connect', (e: any) => {
        if (!isPosScanner(e.device)) return;
        readHid(e.device);
        note('added', e.device.productName || 'HID');
    });
    nav.hid?.addEventListener?.('disconnect', (e: any) => isPosScanner(e.device) && note('removed', e.device.productName || 'HID'));
}
/* eslint-enable @typescript-eslint/no-explicit-any */

// ── 4. Kamera ──
export async function startCameraScan(video: HTMLVideoElement, onCode: (code: string) => void, deviceId?: string): Promise<() => void> {
    const { BrowserMultiFormatReader } = await import('@zxing/browser');
    const reader = new BrowserMultiFormatReader(undefined, { delayBetweenScanAttempts: 120 });
    let lastCode = '';
    let lastAt = 0;
    const controls = await reader.decodeFromVideoDevice(deviceId, video, (result) => {
        if (!result) return;
        const code = result.getText();
        // kode yang sama dalam 1,5 detik dianggap satu scan (kamera membaca berulang)
        if (code === lastCode && Date.now() - lastAt < 1500) return;
        lastCode = code;
        lastAt = Date.now();
        emit(code, 'camera');
        onCode(code);
    });
    return () => controls.stop();
}

export async function listCameras(): Promise<{ id: string; label: string }[]> {
    const { BrowserMultiFormatReader } = await import('@zxing/browser');
    return (await BrowserMultiFormatReader.listVideoInputDevices()).map((d, i) => ({ id: d.deviceId, label: d.label || `Kamera ${i + 1}` }));
}
