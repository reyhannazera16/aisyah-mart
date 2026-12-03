import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel, SearchInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, router } from '@inertiajs/react';
import { CheckCircle2, ClipboardCheck, Printer, Save, Send, Trash2, Undo2 } from 'lucide-react';
import { useMemo, useState } from 'react';

interface Item {
    id: number;
    product_id: number;
    sku: string;
    name: string;
    unit: string | null;
    rack: string | null;
    system_qty: string;
    physical_qty: string | null;
    difference: string;
    unit_cost: string | null;
    difference_value: string | null;
    notes: string | null;
}

interface Props {
    opname: {
        id: number;
        number: string;
        date: string;
        status: string;
        status_label: string;
        notes: string | null;
        reject_reason: string | null;
        total_difference_value: string | null;
        warehouse: { name: string };
        creator: { name: string } | null;
        submitter: { name: string } | null;
        approver: { name: string } | null;
        submitted_at: string | null;
        approved_at: string | null;
        items: Item[];
    };
    can: { count: boolean; approve: boolean; delete: boolean; view_cost: boolean };
}

export default function OpnameShow({ opname: o, can }: Props) {
    const idem = useIdempotency();
    const [counts, setCounts] = useState<Record<number, { physical_qty: string; notes: string }>>(
        Object.fromEntries(
            o.items.map((i) => [i.id, { physical_qty: i.physical_qty === null ? '' : String(Number(i.physical_qty)), notes: i.notes ?? '' }]),
        ),
    );
    const [q, setQ] = useState('');
    const [onlyDiff, setOnlyDiff] = useState(false);
    const [busy, setBusy] = useState(false);
    const [dialog, setDialog] = useState<null | 'submit' | 'approve' | 'reject' | 'delete'>(null);
    const [reason, setReason] = useState('');

    const rows = useMemo(
        () =>
            o.items.map((i) => {
                const phys = can.count ? counts[i.id]?.physical_qty : (i.physical_qty ?? '');
                const diff = phys === '' || phys === null ? null : Number(phys) - Number(i.system_qty);
                return { ...i, phys, diff, value: diff !== null && i.unit_cost !== null ? diff * Number(i.unit_cost) : null };
            }),
        [o.items, counts, can.count],
    );

    const filtered = rows.filter(
        (r) =>
            (!q || r.name.toLowerCase().includes(q.toLowerCase()) || r.sku.toLowerCase() === q.toLowerCase()) &&
            (!onlyDiff || (r.diff !== null && r.diff !== 0)),
    );
    const counted = rows.filter((r) => r.phys !== '' && r.phys !== null).length;
    const plus = rows.reduce((s, r) => s + (r.value && r.value > 0 ? r.value : 0), 0);
    const minus = rows.reduce((s, r) => s + (r.value && r.value < 0 ? r.value : 0), 0);

    const save = (submit = false) =>
        router.put(`/inventory/opnames/${o.id}/counts`, { counts, submit } as never, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                setDialog(null);
            },
        });
    const post = (action: 'approve' | 'reject', data: Record<string, string> = {}) =>
        router.post(`/inventory/opnames/${o.id}/${action}`, data, {
            preserveScroll: true,
            headers: idem.headers(),
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                setDialog(null);
                idem.renew();
            },
        });

    // Scan barcode/SKU lalu Enter → lompat ke baris & fokus kolom stok fisik
    const jump = () => {
        const hit = rows.find((r) => r.sku.toLowerCase() === q.trim().toLowerCase());
        if (hit) {
            const el = document.getElementById(`phys-${hit.id}`) as HTMLInputElement | null;
            el?.focus();
            el?.select();
        }
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Stock opname', href: '/inventory/opnames' },
                { title: o.number, href: '#' },
            ]}
        >
            <Head title={o.number} />
            <PageHeader
                icon={ClipboardCheck}
                title={o.number}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {o.warehouse.name} · {dateTime(o.date)} · <DocStatus status={o.status} label={o.status_label} />
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" onClick={() => window.print()}>
                            <Printer /> Cetak lembar hitung
                        </Button>
                        {can.delete && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('delete')}>
                                <Trash2 /> Hapus
                            </Button>
                        )}
                        {can.count && (
                            <Button variant="outline" disabled={busy} onClick={() => save(false)}>
                                <Save /> Simpan hitungan
                            </Button>
                        )}
                        {can.count && (
                            <Button disabled={busy || counted < rows.length} onClick={() => setDialog('submit')}>
                                <Send /> Ajukan
                            </Button>
                        )}
                        {can.approve && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('reject')}>
                                <Undo2 /> Kembalikan
                            </Button>
                        )}
                        {can.approve && (
                            <Button disabled={busy} onClick={() => setDialog('approve')}>
                                <CheckCircle2 /> Setujui & posting
                            </Button>
                        )}
                    </>
                }
            />

            {o.reject_reason && o.status === 'draft' && (
                <div className="bg-warning/10 text-warning rounded-lg px-4 py-3 text-sm">Dikembalikan untuk dihitung ulang: {o.reject_reason}</div>
            )}
            {o.status === 'approved' && (
                <div className="bg-success/10 text-success rounded-lg px-4 py-3 text-sm">
                    Disetujui oleh {o.approver?.name} pada {dateTime(o.approved_at)}. Selisih sudah diposting ke kartu stok.
                </div>
            )}

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label="Sudah dihitung" value={`${counted} / ${rows.length}`} />
                <Stat label="Barang selisih" value={String(rows.filter((r) => r.diff !== null && r.diff !== 0).length)} />
                {can.view_cost && <Stat label="Nilai lebih" value={rupiah(plus)} tone="text-success" />}
                {can.view_cost && <Stat label="Nilai kurang (kerugian)" value={rupiah(minus)} tone="text-destructive" />}
            </div>

            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center">
                    <div className="sm:w-80" onKeyDown={(e) => e.key === 'Enter' && jump()}>
                        <SearchInput value={q} onChange={setQ} placeholder="Cari / scan SKU lalu Enter…" />
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={onlyDiff} onChange={(e) => setOnlyDiff(e.target.checked)} /> Hanya yang selisih
                    </label>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[760px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-3 py-2 text-left">Barang</th>
                                <th className="px-3 py-2 text-right">Stok sistem</th>
                                <th className="w-36 px-3 py-2 text-right">Stok fisik</th>
                                <th className="px-3 py-2 text-right">Selisih</th>
                                {can.view_cost && <th className="px-3 py-2 text-right">Nilai selisih</th>}
                                <th className="px-3 py-2 text-left">Catatan</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {filtered.map((r) => (
                                <tr key={r.id} className={cn(r.diff !== null && r.diff !== 0 && 'bg-warning/5')}>
                                    <td className="px-3 py-2">
                                        <div className="font-medium">{r.name}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {r.sku}
                                            {r.rack ? ` · Rak ${r.rack}` : ''}
                                        </div>
                                    </td>
                                    <td className="tabular text-muted-foreground px-3 py-2 text-right">
                                        {qty(r.system_qty)} {r.unit}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {can.count ? (
                                            <Input
                                                id={`phys-${r.id}`}
                                                type="number"
                                                min={0}
                                                step="any"
                                                className="tabular ml-auto h-8 w-28 text-right"
                                                value={counts[r.id]?.physical_qty ?? ''}
                                                onChange={(e) => setCounts({ ...counts, [r.id]: { ...counts[r.id], physical_qty: e.target.value } })}
                                            />
                                        ) : (
                                            <span className="tabular font-medium">{qty(r.phys)}</span>
                                        )}
                                    </td>
                                    <td
                                        className={cn(
                                            'tabular px-3 py-2 text-right font-medium',
                                            r.diff !== null && r.diff > 0 && 'text-success',
                                            r.diff !== null && r.diff < 0 && 'text-destructive',
                                        )}
                                    >
                                        {r.diff === null ? '—' : r.diff === 0 ? 'Sesuai' : `${r.diff > 0 ? '+' : ''}${qty(r.diff)}`}
                                    </td>
                                    {can.view_cost && (
                                        <td className="tabular px-3 py-2 text-right">{r.value === null || r.value === 0 ? '—' : rupiah(r.value)}</td>
                                    )}
                                    <td className="px-3 py-2">
                                        {can.count ? (
                                            <Input
                                                className="h-8"
                                                value={counts[r.id]?.notes ?? ''}
                                                onChange={(e) => setCounts({ ...counts, [r.id]: { ...counts[r.id], notes: e.target.value } })}
                                                placeholder="Opsional"
                                            />
                                        ) : (
                                            <span className="text-muted-foreground text-xs">{r.notes}</span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Panel>

            <ConfirmDialog
                open={dialog === 'submit'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Ajukan hasil opname?"
                description="Hasil hitung tidak bisa diubah setelah diajukan, kecuali dikembalikan oleh penyetuju."
                confirmLabel="Ajukan"
                processing={busy}
                onConfirm={() => save(true)}
            />
            <ConfirmDialog
                open={dialog === 'approve'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Setujui & posting penyesuaian?"
                description={`Stok sistem akan disesuaikan dengan hasil hitung fisik${can.view_cost ? ` (nilai bersih ${rupiah(plus + minus)})` : ''}. Penyesuaian tercatat di kartu stok sebagai Stock opname.`}
                confirmLabel="Setujui & posting"
                processing={busy}
                onConfirm={() => post('approve')}
            />
            <ConfirmDialog
                open={dialog === 'reject'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Kembalikan untuk dihitung ulang?"
                confirmLabel="Kembalikan"
                destructive
                processing={busy}
                onConfirm={() => post('reject', { reason })}
            >
                <Field label="Alasan" required>
                    <Textarea value={reason} onChange={(e) => setReason(e.target.value)} />
                </Field>
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'delete'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Hapus opname ini?"
                description="Belum ada stok yang berubah."
                confirmLabel="Hapus"
                destructive
                onConfirm={() => router.delete(`/inventory/opnames/${o.id}`)}
            />
        </AppLayout>
    );
}

function Stat({ label, value, tone }: { label: string; value: string; tone?: string }) {
    return (
        <div className="bg-card rounded-xl border p-4">
            <div className="text-muted-foreground text-sm">{label}</div>
            <div className={cn('tabular mt-1 text-xl font-semibold', tone)}>{value}</div>
        </div>
    );
}
