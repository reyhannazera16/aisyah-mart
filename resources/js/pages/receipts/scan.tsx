import { DocStatus, qty, receiptTone } from '@/components/app/inventory';
import { EmptyState, PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { getJson } from '@/lib/http';
import { Head, Link } from '@inertiajs/react';
import { Camera, CameraOff, LoaderCircle, ScanLine, Search } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type Result = {
    id: number;
    number: string;
    date: string;
    customer: string;
    total: string;
    status: string;
    payment_status: string;
    balance_due: string;
    receipt: { number: string; status: string; status_label: string } | null;
    items: { name: string; qty: string; unit: string; subtotal: string }[];
};

/**
 * Scan resi: kamera laptop/HP (html5-qrcode), scanner USB (input + Enter), atau ketik manual.
 * Mendukung no. resi, no. invoice, no. resi kurir, SKU/barcode produk, dan nama pelanggan.
 */
export default function ScanReceipt() {
    const [code, setCode] = useState('');
    const [results, setResults] = useState<Result[] | null>(null);
    const [loading, setLoading] = useState(false);
    const [camera, setCamera] = useState(false);
    const [camError, setCamError] = useState('');
    const inputRef = useRef<HTMLInputElement>(null);
    const scannerRef = useRef<{ stop: () => Promise<void>; clear: () => void } | null>(null);

    const lookup = async (value: string) => {
        const v = value.trim();
        if (!v) return;
        setLoading(true);
        try {
            const r = await getJson<{ results: Result[] }>(`/receipts/lookup?code=${encodeURIComponent(v)}`);
            setResults(r.results);
        } finally {
            setLoading(false);
            inputRef.current?.select();
        }
    };

    useEffect(() => {
        if (!camera) return;
        let cancelled = false;
        (async () => {
            try {
                const { Html5Qrcode } = await import('html5-qrcode');
                const scanner = new Html5Qrcode('qr-reader');
                scannerRef.current = scanner as unknown as { stop: () => Promise<void>; clear: () => void };
                await scanner.start(
                    { facingMode: 'environment' },
                    { fps: 10, qrbox: { width: 240, height: 240 } },
                    (text) => {
                        if (cancelled) return;
                        setCode(text);
                        lookup(text);
                        if ('vibrate' in navigator) navigator.vibrate(80);
                    },
                    () => {},
                );
            } catch (e) {
                setCamError('Kamera tidak dapat dibuka. Pastikan izin kamera diberikan dan halaman dibuka lewat HTTPS / localhost.');
                setCamera(false);
                console.warn(e);
            }
        })();
        return () => {
            cancelled = true;
            scannerRef.current
                ?.stop()
                .then(() => scannerRef.current?.clear())
                .catch(() => {});
            scannerRef.current = null;
        };
    }, [camera]);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Resi', href: '/receipts' },
                { title: 'Scan resi', href: '/receipts/scan' },
            ]}
        >
            <Head title="Scan resi" />
            <PageHeader
                icon={ScanLine}
                title="Scan resi"
                description="Arahkan kamera ke QR code struk, gunakan scanner barcode USB, atau ketik nomor resi / invoice / nama pelanggan."
            />
            <div className="grid gap-4 lg:grid-cols-[380px_1fr]">
                <Panel className="p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            lookup(code);
                        }}
                        className="flex gap-2"
                    >
                        <div className="relative flex-1">
                            <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                            <Input
                                ref={inputRef}
                                autoFocus
                                value={code}
                                onChange={(e) => setCode(e.target.value)}
                                className="h-11 pl-9"
                                placeholder="Scan / ketik lalu Enter"
                            />
                        </div>
                        <Button type="submit" className="h-11" disabled={loading}>
                            {loading ? <LoaderCircle className="animate-spin" /> : 'Cari'}
                        </Button>
                    </form>
                    <Button
                        variant={camera ? 'destructive' : 'outline'}
                        className="mt-3 w-full"
                        onClick={() => {
                            setCamError('');
                            setCamera(!camera);
                        }}
                    >
                        {camera ? (
                            <>
                                <CameraOff /> Matikan kamera
                            </>
                        ) : (
                            <>
                                <Camera /> Scan dengan kamera
                            </>
                        )}
                    </Button>
                    {camError && <p className="text-destructive mt-2 text-sm">{camError}</p>}
                    <div id="qr-reader" className={camera ? 'mt-3 overflow-hidden rounded-lg' : 'hidden'} />
                </Panel>
                <div className="flex flex-col gap-4">
                    {results === null ? (
                        <Panel>
                            <EmptyState
                                icon={ScanLine}
                                title="Menunggu scan"
                                description="Detail transaksi, status, barang, dan total akan muncul di sini."
                            />
                        </Panel>
                    ) : results.length === 0 ? (
                        <Panel>
                            <EmptyState icon={Search} title="Transaksi tidak ditemukan" description={`Tidak ada transaksi untuk "${code}".`} />
                        </Panel>
                    ) : (
                        results.map((r) => (
                            <Panel
                                key={r.id}
                                title={
                                    <span className="flex flex-wrap items-center gap-2">
                                        {r.receipt?.number ?? r.number}{' '}
                                        {r.receipt && <DocStatus status={receiptTone(r.receipt.status)} label={r.receipt.status_label} />}
                                        {r.status === 'void' && <DocStatus status="void" label="Transaksi dibatalkan" />}
                                    </span>
                                }
                                description={`${r.number} · ${dateTime(r.date)} · ${r.customer}`}
                                actions={
                                    <Button size="sm" asChild>
                                        <Link href={`/sales/${r.id}`}>Buka detail & riwayat</Link>
                                    </Button>
                                }
                            >
                                <table className="w-full text-sm">
                                    <tbody className="divide-y">
                                        {r.items.map((i, k) => (
                                            <tr key={k}>
                                                <td className="px-4 py-2">{i.name}</td>
                                                <td className="tabular px-4 py-2 text-right">
                                                    {qty(i.qty)} {i.unit}
                                                </td>
                                                <td className="tabular px-4 py-2 text-right">{rupiah(i.subtotal)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                <div className="flex justify-between border-t px-4 py-3 text-sm">
                                    <span>{r.payment_status === 'paid' ? 'Lunas' : `Sisa tagihan ${rupiah(r.balance_due)}`}</span>
                                    <span className="tabular text-base font-semibold">{rupiah(r.total)}</span>
                                </div>
                            </Panel>
                        ))
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
