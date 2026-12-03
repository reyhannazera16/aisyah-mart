import { Field, MoneyInput, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { printReceipt } from '@/lib/desktop';
import { dateTime, rupiah } from '@/lib/format';
import { getJson, postJson } from '@/lib/http';
import { discardSale, pendingSales, type OfflineSale } from '@/lib/pos-offline';
import { useRealtime } from '@/lib/realtime';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { type Option } from '@/types';
import { Link } from '@inertiajs/react';
import { LoaderCircle, Printer, RotateCcw, Trash2, WifiOff } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

export interface HeldCart {
    id: number;
    label: string;
    total: string;
    items: number;
    cart: unknown;
    at: string;
}

/** Daftar transaksi yang ditunda (antrian) — pilih untuk dilanjutkan. */
export function HeldDialog({ open, onClose, onRecall }: { open: boolean; onClose: () => void; onRecall: (cart: unknown) => void }) {
    const [rows, setRows] = useState<HeldCart[] | null>(null);
    useEffect(() => {
        if (open)
            getJson<HeldCart[]>('/pos/held')
                .then(setRows)
                .catch(() => setRows([]));
    }, [open]);
    return (
        <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Transaksi ditunda</DialogTitle>
                    <DialogDescription>Pilih transaksi untuk dilanjutkan. Keranjang yang sedang dibuka akan diganti.</DialogDescription>
                </DialogHeader>
                {rows === null ? (
                    <p className="text-muted-foreground text-sm">Memuat…</p>
                ) : rows.length === 0 ? (
                    <p className="text-muted-foreground py-6 text-center text-sm">Tidak ada transaksi yang ditunda.</p>
                ) : (
                    <ul className="max-h-80 divide-y overflow-y-auto rounded-md border">
                        {rows.map((r) => (
                            <li key={r.id}>
                                <button
                                    type="button"
                                    className="hover:bg-accent flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm"
                                    onClick={async () => {
                                        try {
                                            onRecall(await postJson(`/pos/held/${r.id}/recall`, {}));
                                        } catch (e) {
                                            toast.error((e as Error).message);
                                        }
                                    }}
                                >
                                    <span>
                                        <b>{r.label}</b>
                                        <span className="text-muted-foreground block text-xs">
                                            {r.items} barang · {dateTime(r.at)}
                                        </span>
                                    </span>
                                    <span className="tabular font-semibold">{rupiah(r.total)}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** Kas masuk / keluar di tengah shift: biaya kecil, setor ke kas/bank lain, tambah uang kembalian. */
export function CashDialog({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
    const [opts, setOpts] = useState<{
        categories: Option[];
        accounts: Option[];
        movements: { number: string; amount: string; description: string; status: string; direction: 'in' | 'out' }[];
    } | null>(null);
    const [form, setForm] = useState({ kind: 'expense', amount: '', description: '', expense_category_id: '', other_account_id: '' });
    const [busy, setBusy] = useState(false);
    const [key, setKey] = useState(() => uuid());
    useEffect(() => {
        if (!open) return;
        setForm({ kind: 'expense', amount: '', description: '', expense_category_id: '', other_account_id: '' });
        getJson<NonNullable<typeof opts>>('/pos/cash')
            .then(setOpts)
            .catch(() => setOpts({ categories: [], accounts: [], movements: [] }));
    }, [open]);
    const submit = async () => {
        setBusy(true);
        try {
            const r = await postJson<{ message: string }>('/pos/cash', form, { 'X-Idempotency-Key': key });
            toast.success(r.message);
            setKey(uuid());
            onDone();
            onClose();
        } catch (e) {
            toast.error((e as Error).message);
        } finally {
            setBusy(false);
        }
    };
    const kinds = [
        { value: 'expense', label: 'Biaya (keluar)' },
        { value: 'deposit', label: 'Setor ke kas/bank (keluar)' },
        { value: 'topup', label: 'Tambah uang kembalian (masuk)' },
    ];
    return (
        <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Kas masuk / keluar</DialogTitle>
                    <DialogDescription>Uang yang keluar/masuk laci selama shift. Ikut dihitung saat tutup kasir.</DialogDescription>
                </DialogHeader>
                <div className="grid gap-3">
                    <div className="flex flex-wrap gap-1">
                        {kinds.map((k) => (
                            <button
                                key={k.value}
                                type="button"
                                onClick={() => setForm({ ...form, kind: k.value })}
                                className={cn(
                                    'rounded-md border px-3 py-1.5 text-sm',
                                    form.kind === k.value ? 'border-primary bg-accent text-accent-foreground font-medium' : 'hover:bg-muted',
                                )}
                            >
                                {k.label}
                            </button>
                        ))}
                    </div>
                    {form.kind === 'expense' ? (
                        <Field label="Jenis biaya" required>
                            <SelectInput
                                value={form.expense_category_id}
                                onChange={(v) => setForm({ ...form, expense_category_id: v })}
                                options={opts?.categories ?? []}
                            />
                        </Field>
                    ) : (
                        <Field label={form.kind === 'deposit' ? 'Disetor ke' : 'Diambil dari'} required>
                            <SelectInput
                                value={form.other_account_id}
                                onChange={(v) => setForm({ ...form, other_account_id: v })}
                                options={opts?.accounts ?? []}
                            />
                        </Field>
                    )}
                    <Field label="Jumlah" required>
                        <MoneyInput value={form.amount} onChange={(v) => setForm({ ...form, amount: v })} />
                    </Field>
                    <Field label="Keterangan" required>
                        <Input
                            value={form.description}
                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                            placeholder={
                                form.kind === 'expense' ? 'Beli galon / parkir' : form.kind === 'deposit' ? 'Setor ke brankas' : 'Tambahan uang receh'
                            }
                        />
                    </Field>
                    {!!opts?.movements.length && (
                        <div className="rounded-md border text-xs">
                            <div className="text-muted-foreground border-b px-3 py-1.5">Shift ini</div>
                            {opts.movements.map((m) => (
                                <div key={m.number} className="flex justify-between px-3 py-1">
                                    <span className="truncate">
                                        {m.number} · {m.description}
                                        {m.status === 'pending' && <span className="text-warning"> (menunggu)</span>}
                                    </span>
                                    <span className={cn('tabular', m.direction === 'in' ? 'text-success' : '')}>
                                        {m.direction === 'in' ? '+' : '−'}
                                        {rupiah(m.amount)}
                                    </span>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button disabled={busy || !form.amount || !form.description} onClick={submit}>
                        {busy && <LoaderCircle className="animate-spin" />} Simpan
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

interface Tx {
    id: number;
    number: string;
    date: string;
    total: string;
    status: string;
    customer: string | null;
    returned: string;
    offline: boolean;
    print_url: string;
    url: string;
}

/** Riwayat transaksi shift: cetak ulang struk, buka faktur untuk retur/batal, dan transaksi offline yang belum terkirim. */
export function HistoryDialog({ open, onClose, canReturn, onSync }: { open: boolean; onClose: () => void; canReturn: boolean; onSync: () => void }) {
    const [rows, setRows] = useState<Tx[] | null>(null);
    const [queue, setQueue] = useState<OfflineSale[]>([]);
    const [q, setQ] = useState('');
    const [tick, setTick] = useState(0);
    // transaksi dari perangkat lain (mis. HP Android dengan akun yang sama) langsung muncul
    useRealtime(['sale.*'], () => open && setTick((t) => t + 1));
    useEffect(() => {
        if (!open) return;
        if (!tick) setRows(null);
        pendingSales().then(setQueue);
        getJson<Tx[]>('/pos/transactions')
            .then(setRows)
            .catch(() => setRows((r) => r ?? []));
    }, [open, tick]);
    const shown = (rows ?? []).filter(
        (r) => !q || r.number.toLowerCase().includes(q.toLowerCase()) || (r.customer ?? '').toLowerCase().includes(q.toLowerCase()),
    );
    return (
        <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Transaksi shift ini</DialogTitle>
                    <DialogDescription>Cetak ulang struk, atau buka faktur untuk retur/pembatalan.</DialogDescription>
                </DialogHeader>
                {queue.length > 0 && (
                    <div className="border-warning/40 bg-warning/5 rounded-md border text-sm">
                        <div className="text-warning flex items-center justify-between gap-2 px-3 py-2 font-medium">
                            <span className="flex items-center gap-2">
                                <WifiOff className="size-4" /> {queue.length} transaksi offline belum terkirim
                            </span>
                            <Button size="sm" variant="outline" onClick={onSync}>
                                Kirim sekarang
                            </Button>
                        </div>
                        {queue.map((s) => (
                            <div key={s.offline_id} className="flex items-center justify-between gap-2 border-t px-3 py-1.5 text-xs">
                                <span>
                                    {new Date(s.offline_at).toLocaleString('id-ID')} · {rupiah(s.total)}
                                    {s.error && <span className="text-destructive block">Ditolak server: {s.error}</span>}
                                </span>
                                {s.error && (
                                    <Button
                                        size="icon"
                                        variant="ghost"
                                        className="text-destructive size-7"
                                        title="Hapus dari antrian (catat manual bila perlu)"
                                        onClick={async () => {
                                            if (!confirm('Hapus transaksi offline ini dari antrian? Transaksi tidak akan tercatat di server.'))
                                                return;
                                            await discardSale(s.offline_id);
                                            setQueue(await pendingSales());
                                        }}
                                    >
                                        <Trash2 />
                                    </Button>
                                )}
                            </div>
                        ))}
                    </div>
                )}
                <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari nomor / pelanggan…" />
                <div className="max-h-96 overflow-y-auto rounded-md border">
                    {rows === null ? (
                        <p className="text-muted-foreground p-4 text-sm">Memuat…</p>
                    ) : shown.length === 0 ? (
                        <p className="text-muted-foreground p-6 text-center text-sm">Belum ada transaksi.</p>
                    ) : (
                        <table className="w-full text-sm">
                            <tbody className="divide-y">
                                {shown.map((r) => (
                                    <tr key={r.id} className={r.status === 'void' ? 'opacity-50' : ''}>
                                        <td className="px-3 py-2">
                                            <span className="font-mono text-xs font-medium">{r.number}</span>
                                            {r.offline && <span className="text-muted-foreground text-xs"> · offline</span>}
                                            <span className="text-muted-foreground block text-xs">
                                                {dateTime(r.date)} · {r.customer ?? 'Umum'}
                                                {r.status === 'void'
                                                    ? ' · dibatalkan'
                                                    : Number(r.returned) > 0
                                                      ? ` · diretur ${rupiah(r.returned)}`
                                                      : ''}
                                            </span>
                                        </td>
                                        <td className="tabular px-3 py-2 text-right font-medium">{rupiah(r.total)}</td>
                                        <td className="px-2 py-2 text-right whitespace-nowrap">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="h-7"
                                                onClick={() =>
                                                    printReceipt(r.print_url).then((x) =>
                                                        x.ok ? toast.success('Struk dicetak ulang.') : toast.error(x.error),
                                                    )
                                                }
                                            >
                                                <Printer /> Cetak ulang
                                            </Button>
                                            {canReturn && r.status !== 'void' && (
                                                <Button size="sm" variant="ghost" className="h-7" asChild>
                                                    <Link href={r.url}>
                                                        <RotateCcw /> Retur
                                                    </Link>
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
