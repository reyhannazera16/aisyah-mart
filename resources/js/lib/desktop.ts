/**
 * Jembatan ke aplikasi desktop "Aisyah Mart" (Electron). Di browser biasa `window.martDesktop` tidak ada,
 * sehingga semua fungsi jatuh kembali ke perilaku web (jendela cetak browser, tanpa laci kas).
 */
type Result = { ok: boolean; error?: string; skipped?: boolean };

export interface MartDesktop {
    isDesktop: true;
    /** 'android' = aplikasi kasir Android; tidak ada = aplikasi desktop Windows. */
    platform?: 'android';
    info: () => Promise<{ version: string; printer: string; paper: string; drawerEnabled: boolean; drawerOnCash: boolean; serverUrl: string } | null>;
    printReceipt: (url: string) => Promise<Result>;
    openDrawer: (reason: 'cash' | 'manual') => Promise<Result>;
    openSettings: () => Promise<void>;
    openCustomerDisplay?: () => Promise<Result>;
    printHtml?: (html: string) => Promise<Result>;
    scannerConfig?: () => Promise<{ serial: boolean; hid: boolean; baudRate: number }>;
    setTheme?: (mode: 'light' | 'dark' | 'system') => Promise<void>;
    /** Android: pemindai kamera native (hasil dikirim lewat event 'mart-native-scan'). */
    scanCamera?: () => Promise<Result>;
    /** Kabar perangkat dicolok/dicabut (printer, monitor). Mengembalikan fungsi berhenti mendengar. */
    onDevice?: (
        cb: (d: { kind: 'printer' | 'scanner' | 'display'; action: 'added' | 'removed'; name: string; used?: boolean }) => void,
    ) => () => void;
    retry: () => Promise<void>;
}

/** Objek native dari aplikasi Android (addJavascriptInterface): setiap metode menerima id panggilan + argumen teks. */
interface MartAndroidNative {
    [method: string]: (id: string, ...args: string[]) => void;
}

declare global {
    interface Window {
        martDesktop?: MartDesktop;
        MartAndroid?: MartAndroidNative;
        __martAndroidDone?: (id: number, json: string) => void;
    }
}

/**
 * Aplikasi kasir Android: bungkus jembatan native (sinkron, hasil dikirim balik lewat __martAndroidDone)
 * menjadi antarmuka `MartDesktop` berbasis Promise yang sama dengan aplikasi desktop.
 */
function androidBridge(native: MartAndroidNative): MartDesktop {
    const pending = new Map<number, (v: unknown) => void>();
    let seq = 0;
    window.__martAndroidDone = (id, json) => {
        const done = pending.get(id);
        pending.delete(id);
        try {
            done?.(JSON.parse(json));
        } catch {
            done?.({ ok: false, error: 'Jawaban aplikasi tidak terbaca.' });
        }
    };
    const call = <T>(method: string, ...args: string[]) =>
        new Promise<T>((resolve) => {
            const id = ++seq;
            pending.set(id, resolve as (v: unknown) => void);
            native[method](String(id), ...args);
        });

    return {
        isDesktop: true,
        platform: 'android',
        info: () => call('info'),
        printReceipt: (url) => call<Result>('printUrl', new URL(url, window.location.href).href),
        printHtml: (html) => call<Result>('printHtml', html),
        openDrawer: (reason) => call<Result>('openDrawer', reason),
        openSettings: () => call<Result>('openSettings').then(() => undefined),
        openCustomerDisplay: () => call<Result>('openCustomerDisplay'),
        setTheme: (mode) => call<Result>('setTheme', mode).then(() => undefined),
        scanCamera: () => call<Result>('scanCamera'),
        retry: () => Promise.resolve(window.location.reload()),
    };
}

if (typeof window !== 'undefined' && !window.martDesktop && window.MartAndroid) {
    window.martDesktop = androidBridge(window.MartAndroid);
}

export const desktop: MartDesktop | undefined = typeof window !== 'undefined' ? window.martDesktop : undefined;
export const isAndroidApp = desktop?.platform === 'android';

/** Cetak struk: aplikasi desktop/Android langsung ke printer; browser lewat printer USB (bila terhubung) atau jendela cetak. */
export async function printReceipt(url: string): Promise<Result> {
    if (desktop) return desktop.printReceipt(url);
    const usb = await import('@/lib/usb-printer');
    if (usb.usbPrinterName()) return usb.printSaleUsb(url);
    window.open(`${url}${url.includes('?') ? '&' : '?'}autoprint=1`, 'struk', 'width=420,height=640');
    return { ok: true };
}
