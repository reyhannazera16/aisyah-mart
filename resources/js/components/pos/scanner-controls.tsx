import { PrinterSection } from '@/components/pos/device-watcher';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { desktop } from '@/lib/desktop';
import { onDevice } from '@/lib/devices';
import {
    attachKeyboardWedge,
    attachNativeScan,
    connectHidScanners,
    connectSerialPorts,
    hidSupported,
    listCameras,
    onScan,
    requestHidScanner,
    requestSerialPort,
    serialSupported,
    startCameraScan,
    type ScanSource,
} from '@/lib/scanner';
import { cn } from '@/lib/utils';
import { Cable, Camera, Keyboard, ScanBarcode, Usb } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

const sourceLabel: Record<ScanSource, string> = {
    keyboard: 'Scanner USB/Bluetooth',
    serial: 'Scanner COM',
    hid: 'Scanner HID',
    camera: 'Kamera',
    native: 'Kamera HP',
};

/**
 * Status & sambungan scanner di layar kasir. Semua scan dari alat mana pun diteruskan ke `onCode`.
 * Scanner keyboard (paling umum) langsung aktif tanpa pengaturan.
 */
export function ScannerControls({ onCode }: { onCode: (code: string) => void }) {
    const [serial, setSerial] = useState<string[]>([]);
    const [hid, setHid] = useState<string[]>([]);
    const [lastSource, setLastSource] = useState<ScanSource | null>(null);
    const [camOpen, setCamOpen] = useState(false);
    const cb = useRef(onCode);
    cb.current = onCode;

    useEffect(() => {
        const detach = attachKeyboardWedge();
        const detachNative = attachNativeScan();
        const off = onScan((code, source) => {
            setLastSource(source);
            if (source !== 'camera') cb.current(code);
        });
        (async () => {
            const cfg = desktop?.scannerConfig ? await desktop.scannerConfig() : null;
            const s = cfg?.serial !== false ? await connectSerialPorts(cfg?.baudRate ?? 9600) : [];
            const h = cfg?.hid !== false ? await connectHidScanners() : [];
            setSerial(s);
            setHid(h);
            // aplikasi desktop: izin & pemilihan port otomatis; browser butuh satu interaksi pengguna untuk meminta port
            if (cfg && (s.length === 0 || h.length === 0)) {
                const once = async () => {
                    if (cfg.serial && s.length === 0 && (await requestSerialPort(cfg.baudRate))) setSerial(await connectSerialPorts(cfg.baudRate));
                    if (cfg.hid && h.length === 0 && (await requestHidScanner())) setHid(await connectHidScanners());
                };
                window.addEventListener('pointerdown', once, { once: true });
            }
        })();
        // scanner COM/HID yang dicolok belakangan → perbarui daftar
        const offDev = onDevice(async (d) => {
            if (d.kind !== 'scanner') return;
            setSerial(await connectSerialPorts());
            setHid(await connectHidScanners());
        });
        return () => {
            offDev();
            detach();
            detachNative();
            off();
        };
    }, []);

    const connected = 1 + serial.length + hid.length; // keyboard wedge selalu siap

    return (
        <>
            <Popover>
                <PopoverTrigger asChild>
                    <Button variant="outline" size="sm" className="shrink-0" title="Scanner barcode">
                        <ScanBarcode />
                        <span className="hidden sm:inline lg:hidden 2xl:inline">Scanner</span>
                        <span className="bg-success/15 text-success rounded-full px-1.5 text-[11px] font-semibold">{connected}</span>
                    </Button>
                </PopoverTrigger>
                <PopoverContent align="end" className="w-80 text-sm">
                    <div className="mb-2 font-semibold">Scanner yang siap dipakai (terdeteksi otomatis)</div>
                    <ul className="grid gap-1.5">
                        <Device icon={Keyboard} label="USB / wireless / Bluetooth (mode keyboard)" ok hint="Otomatis — cukup colok & scan" />
                        <Device
                            icon={Cable}
                            label="Serial / COM / Bluetooth SPP"
                            ok={serial.length > 0}
                            hint={serial.join(', ') || (serialSupported() ? 'Belum tersambung' : 'Tidak didukung browser ini')}
                        />
                        <Device
                            icon={Usb}
                            label="USB HID POS"
                            ok={hid.length > 0}
                            hint={hid.join(', ') || (hidSupported() ? 'Belum tersambung' : 'Tidak didukung browser ini')}
                        />
                        <Device
                            icon={Camera}
                            label="Kamera"
                            ok={!!desktop?.scanCamera || !!navigator.mediaDevices}
                            hint="Klik tombol kamera untuk scan"
                        />
                    </ul>
                    {lastSource && <p className="text-muted-foreground mt-2 text-xs">Scan terakhir dari: {sourceLabel[lastSource]}</p>}
                    <PrinterSection />
                    <div className="mt-3 grid gap-2">
                        {serialSupported() && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={async () => {
                                    if (await requestSerialPort()) {
                                        setSerial(await connectSerialPorts());
                                        toast.success('Scanner COM tersambung.');
                                    }
                                }}
                            >
                                <Cable /> Hubungkan scanner COM
                            </Button>
                        )}
                        {hidSupported() && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={async () => {
                                    if (await requestHidScanner()) {
                                        setHid(await connectHidScanners());
                                        toast.success('Scanner HID tersambung.');
                                    } else toast.error('Tidak ada scanner HID POS. Scanner mode keyboard tidak perlu disambungkan.');
                                }}
                            >
                                <Usb /> Hubungkan scanner HID POS
                            </Button>
                        )}
                    </div>
                    <p className="text-muted-foreground mt-3 text-xs">
                        Tip: arahkan scanner ke barcode lalu tekan pelatuknya — barang langsung masuk keranjang, di mana pun kursor berada.
                    </p>
                </PopoverContent>
            </Popover>
            <Button
                variant="outline"
                size="sm"
                className="shrink-0"
                onClick={() =>
                    // aplikasi Android: pemindai kamera native (jalan juga di server http)
                    desktop?.scanCamera ? desktop.scanCamera().then((r) => !r.ok && toast.error(r.error)) : setCamOpen(true)
                }
                title="Scan dengan kamera"
            >
                <Camera />
                <span className="hidden sm:inline lg:hidden 2xl:inline">Kamera</span>
            </Button>
            {camOpen && <CameraDialog onClose={() => setCamOpen(false)} onCode={(c) => cb.current(c)} />}
        </>
    );
}

function Device({ icon: Icon, label, ok, hint }: { icon: React.ElementType; label: string; ok: boolean; hint: string }) {
    return (
        <li className="flex items-start gap-2">
            <Icon className={cn('mt-0.5 size-4 shrink-0', ok ? 'text-success' : 'text-muted-foreground')} />
            <span className="min-w-0">
                <span className="block">{label}</span>
                <span className={cn('block text-xs', ok ? 'text-success' : 'text-muted-foreground')}>{hint}</span>
            </span>
        </li>
    );
}

function CameraDialog({ onClose, onCode }: { onClose: () => void; onCode: (code: string) => void }) {
    const video = useRef<HTMLVideoElement>(null);
    const [cams, setCams] = useState<{ id: string; label: string }[]>([]);
    const [cam, setCam] = useState<string | undefined>(undefined);
    const [last, setLast] = useState('');
    const [error, setError] = useState('');
    useEffect(() => {
        listCameras()
            .then((c) => {
                setCams(c);
                // utamakan kamera belakang di HP/tablet
                setCam((c.find((x) => /back|belakang|rear|environment/i.test(x.label)) ?? c[0])?.id);
            })
            .catch(() => setError('Tidak bisa mengakses kamera. Izinkan akses kamera di browser/aplikasi.'));
    }, []);
    useEffect(() => {
        if (!video.current || cam === undefined) return;
        let stop: (() => void) | null = null;
        startCameraScan(
            video.current,
            (code) => {
                setLast(code);
                onCode(code);
                navigator.vibrate?.(60);
            },
            cam,
        )
            .then((s) => (stop = s))
            .catch((e) => setError(`Kamera tidak bisa dibuka: ${(e as Error).message}`));
        return () => stop?.();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cam]);

    return (
        <Dialog open onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Scan dengan kamera</DialogTitle>
                    <DialogDescription>Arahkan barcode ke kotak. Setiap kode yang terbaca langsung masuk keranjang.</DialogDescription>
                </DialogHeader>
                <div className="relative overflow-hidden rounded-lg bg-black">
                    <video ref={video} className="aspect-video w-full object-cover" muted playsInline />
                    <div className="pointer-events-none absolute inset-x-10 top-1/2 h-24 -translate-y-1/2 rounded-md border-2 border-white/80 shadow-[0_0_0_9999px_rgba(0,0,0,0.35)]" />
                </div>
                {cams.length > 1 && (
                    <select className="bg-background h-9 rounded-md border px-2 text-sm" value={cam} onChange={(e) => setCam(e.target.value)}>
                        {cams.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.label}
                            </option>
                        ))}
                    </select>
                )}
                {error && <p className="text-destructive text-sm">{error}</p>}
                {last && <p className="text-success text-sm">Terbaca: {last}</p>}
                <Button variant="outline" onClick={onClose}>
                    Selesai
                </Button>
            </DialogContent>
        </Dialog>
    );
}
