import { rupiah } from '@/lib/format';
import { getJson } from '@/lib/http';
import { sendDisplay } from '@/lib/pos-offline';
import { LoaderCircle, QrCode } from 'lucide-react';
import { useEffect, useState } from 'react';

type Qris = { payload: string; svg: string; merchant: string; nmid: string | null; amount: number };

/**
 * QRIS bernominal di jendela pembayaran (dari QRIS statis toko yang diunggah di Pengaturan › QRIS).
 * Ikut tampil besar di layar pelanggan supaya pembeli bisa memindai dari sana.
 */
export function QrisBox({ amount }: { amount: number }) {
    const [qr, setQr] = useState<Qris | null>(null);
    const [error, setError] = useState('');
    const value = Math.round(amount);

    useEffect(() => {
        if (value <= 0) return;
        setError('');
        const t = setTimeout(() => {
            getJson<Qris>(`/pos/qris?amount=${value}`)
                .then((r) => {
                    setQr(r);
                    sendDisplay({ type: 'qris', svg: r.svg, amount: r.amount, merchant: r.merchant });
                })
                .catch(() => setError('QRIS toko belum diatur atau gagal dibuat. Admin: Pengaturan › QRIS.'));
        }, 300);
        return () => clearTimeout(t);
    }, [value]);

    if (value <= 0) return null;
    if (error) return <p className="text-destructive text-sm">{error}</p>;

    return (
        <div className="grid justify-items-center gap-2 rounded-lg border bg-white p-3 text-center text-slate-900">
            {!qr || qr.amount !== value ? (
                <LoaderCircle className="size-8 animate-spin text-slate-400" />
            ) : (
                <>
                    <div className="w-56 max-w-full [&_svg]:h-auto [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: qr.svg }} />
                    <div className="flex items-center gap-1.5 text-sm font-semibold">
                        <QrCode className="size-4" /> QRIS · {qr.merchant}
                    </div>
                    <div className="tabular text-2xl font-bold">{rupiah(qr.amount)}</div>
                    <p className="text-xs text-slate-500">
                        Minta pembeli memindai (juga tampil di layar pelanggan). Nominal sudah terisi otomatis. Pastikan uang masuk di aplikasi
                        bank/merchant, lalu tekan Selesaikan transaksi.
                    </p>
                </>
            )}
        </div>
    );
}
