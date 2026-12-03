import { Direction, DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { dateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, Ban, CheckCircle2, Circle, PackageCheck, Pencil, Scale, Send, Truck, XCircle } from 'lucide-react';
import { useState } from 'react';

interface Item {
    id: number;
    product_id: number;
    product: { sku: string; name: string };
    unit: string | null;
    qty_requested: string;
    qty_sent: string | null;
    qty_received: string | null;
    available: string;
    discrepancy_action: string;
    notes: string | null;
}

interface Props {
    transfer: {
        id: number;
        number: string;
        date: string;
        status: string;
        status_label: string;
        notes: string | null;
        cancel_reason: string | null;
        reconcile_note: string | null;
        from_warehouse: { name: string };
        to_warehouse: { name: string };
        items: Item[];
    };
    timeline: { step: string; label: string; at: string; by: string | null }[];
    movements: {
        id: number;
        date: string;
        product: string;
        warehouse: string;
        direction: string;
        type: string;
        qty: string;
        reason: string | null;
    }[];
    can: { edit: boolean; submit: boolean; approve: boolean; ship: boolean; receive: boolean; reconcile: boolean; cancel: boolean };
}

const steps = [
    { key: 'requested', label: 'Pengajuan' },
    { key: 'approved', label: 'Persetujuan' },
    { key: 'shipped', label: 'Pengiriman' },
    { key: 'received', label: 'Penerimaan' },
    { key: 'completed', label: 'Rekonsiliasi' },
];

export default function TransferShow({ transfer: t, timeline, movements, can }: Props) {
    const idem = useIdempotency();
    const [busy, setBusy] = useState(false);
    const [dialog, setDialog] = useState<null | 'reject' | 'cancel'>(null);
    const [reason, setReason] = useState('');
    const [sent, setSent] = useState<Record<number, string>>(
        Object.fromEntries(t.items.map((i) => [i.id, String(Number(i.qty_sent ?? i.qty_requested))])),
    );
    const [received, setReceived] = useState<Record<number, string>>(
        Object.fromEntries(t.items.map((i) => [i.id, String(Number(i.qty_received ?? i.qty_sent ?? 0))])),
    );
    const [actions, setActions] = useState<Record<number, string>>({});
    const [note, setNote] = useState('');

    const done = new Set(timeline.map((s) => s.step));
    const act = (action: string, data: Record<string, unknown> = {}) =>
        router.post(`/inventory/transfers/${t.id}/${action}`, data as never, {
            preserveScroll: true,
            headers: idem.headers(),
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                idem.renew();
                setDialog(null);
            },
        });

    const diffs = t.items.filter((i) => Number(i.qty_sent ?? 0) - Number(i.qty_received ?? 0) > 0);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Transfer gudang', href: '/inventory/transfers' },
                { title: t.number, href: '#' },
            ]}
        >
            <Head title={t.number} />
            <PageHeader
                icon={Truck}
                title={t.number}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {t.from_warehouse.name} <ArrowRight className="size-3.5" /> {t.to_warehouse.name} ·{' '}
                        <DocStatus status={t.status} label={t.status_label} />
                    </span>
                }
                actions={
                    <>
                        {can.edit && (
                            <Button variant="outline" asChild>
                                <Link href={`/inventory/transfers/${t.id}/edit`}>
                                    <Pencil /> Ubah
                                </Link>
                            </Button>
                        )}
                        {can.cancel && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('cancel')}>
                                <Ban /> Batalkan
                            </Button>
                        )}
                        {can.submit && (
                            <Button disabled={busy} onClick={() => act('submit')}>
                                <Send /> Ajukan
                            </Button>
                        )}
                        {can.approve && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('reject')}>
                                <XCircle /> Tolak
                            </Button>
                        )}
                        {can.approve && (
                            <Button disabled={busy} onClick={() => act('approve')}>
                                <CheckCircle2 /> Setujui
                            </Button>
                        )}
                    </>
                }
            />

            {!['rejected', 'cancelled'].includes(t.status) ? (
                <Panel className="p-4 md:p-5">
                    <ol className="grid grid-cols-5 gap-2">
                        {steps.map((s, i) => {
                            const isDone = done.has(s.key);
                            const info = timeline.find((x) => x.step === s.key);
                            return (
                                <li key={s.key} className="flex flex-col items-center text-center">
                                    <div className="flex w-full items-center">
                                        <div className={cn('h-0.5 flex-1', i === 0 ? 'opacity-0' : isDone ? 'bg-primary' : 'bg-border')} />
                                        {isDone ? (
                                            <CheckCircle2 className="text-primary size-6 shrink-0" />
                                        ) : (
                                            <Circle className="text-muted-foreground/40 size-6 shrink-0" />
                                        )}
                                        <div
                                            className={cn(
                                                'h-0.5 flex-1',
                                                i === steps.length - 1 ? 'opacity-0' : done.has(steps[i + 1]?.key) ? 'bg-primary' : 'bg-border',
                                            )}
                                        />
                                    </div>
                                    <div className="mt-1 text-xs font-medium">{s.label}</div>
                                    {info && (
                                        <div className="text-muted-foreground hidden text-[11px] sm:block">
                                            {info.by} · {dateTime(info.at)}
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                </Panel>
            ) : (
                <div className="bg-destructive/10 text-destructive rounded-lg px-4 py-3 text-sm">
                    {t.status_label}. Alasan: {t.cancel_reason}
                </div>
            )}

            <Panel
                title="Barang"
                actions={
                    can.ship ? (
                        <Button size="sm" disabled={busy} onClick={() => act('ship', { qty_sent: sent })}>
                            <Truck /> Kirim barang
                        </Button>
                    ) : can.receive ? (
                        <Button size="sm" disabled={busy} onClick={() => act('receive', { qty_received: received })}>
                            <PackageCheck /> Konfirmasi penerimaan
                        </Button>
                    ) : null
                }
                description={
                    can.ship
                        ? 'Isi jumlah yang benar-benar dikirim. Stok gudang asal berkurang saat dikirim.'
                        : can.receive
                          ? 'Hitung barang yang tiba lalu isi jumlah yang diterima. Selisih akan direkonsiliasi.'
                          : undefined
                }
            >
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[640px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-4 py-2 text-left">Barang</th>
                                <th className="px-4 py-2 text-right">Diminta</th>
                                {t.status === 'approved' && <th className="px-4 py-2 text-right">Stok asal</th>}
                                <th className="px-4 py-2 text-right">Dikirim</th>
                                <th className="px-4 py-2 text-right">Diterima</th>
                                <th className="px-4 py-2 text-right">Selisih</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {t.items.map((i) => {
                                const diff = i.qty_received !== null ? Number(i.qty_sent ?? 0) - Number(i.qty_received) : null;
                                return (
                                    <tr key={i.id}>
                                        <td className="px-4 py-2">
                                            <Link href={`/inventory/card/${i.product_id}`} className="hover:text-primary font-medium">
                                                {i.product.name}
                                            </Link>
                                            <div className="text-muted-foreground text-xs">{i.product.sku}</div>
                                        </td>
                                        <td className="tabular px-4 py-2 text-right">
                                            {qty(i.qty_requested)} {i.unit}
                                        </td>
                                        {t.status === 'approved' && (
                                            <td
                                                className={cn(
                                                    'tabular px-4 py-2 text-right',
                                                    Number(i.available) < Number(i.qty_requested) && 'text-destructive',
                                                )}
                                            >
                                                {qty(i.available)}
                                            </td>
                                        )}
                                        <td className="px-4 py-2 text-right">
                                            {can.ship ? (
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    step="any"
                                                    className="tabular ml-auto h-8 w-24 text-right"
                                                    value={sent[i.id]}
                                                    onChange={(e) => setSent({ ...sent, [i.id]: e.target.value })}
                                                />
                                            ) : (
                                                <span className="tabular">{qty(i.qty_sent)}</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2 text-right">
                                            {can.receive ? (
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    step="any"
                                                    className="tabular ml-auto h-8 w-24 text-right"
                                                    value={received[i.id]}
                                                    onChange={(e) => setReceived({ ...received, [i.id]: e.target.value })}
                                                />
                                            ) : (
                                                <span className="tabular">{qty(i.qty_received)}</span>
                                            )}
                                        </td>
                                        <td className={cn('tabular px-4 py-2 text-right', diff && diff > 0 && 'text-destructive font-medium')}>
                                            {diff === null ? '—' : diff === 0 ? 'Sesuai' : qty(diff)}
                                            {i.discrepancy_action !== 'none' && (
                                                <div className="text-muted-foreground text-xs">
                                                    {i.discrepancy_action === 'write_off' ? 'dihapusbukukan' : 'dikembalikan ke asal'}
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </Panel>

            {can.reconcile && (
                <Panel
                    title="Rekonsiliasi selisih"
                    description="Jumlah diterima berbeda dengan yang dikirim. Tentukan tindakan untuk setiap selisih."
                >
                    <div className="grid gap-3 p-4 md:p-5">
                        {diffs.map((i) => (
                            <div key={i.id} className="grid items-center gap-2 sm:grid-cols-[1fr_260px]">
                                <div className="text-sm">
                                    <b>{i.product.name}</b> — selisih {qty(Number(i.qty_sent) - Number(i.qty_received))} {i.unit}
                                </div>
                                <SelectInput
                                    value={actions[i.id] ?? ''}
                                    onChange={(v) => setActions({ ...actions, [i.id]: v })}
                                    placeholder="Pilih tindakan"
                                    options={[
                                        { value: 'write_off', label: 'Hapus buku (hilang/rusak di jalan)' },
                                        { value: 'return_to_source', label: 'Kembalikan ke gudang asal' },
                                    ]}
                                />
                            </div>
                        ))}
                        <Field label="Catatan rekonsiliasi" required>
                            <Textarea value={note} onChange={(e) => setNote(e.target.value)} placeholder="Contoh: 2 dus penyok, dikonfirmasi kurir" />
                        </Field>
                        <div className="flex justify-end">
                            <Button
                                disabled={busy || diffs.some((i) => !actions[i.id]) || note.length < 5}
                                onClick={() => act('reconcile', { actions, note })}
                            >
                                <Scale /> Selesaikan rekonsiliasi
                            </Button>
                        </div>
                    </div>
                </Panel>
            )}

            {movements.length > 0 && (
                <Panel title="Jejak di kartu stok">
                    <ul className="divide-y text-sm">
                        {movements.map((m) => (
                            <li key={m.id} className="flex flex-wrap items-center gap-3 px-4 py-2">
                                <span className="text-muted-foreground w-36 text-xs">{dateTime(m.date)}</span>
                                <Direction direction={m.direction} label={m.type} />
                                <span className="flex-1">
                                    {m.product} · <span className="text-muted-foreground">{m.warehouse}</span>
                                </span>
                                <span className="tabular font-medium">
                                    {m.direction === 'in' ? '+' : '−'}
                                    {qty(m.qty)}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            <ConfirmDialog
                open={dialog !== null}
                onOpenChange={(v) => !v && setDialog(null)}
                title={dialog === 'reject' ? 'Tolak transfer?' : 'Batalkan transfer?'}
                description="Stok belum berpindah, sehingga aman dibatalkan. Alasan dicatat di audit log."
                confirmLabel={dialog === 'reject' ? 'Tolak' : 'Batalkan transfer'}
                destructive
                processing={busy}
                onConfirm={() => act(dialog!, { reason })}
            >
                <Field label="Alasan" required>
                    <Textarea value={reason} onChange={(e) => setReason(e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
