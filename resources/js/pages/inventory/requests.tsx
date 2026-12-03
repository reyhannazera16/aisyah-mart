import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, EmptyState, Field, PageHeader, Pagination, Panel, SelectInput, useFilters } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import AppLayout from '@/layouts/app-layout';
import { date } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, ClipboardList, LoaderCircle, Plus, Send, Trash2, X } from 'lucide-react';
import { useState } from 'react';

interface Item {
    id: number;
    product_id: number;
    name: string;
    sku: string;
    unit: string | null;
    qty: string;
    approved_qty: string | null;
    notes: string | null;
    stock: Record<string, string>;
}
interface Row {
    id: number;
    number: string;
    date: string;
    needed_date: string | null;
    warehouse: { id: number; name: string };
    source: string | null;
    status: string;
    status_label: string;
    notes: string | null;
    reject_reason: string | null;
    creator: string | null;
    approver: string | null;
    approved_at: string | null;
    transfer: { id: number; number: string; status: string } | null;
    items: Item[];
    can: { submit: boolean; cancel: boolean; approve: boolean };
}
interface Props {
    rows: Paginated<Row>;
    filters: { status: string; warehouse_id: string };
    warehouses: Option[];
    statuses: Option[];
    can: { create: boolean };
}
type Line = { product_id: number; name: string; sku: string; unit: string; qty: string; notes: string };
const tone: Record<string, string> = {
    draft: 'draft',
    submitted: 'submitted',
    approved: 'approved',
    fulfilled: 'posted',
    rejected: 'rejected',
    cancelled: 'cancelled',
};

export default function StockRequests({ rows, filters, warehouses, statuses, can }: Props) {
    const [f, setF] = useFilters(filters);
    const idem = useIdempotency();
    const today = new Date().toISOString().slice(0, 10);
    const [creating, setCreating] = useState(false);
    const [approving, setApproving] = useState<Row | null>(null);
    const [rejecting, setRejecting] = useState<Row | null>(null);
    const form = useForm({
        date: today,
        needed_date: '',
        warehouse_id: warehouses[0]?.value ?? '',
        notes: '',
        submit: true as boolean,
        items: [] as Line[],
    });
    const approve = useForm({ source_warehouse_id: '', qty: {} as Record<string, string> });
    const reject = useForm({ reason: '' });
    const opts = {
        preserveScroll: true,
        headers: idem.headers(),
        onSuccess: () => (idem.renew(), setCreating(false), setApproving(null), setRejecting(null)),
    };
    const act = (r: Row, a: string) => router.post(`/inventory/requests/${r.id}/${a}`, {}, opts);
    const add = (p: ProductHit) => {
        if (form.data.items.some((l) => l.product_id === p.id)) return;
        form.setData('items', [...form.data.items, { product_id: p.id, name: p.name, sku: p.sku, unit: p.unit ?? '', qty: '1', notes: '' }]);
    };
    const openApprove = (r: Row) => {
        // gudang pemasok default: gudang lain dengan stok paling banyak untuk barang pertama
        const first = r.items[0];
        const best = Object.entries(first?.stock ?? {})
            .filter(([w]) => w !== String(r.warehouse.id))
            .sort((a, b) => Number(b[1]) - Number(a[1]))[0]?.[0];
        approve.setData({ source_warehouse_id: best ?? '', qty: Object.fromEntries(r.items.map((i) => [String(i.id), String(Number(i.qty))])) });
        approve.clearErrors();
        setApproving(r);
    };
    const src = approve.data.source_warehouse_id;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Persediaan', href: '/inventory' },
                { title: 'Permintaan barang', href: '/inventory/requests' },
            ]}
        >
            <Head title="Permintaan barang" />
            <PageHeader
                icon={ClipboardList}
                title="Permintaan barang"
                description="Cabang/gudang meminta stok ke gudang lain. Setelah disetujui, sistem membuat transfer stok yang tinggal dikirim dan diterima."
                actions={
                    can.create && (
                        <Button onClick={() => (form.reset(), form.clearErrors(), setCreating(true))}>
                            <Plus /> Buat permintaan
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SelectInput
                        className="sm:w-48"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                    <SelectInput
                        className="sm:w-56"
                        value={f.warehouse_id}
                        onChange={(warehouse_id) => setF({ warehouse_id })}
                        options={warehouses}
                        allowEmpty
                        emptyLabel="Semua peminta"
                        placeholder="Gudang peminta"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={ClipboardList} title="Belum ada permintaan barang" />
                ) : (
                    <ul className="divide-y">
                        {rows.data.map((r) => (
                            <li key={r.id} className="p-4">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-mono text-sm font-medium">{r.number}</span>
                                            <DocStatus status={tone[r.status] ?? 'draft'} label={r.status_label} />
                                        </div>
                                        <div className="text-muted-foreground text-xs">
                                            {r.warehouse.name} meminta · {date(r.date)}
                                            {r.needed_date ? ` · dibutuhkan ${date(r.needed_date, 'short')}` : ''} · oleh {r.creator ?? '—'}
                                            {r.source ? ` · dipenuhi dari ${r.source}` : ''}
                                        </div>
                                        {r.notes && <div className="text-muted-foreground text-xs">{r.notes}</div>}
                                        {r.reject_reason && <div className="text-destructive text-xs">Ditolak: {r.reject_reason}</div>}
                                    </div>
                                    <div className="flex flex-wrap gap-1">
                                        {r.transfer && (
                                            <Button size="sm" variant="outline" asChild>
                                                <Link href={`/inventory/transfers/${r.transfer.id}`}>Transfer {r.transfer.number}</Link>
                                            </Button>
                                        )}
                                        {r.can.cancel && (
                                            <Button size="sm" variant="ghost" onClick={() => act(r, 'cancel')}>
                                                <X /> Batalkan
                                            </Button>
                                        )}
                                        {r.can.submit && (
                                            <Button size="sm" onClick={() => act(r, 'submit')}>
                                                <Send /> Ajukan
                                            </Button>
                                        )}
                                        {r.can.approve && (
                                            <>
                                                <Button size="sm" variant="outline" onClick={() => (reject.reset(), setRejecting(r))}>
                                                    Tolak
                                                </Button>
                                                <Button size="sm" onClick={() => openApprove(r)}>
                                                    <Check /> Setujui
                                                </Button>
                                            </>
                                        )}
                                    </div>
                                </div>
                                <table className="mt-2 w-full text-sm">
                                    <tbody className="divide-y">
                                        {r.items.map((i) => (
                                            <tr key={i.id}>
                                                <td className="py-1">
                                                    {i.name} <span className="text-muted-foreground text-xs">{i.sku}</span>
                                                    {i.notes && <span className="text-muted-foreground text-xs"> · {i.notes}</span>}
                                                </td>
                                                <td className="tabular py-1 text-right whitespace-nowrap">
                                                    {qty(i.qty)} {i.unit}
                                                    {i.approved_qty !== null && Number(i.approved_qty) !== Number(i.qty) && (
                                                        <span className="text-muted-foreground text-xs"> (disetujui {qty(i.approved_qty)})</span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </li>
                        ))}
                    </ul>
                )}
                <Pagination data={rows} />
            </Panel>

            <Sheet open={creating} onOpenChange={setCreating}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-lg">
                    <SheetHeader className="border-b">
                        <SheetTitle>Permintaan barang</SheetTitle>
                        <SheetDescription>Jumlah dalam satuan dasar. Gudang pemasok dipilih oleh penyetuju.</SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 p-4">
                        <Field label="Gudang / cabang yang meminta" required error={form.errors.warehouse_id}>
                            <SelectInput value={form.data.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={warehouses} />
                        </Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Tanggal" required error={form.errors.date}>
                                <Input type="date" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                            </Field>
                            <Field label="Dibutuhkan" error={form.errors.needed_date}>
                                <Input type="date" value={form.data.needed_date} onChange={(e) => form.setData('needed_date', e.target.value)} />
                            </Field>
                        </div>
                        <Field label="Barang" required error={form.errors.items}>
                            <ProductPicker stock onPick={add} label="Tambah / scan barang" />
                        </Field>
                        {form.data.items.map((l, i) => (
                            <div key={l.product_id} className="grid grid-cols-[1fr_90px_32px] items-center gap-2 text-sm">
                                <div className="min-w-0">
                                    <div className="truncate font-medium">{l.name}</div>
                                    <Input
                                        className="mt-1 h-7 text-xs"
                                        placeholder="Catatan (opsional)"
                                        value={l.notes}
                                        onChange={(e) =>
                                            form.setData(
                                                'items',
                                                form.data.items.map((x, j) => (j === i ? { ...x, notes: e.target.value } : x)),
                                            )
                                        }
                                    />
                                </div>
                                <Input
                                    type="number"
                                    min={0}
                                    step="any"
                                    className="h-9 text-right"
                                    value={l.qty}
                                    onChange={(e) =>
                                        form.setData(
                                            'items',
                                            form.data.items.map((x, j) => (j === i ? { ...x, qty: e.target.value } : x)),
                                        )
                                    }
                                    aria-label={`Qty ${l.name}`}
                                />
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    className="text-destructive size-8"
                                    aria-label="Hapus"
                                    onClick={() =>
                                        form.setData(
                                            'items',
                                            form.data.items.filter((_, j) => j !== i),
                                        )
                                    }
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        ))}
                        {Object.entries(form.errors).find(([k]) => k.startsWith('items.'))?.[1] && (
                            <p className="text-destructive text-xs">{Object.entries(form.errors).find(([k]) => k.startsWith('items.'))?.[1]}</p>
                        )}
                        <Field label="Catatan">
                            <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button
                            variant="outline"
                            disabled={form.processing}
                            onClick={() => (form.transform((x) => ({ ...x, submit: false })), form.post('/inventory/requests', opts))}
                        >
                            Simpan draft
                        </Button>
                        <Button
                            disabled={form.processing || !form.data.items.length}
                            onClick={() => (form.transform((x) => ({ ...x, submit: true })), form.post('/inventory/requests', opts))}
                        >
                            {form.processing && <LoaderCircle className="animate-spin" />} Ajukan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>

            <ConfirmDialog
                open={!!approving}
                onOpenChange={(v) => !v && setApproving(null)}
                title={`Setujui ${approving?.number}?`}
                description="Transfer stok dibuat dari gudang pemasok ke peminta dan langsung disetujui."
                confirmLabel="Setujui & buat transfer"
                processing={approve.processing}
                onConfirm={() => approve.post(`/inventory/requests/${approving!.id}/approve`, opts)}
            >
                <div className="grid gap-3">
                    <Field label="Dikirim dari gudang" required error={approve.errors.source_warehouse_id}>
                        <SelectInput
                            value={src}
                            onChange={(v) => approve.setData('source_warehouse_id', v)}
                            options={warehouses.filter((w) => w.value !== String(approving?.warehouse.id))}
                        />
                    </Field>
                    {approving?.items.map((i) => (
                        <div key={i.id} className="grid grid-cols-[1fr_90px] items-center gap-2 text-sm">
                            <div>
                                {i.name}
                                <div className="text-muted-foreground text-xs">
                                    diminta {qty(i.qty)} · stok di gudang pemasok {src ? qty(i.stock[src] ?? 0) : '—'}
                                </div>
                            </div>
                            <Input
                                type="number"
                                min={0}
                                step="any"
                                className="h-9 text-right"
                                value={approve.data.qty[String(i.id)] ?? ''}
                                onChange={(e) => approve.setData('qty', { ...approve.data.qty, [String(i.id)]: e.target.value })}
                                aria-label={`Qty disetujui ${i.name}`}
                            />
                        </div>
                    ))}
                    {Object.values(approve.errors).find(Boolean) && !approve.errors.source_warehouse_id && (
                        <p className="text-destructive text-xs">{Object.values(approve.errors).find(Boolean)}</p>
                    )}
                </div>
            </ConfirmDialog>
            <ConfirmDialog
                open={!!rejecting}
                onOpenChange={(v) => !v && setRejecting(null)}
                title={`Tolak ${rejecting?.number}?`}
                destructive
                confirmLabel="Tolak"
                processing={reject.processing}
                onConfirm={() => reject.post(`/inventory/requests/${rejecting!.id}/reject`, opts)}
            >
                <Field label="Alasan" required error={reject.errors.reason}>
                    <Input value={reject.data.reason} onChange={(e) => reject.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
