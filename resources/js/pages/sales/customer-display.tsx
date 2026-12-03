import { rupiah } from '@/lib/format';
import { displayChannel, type DisplayMessage } from '@/lib/pos-offline';
import { Head } from '@inertiajs/react';
import { CheckCircle2, ShoppingBag } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

/**
 * Layar pelanggan (monitor kedua menghadap pembeli). Menerima isi keranjang & total dari layar kasir
 * di perangkat yang sama lewat BroadcastChannel — tanpa lalu lintas ke server.
 */
export default function CustomerDisplay({ business, logo }: { business: { name: string }; logo: string | null }) {
    const [msg, setMsg] = useState<DisplayMessage>({ type: 'idle' });
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const listRef = useRef<HTMLUListElement>(null);
    useEffect(() => {
        const ch = displayChannel();
        if (!ch) return;
        const on = (e: MessageEvent<DisplayMessage>) => {
            if (timer.current) clearTimeout(timer.current);
            setMsg(e.data);
            // setelah bayar, tampilkan terima kasih sebentar lalu kembali ke layar sambutan
            if (e.data.type === 'paid') timer.current = setTimeout(() => setMsg({ type: 'idle' }), 12000);
        };
        ch.addEventListener('message', on);
        return () => ch.removeEventListener('message', on);
    }, []);
    useEffect(() => {
        listRef.current?.lastElementChild?.scrollIntoView({ block: 'end' });
    }, [msg]);
    const [now, setNow] = useState(new Date());
    useEffect(() => {
        const t = setInterval(() => setNow(new Date()), 30000);
        return () => clearInterval(t);
    }, []);

    return (
        <div
            className="bg-background text-foreground flex h-svh flex-col"
            title="Klik untuk layar penuh"
            onClick={() => !document.fullscreenElement && document.documentElement.requestFullscreen?.().catch(() => undefined)}
        >
            <Head title="Layar pelanggan" />
            <header className="flex items-center justify-between border-b px-8 py-4">
                <div className="flex items-center gap-3">
                    {logo ? <img src={logo} alt="" className="h-10 w-auto" /> : <ShoppingBag className="text-primary size-8" />}
                    <span className="text-2xl font-semibold">{business.name}</span>
                </div>
                <span className="text-muted-foreground text-lg">
                    {now.toLocaleString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' })}
                </span>
            </header>

            {msg.type === 'idle' && (
                <main className="flex flex-1 flex-col items-center justify-center gap-3 text-center">
                    <ShoppingBag className="text-primary size-20" />
                    <h1 className="text-4xl font-semibold">Selamat datang</h1>
                    <p className="text-muted-foreground text-xl">Belanjaan Anda akan tampil di sini.</p>
                </main>
            )}

            {msg.type === 'qris' && (
                <main className="flex flex-1 flex-col items-center justify-center gap-4 p-6 text-center">
                    <h1 className="text-3xl font-semibold">Scan QRIS untuk membayar</h1>
                    <div className="rounded-2xl bg-white p-4 shadow-lg">
                        <div className="w-[min(60vh,420px)] [&_svg]:h-auto [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: msg.svg }} />
                    </div>
                    <div className="text-muted-foreground text-xl">{msg.merchant}</div>
                    <div className="tabular text-6xl font-bold">{rupiah(msg.amount)}</div>
                    <p className="text-muted-foreground text-lg">Buka aplikasi bank / e-wallet → Scan QR. Nominal sudah terisi otomatis.</p>
                </main>
            )}

            {msg.type === 'paid' && (
                <main className="flex flex-1 flex-col items-center justify-center gap-4 text-center">
                    <CheckCircle2 className="text-success size-24" />
                    <h1 className="text-4xl font-semibold">Terima kasih!</h1>
                    <div className="text-muted-foreground text-2xl">
                        Total {rupiah(msg.total)} · dibayar {rupiah(msg.paid)}
                    </div>
                    {msg.change > 0 && (
                        <div>
                            <div className="text-muted-foreground text-xl">Kembalian</div>
                            <div className="tabular text-7xl font-bold">{rupiah(msg.change)}</div>
                        </div>
                    )}
                    {!!msg.points_earned && <div className="text-primary text-2xl">+{msg.points_earned} poin member</div>}
                </main>
            )}

            {msg.type === 'cart' && (
                <main className="grid flex-1 grid-cols-1 overflow-hidden md:grid-cols-[1fr_minmax(280px,38%)]">
                    <ul ref={listRef} className="divide-y overflow-y-auto px-8 py-4 text-2xl">
                        {msg.lines.map((l, i) => (
                            <li key={i} className="flex items-baseline justify-between gap-6 py-3">
                                <span>
                                    {l.name}
                                    <span className="text-muted-foreground block text-lg">
                                        {l.qty} {l.unit}
                                    </span>
                                </span>
                                <span className="tabular font-semibold">{rupiah(l.subtotal)}</span>
                            </li>
                        ))}
                    </ul>
                    <aside className="bg-muted/40 flex flex-col justify-end gap-3 border-l p-8 text-xl">
                        {msg.customer && (
                            <div className="text-muted-foreground">
                                Pelanggan: <b className="text-foreground">{msg.customer}</b>
                                {msg.points !== undefined && <span> · {msg.points} poin</span>}
                            </div>
                        )}
                        {msg.discount > 0 && (
                            <div className="text-success flex justify-between">
                                <span>Hemat</span>
                                <span className="tabular">−{rupiah(msg.discount)}</span>
                            </div>
                        )}
                        {msg.tax > 0 && (
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">PPN</span>
                                <span className="tabular">{rupiah(msg.tax)}</span>
                            </div>
                        )}
                        <div className="border-t pt-4">
                            <div className="text-muted-foreground">Total belanja</div>
                            <div className="tabular text-6xl font-bold">{rupiah(msg.total)}</div>
                        </div>
                    </aside>
                </main>
            )}
        </div>
    );
}
