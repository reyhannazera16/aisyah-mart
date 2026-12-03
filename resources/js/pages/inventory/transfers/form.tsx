import { qty, useIdempotency } from '@/components/app/inventory';
import { Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, ArrowRight, LoaderCircle, Trash2, Truck } from 'lucide-react';

type Line = { product_id: string; name: string; sku: string; unit: string; available: string; qty: string; notes: string };

interface Props {
    transfer: {
        id: number;
        number: string;
        date: string;
        from_warehouse_id: number;
        to_warehouse_id: number;
        notes: string | null;
        items: { product_id: number; qty_requested: string; notes: string | null; product: { sku: string; name: string } }[];
    } | null;
    warehouses: Option[];
}

export default function TransferForm({ transfer, warehouses }: Props) {
    const idem = useIdempotency();
    const form = useForm({
        date: transfer?.date?.slice(0, 10) ?? new Date().toISOString().slice(0, 10),
        from_warehouse_id: transfer ? String(transfer.from_warehouse_id) : (warehouses[0]?.value ?? ''),
        to_warehouse_id: transfer ? String(transfer.to_warehouse_id) : (warehouses[1]?.value ?? ''),
        notes: transfer?.notes ?? '',
        items: (transfer?.items ?? []).map((i) => ({
            product_id: String(i.product_id),
            name: i.product.name,
            sku: i.product.sku,
            unit: '',
            available: '',
            qty: String(Number(i.qty_requested)),
            notes: i.notes ?? '',
        })) as Line[],
        submit: false as boolean,
    });
    const d = form.data;

    const add = (p: ProductHit) => {
        if (d.items.some((l) => l.product_id === String(p.id))) return;
        form.setData('items', [
            ...d.items,
            { product_id: String(p.id), name: p.name, sku: p.sku, unit: p.unit ?? '', available: p.available ?? '0', qty: '1', notes: '' },
        ]);
    };
    const save = (submit: boolean) => {
        form.transform((data) => ({ ...data, submit }));
        const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => idem.renew() };
        if (transfer) form.put(`/inventory/transfers/${transfer.id}`, opts);
        else form.post('/inventory/transfers', opts);
    };
    const errors = Object.values(form.errors);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Transfer gudang', href: '/inventory/transfers' },
                { title: transfer?.number ?? 'Baru', href: '#' },
            ]}
        >
            <Head title="Transfer gudang" />
            <PageHeader
                icon={Truck}
                title={transfer ? `Ubah ${transfer.number}` : 'Buat transfer gudang'}
                description="Stok belum berpindah sampai barang dikirim. Setelah diajukan, transfer menunggu persetujuan atasan."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href="/inventory/transfers">Batal</Link>
                        </Button>
                        <Button variant="outline" disabled={form.processing} onClick={() => save(false)}>
                            Simpan draft
                        </Button>
                        <Button disabled={form.processing || d.items.length === 0} onClick={() => save(true)}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Ajukan transfer
                        </Button>
                    </>
                }
            />
            {errors.length > 0 && (
                <div className="border-destructive/30 bg-destructive/5 text-destructive flex items-start gap-2 rounded-lg border p-3 text-sm">
                    <AlertCircle className="mt-0.5 size-4 shrink-0" />
                    <ul className="list-disc pl-4 text-xs">
                        {[...new Set(errors)].slice(0, 5).map((e) => (
                            <li key={e}>{e}</li>
                        ))}
                    </ul>
                </div>
            )}
            <Panel className="grid items-end gap-4 p-4 md:grid-cols-[1fr_auto_1fr_180px] md:p-5">
                <Field label="Dari gudang" required error={form.errors.from_warehouse_id}>
                    <SelectInput
                        value={d.from_warehouse_id}
                        onChange={(v) => form.setData({ ...d, from_warehouse_id: v, items: [] })}
                        options={warehouses}
                    />
                </Field>
                <ArrowRight className="text-muted-foreground mb-2 hidden size-5 md:block" />
                <Field label="Ke gudang" required error={form.errors.to_warehouse_id}>
                    <SelectInput
                        value={d.to_warehouse_id}
                        onChange={(v) => form.setData('to_warehouse_id', v)}
                        options={warehouses.filter((w) => w.value !== d.from_warehouse_id)}
                    />
                </Field>
                <Field label="Tanggal" required error={form.errors.date}>
                    <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                </Field>
                <Field label="Catatan" className="md:col-span-4">
                    <Textarea
                        value={d.notes}
                        onChange={(e) => form.setData('notes', e.target.value)}
                        className="min-h-9"
                        placeholder="Contoh: Isi ulang stok toko cabang"
                    />
                </Field>
            </Panel>
            <Panel
                title="Barang yang dipindahkan"
                actions={<ProductPicker stock warehouseId={d.from_warehouse_id} onPick={add} label="Tambah / scan barang" />}
            >
                {d.items.length === 0 ? (
                    <p className="text-muted-foreground px-5 py-10 text-center text-sm">Belum ada barang.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[600px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Barang</th>
                                    <th className="px-3 py-2 text-right">Stok di gudang asal</th>
                                    <th className="w-32 px-3 py-2 text-right">Qty</th>
                                    <th className="px-3 py-2 text-left">Catatan</th>
                                    <th className="w-10" />
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {d.items.map((l, i) => {
                                    const short = l.available !== '' && Number(l.qty) > Number(l.available);
                                    const upd = (patch: Partial<Line>) =>
                                        form.setData(
                                            'items',
                                            d.items.map((x, j) => (j === i ? { ...x, ...patch } : x)),
                                        );
                                    return (
                                        <tr key={l.product_id}>
                                            <td className="px-3 py-2">
                                                <div className="font-medium">{l.name}</div>
                                                <div className="text-muted-foreground text-xs">{l.sku}</div>
                                            </td>
                                            <td className={cn('tabular px-3 py-2 text-right', short && 'text-destructive font-medium')}>
                                                {l.available === '' ? '—' : `${qty(l.available)} ${l.unit}`}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    step="any"
                                                    className={cn('tabular h-9 text-right', short && 'border-destructive')}
                                                    value={l.qty}
                                                    onChange={(e) => upd({ qty: e.target.value })}
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                <Input className="h-9" value={l.notes} onChange={(e) => upd({ notes: e.target.value })} />
                                            </td>
                                            <td className="px-2">
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    className="text-destructive size-8"
                                                    onClick={() =>
                                                        form.setData(
                                                            'items',
                                                            d.items.filter((_, j) => j !== i),
                                                        )
                                                    }
                                                >
                                                    <Trash2 />
                                                </Button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>
        </AppLayout>
    );
}
