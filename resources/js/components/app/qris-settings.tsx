import { ConfirmDialog, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { router } from '@inertiajs/react';
import { BrowserQRCodeReader } from '@zxing/browser';
import { ImageUp, LoaderCircle, QrCode, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';

export type QrisInfo = { merchant: string; city: string | null; nmid: string | null } | null;

/**
 * Pengaturan › QRIS: unggah gambar QRIS statis toko (foto/screenshot stiker QRIS).
 * Gambar dibaca langsung di browser, lalu hanya isi kodenya yang disimpan di server.
 */
export function QrisSettings({ qris, canManage }: { qris: QrisInfo; canManage: boolean }) {
    const file = useRef<HTMLInputElement>(null);
    const [reading, setReading] = useState(false);
    const [error, setError] = useState('');
    const [manual, setManual] = useState('');
    const [showManual, setShowManual] = useState(false);
    const [removing, setRemoving] = useState(false);

    const save = (payload: string) =>
        router.post('/admin/settings/qris', { payload }, { preserveScroll: true, onError: (e) => setError(e.payload ?? Object.values(e)[0]) });

    const read = async (f: File) => {
        setError('');
        setReading(true);
        const url = URL.createObjectURL(f);
        try {
            const res = await new BrowserQRCodeReader().decodeFromImageUrl(url);
            save(res.getText());
        } catch {
            setError(
                'Kode QR tidak terbaca dari gambar ini. Gunakan gambar yang lebih jelas (QR penuh, tidak buram), atau potong gambar hanya bagian QR-nya.',
            );
        } finally {
            URL.revokeObjectURL(url);
            setReading(false);
        }
    };

    return (
        <Panel
            title="QRIS toko"
            description="Unggah QRIS statis toko Anda sekali. Di kasir, QRIS otomatis dibuat dengan nominal sesuai total belanja."
        >
            <div className="grid gap-4 p-4 md:grid-cols-[1fr_280px] md:p-5">
                <div className="grid content-start gap-3 text-sm">
                    {qris ? (
                        <div className="border-success/40 bg-success/5 rounded-lg border p-3">
                            <div className="text-success flex items-center gap-2 font-semibold">
                                <QrCode className="size-4" /> QRIS aktif
                            </div>
                            <div className="mt-1">
                                Nama merchant: <b>{qris.merchant}</b>
                                {qris.city && <> · {qris.city}</>}
                            </div>
                            {qris.nmid && <div className="text-muted-foreground">NMID: {qris.nmid}</div>}
                        </div>
                    ) : (
                        <div className="text-muted-foreground rounded-lg border border-dashed p-3">
                            Belum ada QRIS. Pembayaran QRIS di kasir tetap bisa dicatat, tetapi tanpa kode QR.
                        </div>
                    )}
                    <ol className="text-muted-foreground list-decimal space-y-1 pl-5">
                        <li>Foto atau screenshot QRIS toko (stiker dari bank / e-wallet). Pastikan seluruh kotak QR terlihat jelas.</li>
                        <li>
                            Tekan <b>Unggah gambar QRIS</b> dan pilih gambarnya. Sistem membaca kodenya otomatis.
                        </li>
                        <li>
                            Di kasir, pilih cara bayar <b>QRIS</b> → kode QR dengan nominal tagihan muncul (juga di layar pelanggan).
                        </li>
                    </ol>
                    <p className="text-muted-foreground text-xs">
                        Pembeli memindai, nominal sudah terisi dan tidak bisa diubah. Kasir tetap memastikan uang masuk di aplikasi bank/merchant
                        sebelum menyelesaikan transaksi.
                    </p>
                    {error && <p className="text-destructive">{error}</p>}
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            <input
                                ref={file}
                                type="file"
                                accept="image/*"
                                className="hidden"
                                onChange={(e) => {
                                    const f = e.target.files?.[0];
                                    if (f) read(f);
                                    e.target.value = '';
                                }}
                            />
                            <Button onClick={() => file.current?.click()} disabled={reading}>
                                {reading ? <LoaderCircle className="animate-spin" /> : <ImageUp />}{' '}
                                {qris ? 'Ganti gambar QRIS' : 'Unggah gambar QRIS'}
                            </Button>
                            <Button variant="outline" onClick={() => setShowManual((v) => !v)}>
                                Tempel kode QRIS
                            </Button>
                            {qris && (
                                <Button variant="ghost" className="text-destructive" onClick={() => setRemoving(true)}>
                                    <Trash2 /> Hapus
                                </Button>
                            )}
                        </div>
                    )}
                    {showManual && canManage && (
                        <div className="grid gap-2">
                            <Textarea
                                rows={3}
                                className="font-mono text-xs"
                                placeholder="000201010211…"
                                value={manual}
                                onChange={(e) => setManual(e.target.value)}
                            />
                            <Button size="sm" className="justify-self-start" disabled={manual.trim().length < 20} onClick={() => save(manual.trim())}>
                                Simpan kode
                            </Button>
                        </div>
                    )}
                </div>
                <div className="grid place-items-center rounded-lg border bg-white p-3">
                    {qris ? (
                        <img src="/pos/qris-preview" alt="Contoh QRIS Rp10.000" className="w-full max-w-60" />
                    ) : (
                        <QrCode className="size-24 text-slate-300" />
                    )}
                    {qris && <div className="mt-1 text-center text-xs text-slate-500">Contoh QRIS nominal Rp10.000</div>}
                </div>
            </div>
            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                title="Hapus QRIS toko?"
                description="Kasir tidak lagi menampilkan kode QRIS. Pembayaran QRIS tetap bisa dicatat manual."
                destructive
                confirmLabel="Hapus"
                onConfirm={() => router.delete('/admin/settings/qris', { preserveScroll: true, onSuccess: () => setRemoving(false) })}
            />
        </Panel>
    );
}
