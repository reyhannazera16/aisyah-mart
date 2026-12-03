import { qty as fmtQty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, InfoTip, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { ProofPicker } from '@/components/app/proof';
import { SerialField } from '@/components/app/serial-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, AlertTriangle, LoaderCircle, PackageMinus, PackagePlus, Paperclip, Trash2 } from 'lucide-react';
import { FormEvent, useState } from 'react';

type Line = {
    product_id: string;
    name: string;
    sku: string;
    base_unit_id: string;
    units: { unit_id: string; code: string; conversion: string }[];
    unit_id: string;
    qty: string;
    unit_price: string;
    discount: string;
    available: string;
    cost: string;
    notes: string;
    use_serial: boolean;
    serials: string[];
};

interface DocData {
    id: number;
    number: string;
    source: string;
    date: string;
    warehouse_id: number;
    supplier_id: number | null;
    customer_id: number | null;
    reference: string | null;
    extra_cost: string;
    notes: string | null;
    items: {
        product_id: number;
        unit_id: number;
        qty: string;
        unit_price: string;
        discount: string;
        notes: string | null;
        product: { sku: string; name: string; use_serial: boolean };
        base_unit_id: number;
        serials: string[];
        units: { unit_id: string; code: string; conversion: string }[];
        available: string;
        cost: string;
    }[];
}

interface Props {
    direction: 'in' | 'out';
    document: DocData | null;
    options: { sources: Option[]; warehouses: Option[]; suppliers: Option[]; customers: Option[] };
    defaults: { source?: string; warehouse_id?: string };
    can: { view_cost: boolean };
}

const today = () => new Date().toISOString().slice(0, 10);

export default function StockDocumentForm({ direction, document: doc, options, defaults, can }: Props) {
    const isIn = direction === 'in';
    const title = isIn ? 'Barang Masuk' : 'Barang Keluar';
    const idem = useIdempotency();
    const [confirmPost, setConfirmPost] = useState(false);

    const form = useForm({
        source: doc?.source ?? defaults.source ?? '',
        date: doc?.date?.slice(0, 10) ?? today(),
        warehouse_id: doc ? String(doc.warehouse_id) : (defaults.warehouse_id ?? options.warehouses[0]?.value ?? ''),
        supplier_id: doc?.supplier_id ? String(doc.supplier_id) : '',
        customer_id: doc?.customer_id ? String(doc.customer_id) : '',
        reference: doc?.reference ?? '',
        extra_cost: doc?.extra_cost ?? '',
        notes: doc?.notes ?? '',
        items: (doc?.items ?? []).map((i) => ({
            product_id: String(i.product_id),
            name: i.product.name,
            sku: i.product.sku,
            base_unit_id: String(i.base_unit_id),
            units: i.units,
            unit_id: String(i.unit_id),
            qty: String(Number(i.qty)),
            unit_price: String(Number(i.unit_price)),
            discount: String(Number(i.discount)),
            available: i.available,
            cost: i.cost,
            notes: i.notes ?? '',
            use_serial: i.product.use_serial,
            serials: i.serials ?? [],
        })) as Line[],
        attachments: [] as File[],
        proof_ids: [] as number[],
        post: false as boolean,
    });
    const d = form.data;
    const needSupplier = ['purchase', 'supplier_return'].includes(d.source);
    const needCustomer = d.source === 'customer_return';

    const addProduct = (p: ProductHit) => {
        const unitId = String(
            p.matched_unit?.unit_id ?? (isIn ? (p.units.find((u) => u.is_default_purchase)?.unit_id ?? p.base_unit_id) : p.base_unit_id),
        );
        const existing = d.items.findIndex((l) => l.product_id === String(p.id));
        if (existing >= 0) {
            // scan ulang barang yang sama → tambah qty
            form.setData(
                'items',
                d.items.map((l, i) =>
                    i === existing
                        ? {
                              ...l,
                              qty: String(Number(l.qty || 0) + 1),
                              serials: p.matched_serial && !l.serials.includes(p.matched_serial) ? [...l.serials, p.matched_serial] : l.serials,
                          }
                        : l,
                ),
            );
            return;
        }
        const units = p.units.map((u) => ({ unit_id: String(u.unit_id), code: u.code ?? '', conversion: String(u.conversion) }));
        if (!units.some((u) => u.unit_id === String(p.base_unit_id)))
            units.unshift({ unit_id: String(p.base_unit_id), code: p.unit ?? '', conversion: '1' });
        const conv = Number(units.find((u) => u.unit_id === unitId)?.conversion ?? 1);
        form.setData('items', [
            ...d.items,
            {
                product_id: String(p.id),
                name: p.name,
                sku: p.sku,
                base_unit_id: String(p.base_unit_id),
                units,
                unit_id: unitId,
                qty: '1',
                unit_price: isIn ? String(Number(p.last_purchase_price ?? 0) * conv || '') : '',
                discount: '0',
                available: p.available ?? '0',
                cost: String(p.current_cost ?? ''),
                notes: '',
                use_serial: Boolean(p.use_serial),
                serials: p.matched_serial ? [p.matched_serial] : [],
            },
        ]);
    };
    const upd = (i: number, patch: Partial<Line>) =>
        form.setData(
            'items',
            d.items.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );

    const conv = (l: Line) => Number(l.units.find((u) => u.unit_id === l.unit_id)?.conversion ?? 1);
    const lineNet = (l: Line) => Math.max(0, Number(l.qty || 0) * Number(l.unit_price || 0) - Number(l.discount || 0));
    const subtotal = d.items.reduce((s, l) => s + lineNet(l), 0);
    const total = subtotal + Number(d.extra_cost || 0);
    const estOut = d.items.reduce((s, l) => s + Number(l.qty || 0) * conv(l) * Number(l.cost || 0), 0);

    const submit = (post: boolean) => {
        form.transform(
            (data) =>
                ({
                    ...data,
                    post: post ? '1' : '0',
                    items: JSON.stringify(
                        data.items.map((l) => ({
                            product_id: l.product_id,
                            unit_id: l.unit_id,
                            qty: l.qty,
                            unit_price: l.unit_price || 0,
                            discount: l.discount || 0,
                            notes: l.notes,
                            serials: l.serials,
                        })),
                    ),
                }) as unknown as typeof data,
        );
        const url = doc ? `/inventory/${direction}/${doc.id}` : `/inventory/${direction}`;
        form.post(url, {
            forceFormData: true,
            preserveScroll: true,
            headers: idem.headers(),
            onSuccess: () => idem.renew(),
            onFinish: () => setConfirmPost(false),
        });
    };
    const onSubmit = (e: FormEvent) => {
        e.preventDefault();
        submit(false);
    };

    const errorList = Object.entries(form.errors);
    const Icon = isIn ? PackagePlus : PackageMinus;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title, href: `/inventory/${direction}` },
                { title: doc ? doc.number : 'Baru', href: '#' },
            ]}
        >
            <Head title={`${doc ? 'Ubah' : 'Catat'} ${title}`} />
            <form onSubmit={onSubmit} className="flex flex-col gap-6">
                <PageHeader
                    icon={Icon}
                    title={doc ? `Ubah ${doc.number}` : `Catat ${title.toLowerCase()}`}
                    description={
                        isIn
                            ? 'Stok bertambah dan HPP diperbarui otomatis setelah diposting. Simpan sebagai draft bila masih perlu dicek.'
                            : 'Stok berkurang dan dicatat dengan HPP saat ini setelah diposting. Setiap barang keluar wajib memiliki alasan.'
                    }
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <Link href={`/inventory/${direction}`}>Batal</Link>
                            </Button>
                            <Button type="submit" variant="outline" disabled={form.processing}>
                                Simpan draft
                            </Button>
                            <Button type="button" disabled={form.processing || d.items.length === 0} onClick={() => setConfirmPost(true)}>
                                {form.processing && <LoaderCircle className="animate-spin" />} Simpan & posting
                            </Button>
                        </>
                    }
                />

                {errorList.length > 0 && (
                    <div className="border-destructive/30 bg-destructive/5 text-destructive flex items-start gap-2 rounded-lg border p-3 text-sm">
                        <AlertCircle className="mt-0.5 size-4 shrink-0" />
                        <ul className="list-disc pl-4 text-xs">
                            {[...new Set(errorList.map(([, v]) => v))].slice(0, 6).map((e) => (
                                <li key={e}>{e}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <Panel className="grid gap-4 p-4 md:grid-cols-3 md:p-5">
                    <Field label={isIn ? 'Sumber barang masuk' : 'Alasan barang keluar'} required error={form.errors.source}>
                        <SelectInput value={d.source} onChange={(v) => form.setData('source', v)} options={options.sources} placeholder="Pilih…" />
                    </Field>
                    <Field label="Tanggal" required error={form.errors.date}>
                        <Input type="date" className="h-9" value={d.date} max={today()} onChange={(e) => form.setData('date', e.target.value)} />
                    </Field>
                    <Field label={isIn ? 'Gudang tujuan' : 'Gudang asal'} required error={form.errors.warehouse_id}>
                        <SelectInput value={d.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={options.warehouses} />
                    </Field>
                    {needSupplier && (
                        <Field label="Supplier" error={form.errors.supplier_id}>
                            <SelectInput
                                value={d.supplier_id}
                                onChange={(v) => form.setData('supplier_id', v)}
                                options={options.suppliers}
                                allowEmpty
                                placeholder="Pilih supplier"
                            />
                        </Field>
                    )}
                    {needCustomer && (
                        <Field label="Pelanggan" error={form.errors.customer_id}>
                            <SelectInput
                                value={d.customer_id}
                                onChange={(v) => form.setData('customer_id', v)}
                                options={options.customers}
                                allowEmpty
                                placeholder="Pilih pelanggan"
                            />
                        </Field>
                    )}
                    <Field label="No. referensi" error={form.errors.reference} help="No. faktur / surat jalan / dokumen asal">
                        <Input
                            className="h-9"
                            value={d.reference}
                            onChange={(e) => form.setData('reference', e.target.value)}
                            placeholder="Contoh: INV-2611-001"
                        />
                    </Field>
                    <Field label={isIn ? 'Catatan' : 'Keterangan / alasan'} required={!isIn} error={form.errors.notes} className="md:col-span-2">
                        <Textarea
                            value={d.notes}
                            onChange={(e) => form.setData('notes', e.target.value)}
                            placeholder={isIn ? 'Opsional' : 'Contoh: 3 botol pecah saat bongkar muat'}
                            className="min-h-9"
                        />
                    </Field>
                </Panel>

                <Panel
                    title="Daftar barang"
                    description={
                        isIn ? 'Harga per satuan yang dipilih, belum termasuk biaya tambahan.' : 'Stok tersedia mengikuti gudang yang dipilih.'
                    }
                    actions={<ProductPicker stock warehouseId={d.warehouse_id} onPick={addProduct} label="Tambah / scan barang" />}
                >
                    {d.items.length === 0 ? (
                        <p className="text-muted-foreground px-5 py-10 text-center text-sm">
                            Belum ada barang. Klik “Tambah / scan barang”, lalu scan barcode atau ketik nama produk.
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[760px] text-sm">
                                <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                    <tr>
                                        <th className="px-3 py-2 text-left">Barang</th>
                                        <th className="w-28 px-3 py-2 text-left">Satuan</th>
                                        <th className="w-28 px-3 py-2 text-right">Qty</th>
                                        {isIn ? (
                                            <>
                                                <th className="w-40 px-3 py-2 text-right">Harga beli</th>
                                                <th className="w-32 px-3 py-2 text-right">Diskon</th>
                                                <th className="w-32 px-3 py-2 text-right">Subtotal</th>
                                            </>
                                        ) : (
                                            <>
                                                <th className="w-32 px-3 py-2 text-right">Stok tersedia</th>
                                                {can.view_cost && (
                                                    <th className="w-36 px-3 py-2 text-right">
                                                        Est. HPP{' '}
                                                        <InfoTip text="Perkiraan nilai modal barang yang keluar, dihitung dari HPP saat ini. Nilai final dihitung saat posting." />
                                                    </th>
                                                )}
                                            </>
                                        )}
                                        <th className="w-10" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {d.items.map((l, i) => {
                                        const baseQty = Number(l.qty || 0) * conv(l);
                                        const short = !isIn && l.available !== '' && baseQty > Number(l.available);
                                        return (
                                            <tr key={l.product_id} className={cn(short && 'bg-destructive/5')}>
                                                <td className="px-3 py-2">
                                                    <div className="font-medium">{l.name}</div>
                                                    <div className="text-muted-foreground text-xs">
                                                        {l.sku}
                                                        {conv(l) !== 1 && ` · = ${fmtQty(baseQty)} satuan dasar`}
                                                    </div>
                                                    {l.use_serial && (
                                                        <SerialField
                                                            value={l.serials}
                                                            onChange={(serials) => upd(i, { serials })}
                                                            expected={Math.round(baseQty)}
                                                            productId={Number(l.product_id)}
                                                            warehouseId={d.warehouse_id}
                                                            direction={isIn ? 'in' : 'out'}
                                                            productName={l.name}
                                                        />
                                                    )}
                                                    {form.errors[`items.${i}.product_id` as keyof typeof form.errors] && (
                                                        <p className="text-destructive text-xs">
                                                            {form.errors[`items.${i}.product_id` as keyof typeof form.errors]}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {l.units.length > 1 ? (
                                                        <SelectInput
                                                            value={l.unit_id}
                                                            onChange={(v) => upd(i, { unit_id: v })}
                                                            options={l.units.map((u) => ({
                                                                value: u.unit_id,
                                                                label:
                                                                    u.code +
                                                                    (u.conversion !== '1' && Number(u.conversion) !== 1
                                                                        ? ` (${fmtQty(u.conversion)})`
                                                                        : ''),
                                                            }))}
                                                        />
                                                    ) : (
                                                        <span>{l.units[0]?.code}</span>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    <Input
                                                        className={cn('tabular h-9 text-right', short && 'border-destructive')}
                                                        type="number"
                                                        min={0}
                                                        step="any"
                                                        value={l.qty}
                                                        onChange={(e) => upd(i, { qty: e.target.value })}
                                                    />
                                                </td>
                                                {isIn ? (
                                                    <>
                                                        <td className="px-3 py-2">
                                                            <MoneyInput value={l.unit_price} onChange={(v) => upd(i, { unit_price: v })} />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <MoneyInput value={l.discount} onChange={(v) => upd(i, { discount: v })} />
                                                        </td>
                                                        <td className="tabular px-3 py-2 text-right font-medium">{rupiah(lineNet(l))}</td>
                                                    </>
                                                ) : (
                                                    <>
                                                        <td
                                                            className={cn(
                                                                'tabular px-3 py-2 text-right',
                                                                short ? 'text-destructive font-medium' : 'text-muted-foreground',
                                                            )}
                                                        >
                                                            {short && <AlertTriangle className="mr-1 inline size-3.5" />}
                                                            {fmtQty(l.available)}
                                                        </td>
                                                        {can.view_cost && (
                                                            <td className="tabular px-3 py-2 text-right">{rupiah(baseQty * Number(l.cost || 0))}</td>
                                                        )}
                                                    </>
                                                )}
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
                                                        aria-label="Hapus baris"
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
                    {d.items.length > 0 && (
                        <div className="flex flex-col gap-4 border-t p-4 md:flex-row md:items-start md:justify-between md:p-5">
                            <div className="grid w-full max-w-md gap-2">
                                <ProofPicker
                                    value={d.proof_ids}
                                    onChange={(ids) => form.setData('proof_ids', ids)}
                                    required={!d.attachments.length}
                                    error={form.errors.proof_ids ?? form.errors['proof_ids.0' as keyof typeof form.errors]}
                                    label="Bukti (foto nota, surat jalan, atau kondisi barang)"
                                />
                                <label className="hover:bg-muted/50 flex cursor-pointer items-center gap-2 rounded-md border border-dashed px-3 py-2 text-sm">
                                    <Paperclip className="text-muted-foreground size-4" />
                                    {d.attachments.length ? `${d.attachments.length} lampiran dipilih` : 'Lampirkan dokumen (PDF/foto, maks 5 MB)'}
                                    <input
                                        type="file"
                                        multiple
                                        accept="application/pdf,image/jpeg,image/png,image/webp"
                                        className="hidden"
                                        onChange={(e) => form.setData('attachments', Array.from(e.target.files ?? []).slice(0, 5))}
                                    />
                                </label>
                            </div>
                            {isIn ? (
                                <div className="grid w-full max-w-sm gap-2 text-sm">
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">Subtotal barang</span>
                                        <span className="tabular">{rupiah(subtotal)}</span>
                                    </div>
                                    <div className="flex items-center justify-between gap-3">
                                        <span className="text-muted-foreground flex items-center gap-1">
                                            Biaya tambahan{' '}
                                            <InfoTip text="Ongkir, bongkar muat, dll. Dibagi ke setiap barang sesuai porsi nilainya sehingga masuk ke HPP." />
                                        </span>
                                        <MoneyInput className="w-40" value={d.extra_cost} onChange={(v) => form.setData('extra_cost', v)} />
                                    </div>
                                    <div className="flex justify-between border-t pt-2 text-base font-semibold">
                                        <span>Total nilai masuk</span>
                                        <span className="tabular">{rupiah(total)}</span>
                                    </div>
                                </div>
                            ) : (
                                can.view_cost && (
                                    <div className="text-sm">
                                        <span className="text-muted-foreground">Perkiraan nilai modal keluar: </span>
                                        <span className="tabular font-semibold">{rupiah(estOut)}</span>
                                    </div>
                                )
                            )}
                        </div>
                    )}
                </Panel>
            </form>

            <ConfirmDialog
                open={confirmPost}
                onOpenChange={setConfirmPost}
                title={`Posting ${title.toLowerCase()}?`}
                description={
                    isIn
                        ? `Stok ${d.items.length} barang akan bertambah dan HPP dihitung ulang. Setelah diposting, dokumen tidak bisa diubah — koreksi dilakukan dengan pembatalan.`
                        : `Stok ${d.items.length} barang akan berkurang. Setelah diposting, dokumen tidak bisa diubah — koreksi dilakukan dengan pembatalan.`
                }
                confirmLabel="Ya, posting sekarang"
                processing={form.processing}
                onConfirm={() => submit(true)}
            />
        </AppLayout>
    );
}
