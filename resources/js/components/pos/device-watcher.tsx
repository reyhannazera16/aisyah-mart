import { Button } from '@/components/ui/button';
import { desktop } from '@/lib/desktop';
import { deviceMessage, hasSecondScreen, onDevice, onScreensChange, openCustomerDisplayWindow } from '@/lib/devices';
import { initUsbPrinter, paperWidth, requestUsbPrinter, setPaper, testUsbPrinter, usbPrintSupported } from '@/lib/usb-printer';
import { cn } from '@/lib/utils';
import { Printer } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

/**
 * Pemantau perangkat di layar kasir: pemberitahuan saat printer/scanner/monitor dicolok atau dicabut,
 * dan (di browser) tawaran membuka layar pelanggan ketika monitor kedua terdeteksi.
 */
export function DeviceWatcher() {
    useEffect(() => {
        const off = onDevice((d) => {
            const m = deviceMessage(d);
            if (m.ok) toast.success(m.text);
            else toast.warning(m.text);
        });
        // aplikasi desktop/Android membuka layar pelanggan sendiri; di browser perlu satu klik (aturan browser)
        let offScreens = () => undefined as void;
        if (!desktop) {
            const offer = () =>
                toast('Monitor kedua terdeteksi', {
                    description: 'Tampilkan daftar belanja, total, dan QRIS ke pembeli di monitor kedua.',
                    duration: 15000,
                    action: { label: 'Buka layar pelanggan', onClick: () => void openCustomerDisplayWindow() },
                });
            if (hasSecondScreen()) offer();
            offScreens = onScreensChange((extended) => extended && offer());
            initUsbPrinter();
        }
        return () => {
            off();
            offScreens();
        };
    }, []);
    return null;
}

/** Bagian "Printer struk" di panel perangkat. */
export function PrinterSection() {
    const [name, setName] = useState<string | null>(null);
    const [paper, setPaperState] = useState<'58' | '80'>(paperWidth() === 32 ? '58' : '80');
    useEffect(() => {
        let alive = true;
        const load = async () => {
            const n = desktop ? ((await desktop.info())?.printer ?? null) : await initUsbPrinter();
            if (alive) setName(n || null);
        };
        load();
        const off = onDevice((d) => d.kind === 'printer' && load());
        return () => {
            alive = false;
            off();
        };
    }, []);

    return (
        <div className="mt-3 border-t pt-3">
            <div className="mb-1.5 font-semibold">Printer struk</div>
            <div className="flex items-start gap-2">
                <Printer className={cn('mt-0.5 size-4 shrink-0', name ? 'text-success' : 'text-muted-foreground')} />
                <span className="min-w-0">
                    <span className="block">{name ?? (desktop ? 'Belum ada printer' : 'Jendela cetak browser')}</span>
                    <span className={cn('block text-xs', name ? 'text-success' : 'text-muted-foreground')}>
                        {desktop
                            ? name
                                ? 'Otomatis — struk langsung tercetak'
                                : 'Colokkan / nyalakan printer, terdeteksi otomatis'
                            : name
                              ? 'Printer USB tersambung — struk langsung tercetak'
                              : 'Atau hubungkan printer USB untuk cetak langsung'}
                    </span>
                </span>
            </div>
            {!desktop && usbPrintSupported() && (
                <div className="mt-2 flex flex-wrap items-center gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={async () => {
                            const n = await requestUsbPrinter();
                            setName(n);
                            if (n) toast.success(`Printer ${n} tersambung. Selanjutnya dikenali otomatis saat dicolok.`);
                        }}
                    >
                        <Printer /> {name ? 'Ganti printer USB' : 'Hubungkan printer USB'}
                    </Button>
                    {name && (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={async () => ((r) => (r.ok ? toast.success('Tes terkirim.') : toast.error(r.error)))(await testUsbPrinter())}
                        >
                            Tes cetak
                        </Button>
                    )}
                    <select
                        className="border-input h-8 rounded-md border bg-transparent px-2 text-xs"
                        value={paper}
                        onChange={(e) => {
                            const v = e.target.value as '58' | '80';
                            setPaper(v);
                            setPaperState(v);
                        }}
                        aria-label="Lebar kertas"
                    >
                        <option value="58">Kertas 58 mm</option>
                        <option value="80">Kertas 80 mm</option>
                    </select>
                </div>
            )}
        </div>
    );
}
