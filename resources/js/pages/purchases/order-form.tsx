import { useIdempotency } from '@/components/app/inventory';
import { Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, ClipboardList, LoaderCircle, Trash2 } from 'lucide-react';

type Line = {
    product_id: number;
    name: string;
    sku: string;
    units: { unit_id: number; code: string | null; conversion: string }[];
    unit_id: string;
    qty: string;
    unit_price: string;
    discount: string;
    tax_rate: string;
};
interface Props {
    order: null | {
        id: number;
        number: string;
        supplier_id: number;
        warehouse_id: number;
        date: string;
        expected_date: string | null;
        notes: string | null;
        items: {
            product_id: number;
            unit_id: number;
            qty: string;
            unit_price: string;
            discount: string;
            tax_rate: string;
            product: { sku: string; name: string; base_unit_id: number; units: { unit_id: number; conversion: string; unit: { code: string } }[] };
        }[];
    };
    suppliers: Option[];
    warehouses: Option[];
}

export default function OrderForm({ order, suppliers, warehouses }: Props) {
    const idem = useIdempotency();
    const form = useForm({
        supplier_id: order ? String(order.supplier_id) : '',
        warehouse_id: order ? String(order.warehouse_id) : (warehouses[0]?.value ?? ''),
        date: order?.date?.slice(0, 10) ?? new Date().toISOString().slice(0, 10),
        expected_date: order?.expected_date?.slice(0, 10) ?? '',
        notes: order?.notes ?? '',
        items: (order?.items ?? []).map((i) => ({
            product_id: i.product_id,
            name: i.product.name,
            sku: i.product.sku,
            units: i.product.units.map((u) => ({ unit_id: u.unit_id, code: u.unit.code, conversion: u.conversion })),
            unit_id: String(i.unit_id),
            qty: String(Number(i.qty)),
            unit_price: String(Number(i.unit_price)),
            discount: String(Number(i.discount)),
            tax_rate: String(Number(i.tax_rate)),
        })) as Line[],
        submit: false as boolean,
    });
    const d = form.data;
    const add = (p: ProductHit) => {
        if (d.items.some((l) => l.product_id === p.id)) return;
        const unit = p.units.find((u) => u.is_default_purchase) ?? p.units.find((u) => u.unit_id === p.base_unit_id) ?? p.units[0];
        form.setData('items', [
            ...d.items,
            {
                product_id: p.id,
                name: p.name,
                sku: p.sku,
                units: p.units,
                unit_id: String(unit?.unit_id ?? p.base_unit_id),
                qty: '1',
                unit_price: String(Number(p.last_purchase_price ?? 0) * Number(unit?.conversion ?? 1) || ''),
                discount: '0',
                tax_rate: '0',
            },
        ]);
    };
    const upd = (i: number, patch: Partial<Line>) =>
        form.setData(
            'items',
            d.items.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );
    const net = (l: Line) => Math.max(0, Number(l.qty || 0) * Number(l.unit_price || 0) - Number(l.discount || 0));
    const subtotal = d.items.reduce((s, l) => s + net(l), 0);
    const tax = d.items.reduce((s, l) => s + (net(l) * Number(l.tax_rate || 0)) / 100, 0);
    const save = (submit: boolean) => {
        form.transform((data) => ({ ...data, submit }));
        const opts = { headers: idem.headers(), onSuccess: () => idem.renew() };
        if (order) form.put(`/purchases/orders/${order.id}`, opts);
        else form.post('/purchases/orders', opts);
    };
    const errs = Object.values(form.errors);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Purchase Order', href: '/purchases/orders' },
                { title: order?.number ?? 'Baru', href: '#' },
            ]}
        >
            <Head title="Purchase Order" />
            <PageHeader
                icon={ClipboardList}
                title={order ? `Ubah ${order.number}` : 'Buat Purchase Order'}
                description="Harga beli per satuan pembelian, sebelum PPN. PPN masukan dicatat terpisah dan tidak masuk HPP."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href="/purchases/orders">Batal</Link>
                        </Button>
                        <Button variant="outline" disabled={form.processing} onClick={() => save(false)}>
                            Simpan draft
                        </Button>
                        <Button disabled={form.processing || !d.items.length} onClick={() => save(true)}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan & setujui
                        </Button>
                    </>
                }
            />
            {errs.length > 0 && (
                <div className="border-destructive/30 bg-destructive/5 text-destructive flex gap-2 rounded-lg border p-3 text-sm">
                    <AlertCircle className="size-4" />
                    {errs[0]}
                </div>
            )}
            <Panel className="grid gap-4 p-4 md:grid-cols-4 md:p-5">
                <Field label="Supplier" required error={form.errors.supplier_id} className="md:col-span-2">
                    <SelectInput
                        value={d.supplier_id}
                        onChange={(v) => form.setData('supplier_id', v)}
                        options={suppliers}
                        placeholder="Pilih supplier"
                    />
                </Field>
                <Field label="Tanggal PO" required>
                    <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                </Field>
                <Field label="Perkiraan tiba">
                    <Input type="date" className="h-9" value={d.expected_date} onChange={(e) => form.setData('expected_date', e.target.value)} />
                </Field>
                <Field label="Gudang tujuan" required>
                    <SelectInput value={d.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={warehouses} />
                </Field>
                <Field label="Catatan" className="md:col-span-3">
                    <Textarea className="min-h-9" value={d.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
            </Panel>
            <Panel title="Barang dipesan" actions={<ProductPicker onPick={add} label="Tambah / scan barang" />}>
                {d.items.length === 0 ? (
                    <p className="text-muted-foreground px-5 py-8 text-center text-sm">Belum ada barang.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[820px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Barang</th>
                                    <th className="w-28 px-3 py-2">Satuan</th>
                                    <th className="w-24 px-3 py-2 text-right">Qty</th>
                                    <th className="w-40 px-3 py-2 text-right">Harga beli</th>
                                    <th className="w-32 px-3 py-2 text-right">Diskon</th>
                                    <th className="w-20 px-3 py-2 text-right">PPN %</th>
                                    <th className="px-3 py-2 text-right">Subtotal</th>
                                    <th className="w-10" />
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {d.items.map((l, i) => (
                                    <tr key={l.product_id}>
                                        <td className="px-3 py-2">
                                            <div className="font-medium">{l.name}</div>
                                            <div className="text-muted-foreground text-xs">{l.sku}</div>
                                        </td>
                                        <td className="px-3 py-2">
                                            {l.units.length > 1 ? (
                                                <SelectInput
                                                    value={l.unit_id}
                                                    onChange={(v) => upd(i, { unit_id: v })}
                                                    options={l.units.map((u) => ({
                                                        value: String(u.unit_id),
                                                        label: `${u.code}${Number(u.conversion) !== 1 ? ` (${Number(u.conversion)})` : ''}`,
                                                    }))}
                                                />
                                            ) : (
                                                l.units[0]?.code
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                step="any"
                                                className="tabular h-9 text-right"
                                                value={l.qty}
                                                onChange={(e) => upd(i, { qty: e.target.value })}
                                            />
                                        </td>
                                        <td className="px-3 py-2">
                                            <MoneyInput value={l.unit_price} onChange={(v) => upd(i, { unit_price: v })} />
                                        </td>
                                        <td className="px-3 py-2">
                                            <MoneyInput value={l.discount} onChange={(v) => upd(i, { discount: v })} />
                                        </td>
                                        <td className="px-3 py-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                max={100}
                                                className="h-9 text-right"
                                                value={l.tax_rate}
                                                onChange={(e) => upd(i, { tax_rate: e.target.value })}
                                            />
                                        </td>
                                        <td className="tabular px-3 py-2 text-right font-medium">{rupiah(net(l))}</td>
                                        <td className="px-2">
                                            <Button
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
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <div className="ml-auto grid w-full max-w-xs gap-1 border-t p-4 text-sm">
                    <div className="flex justify-between">
                        <span className="text-muted-foreground">Subtotal</span>
                        <span className="tabular">{rupiah(subtotal)}</span>
                    </div>
                    <div className="flex justify-between">
                        <span className="text-muted-foreground">PPN masukan</span>
                        <span className="tabular">{rupiah(tax)}</span>
                    </div>
                    <div className="flex justify-between border-t pt-1 text-base font-semibold">
                        <span>Total</span>
                        <span className="tabular">{rupiah(subtotal + tax)}</span>
                    </div>
                </div>
            </Panel>
        </AppLayout>
    );
}
