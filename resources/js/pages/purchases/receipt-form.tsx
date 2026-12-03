import { qty, useIdempotency } from '@/components/app/inventory';
import { Field, InfoTip, MoneyInput, PageHeader, Panel, SelectInput, SwitchField } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { ProofPicker } from '@/components/app/proof';
import { SerialField } from '@/components/app/serial-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, AlertTriangle, LoaderCircle, PackageCheck, Trash2 } from 'lucide-react';

type Line = {
    purchase_order_item_id: number | null;
    product_id: number;
    name: string;
    sku: string;
    unit: string;
    unit_id: number | null;
    ordered: number | null;
    remaining: number | null;
    qty: string;
    unit_price: string;
    discount: string;
    tax_rate: string;
    use_serial: boolean;
    conversion: number;
    serials: string[];
    /** produk tukar wadah (gas, galon): nama wadah kosong & jumlah yang diserahkan ke supplier ('' = sama dengan qty) */
    container: string | null;
    container_return: string;
};
interface Props {
    order: null | {
        id: number;
        number: string;
        supplier_id: number;
        warehouse_id: number;
        supplier: { name: string };
        items: {
            id: number;
            product_id: number;
            product: { sku: string; name: string; use_serial: boolean; container?: { name: string } | null };
            unit_id: number;
            conversion: string;
            unit: { code: string };
            qty: string;
            received_qty: string;
            unit_price: string;
            discount: string;
            tax_rate: string;
        }[];
    };
    suppliers: Option[];
    warehouses: Option[];
}

export default function ReceiptForm({ order, suppliers, warehouses }: Props) {
    const idem = useIdempotency();
    const form = useForm({
        purchase_order_id: order?.id ?? null,
        supplier_id: order ? String(order.supplier_id) : '',
        warehouse_id: order ? String(order.warehouse_id) : (warehouses[0]?.value ?? ''),
        date: new Date().toISOString().slice(0, 10),
        supplier_delivery_number: '',
        supplier_invoice_number: '',
        extra_cost: '',
        allow_over: false as boolean,
        notes: '',
        proof_ids: [] as number[],
        items: (order?.items ?? []).map((i) => {
            const remaining = Math.max(0, Number(i.qty) - Number(i.received_qty));
            return {
                purchase_order_item_id: i.id,
                product_id: i.product_id,
                name: i.product.name,
                sku: i.product.sku,
                unit: i.unit.code,
                unit_id: i.unit_id,
                ordered: Number(i.qty),
                remaining,
                qty: String(remaining),
                unit_price: String(Number(i.unit_price)),
                discount: String(Math.round((Number(i.discount) / Number(i.qty)) * remaining)),
                tax_rate: String(Number(i.tax_rate)),
                use_serial: i.product.use_serial,
                conversion: Number(i.conversion || 1),
                serials: [],
                container: i.product.container?.name ?? null,
                container_return: '',
            };
        }) as Line[],
    });
    const d = form.data;
    const add = (p: ProductHit) => {
        if (d.items.some((l) => l.product_id === p.id && !l.purchase_order_item_id)) return;
        const u = p.units.find((x) => x.is_default_purchase) ?? p.units.find((x) => x.unit_id === p.base_unit_id);
        form.setData('items', [
            ...d.items,
            {
                purchase_order_item_id: null,
                product_id: p.id,
                name: p.name,
                sku: p.sku,
                unit: u?.code ?? p.unit ?? '',
                unit_id: u?.unit_id ?? p.base_unit_id,
                ordered: null,
                remaining: null,
                qty: '1',
                unit_price: String(Number(p.last_purchase_price ?? 0) * Number(u?.conversion ?? 1) || ''),
                discount: '0',
                tax_rate: '0',
                use_serial: Boolean(p.use_serial),
                conversion: Number(u?.conversion ?? 1),
                serials: p.matched_serial ? [p.matched_serial] : [],
                container: p.container ?? null,
                container_return: '',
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
    const over = d.items.some((l) => l.remaining !== null && Number(l.qty) > l.remaining);
    const submit = () => form.post('/purchases/receipts', { headers: idem.headers(), onSuccess: () => idem.renew() });
    const errs = [...new Set(Object.values(form.errors))];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penerimaan barang', href: '/purchases/receipts' },
                { title: 'Terima barang', href: '#' },
            ]}
        >
            <Head title="Terima barang" />
            <PageHeader
                icon={PackageCheck}
                title={order ? `Terima barang — ${order.number}` : 'Terima barang tanpa PO'}
                description="Periksa jumlah fisik barang yang datang. Setelah dikonfirmasi: stok bertambah, HPP diperbarui, dan faktur pembelian tercatat sebagai hutang."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href={order ? `/purchases/orders/${order.id}` : '/purchases/receipts'}>Batal</Link>
                        </Button>
                        <Button disabled={form.processing || !d.items.length || (over && !d.allow_over)} onClick={submit}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Konfirmasi penerimaan
                        </Button>
                    </>
                }
            />
            {errs.length > 0 && (
                <div className="border-destructive/30 bg-destructive/5 text-destructive flex gap-2 rounded-lg border p-3 text-sm">
                    <AlertCircle className="mt-0.5 size-4 shrink-0" />
                    <div>
                        {errs.slice(0, 3).map((e) => (
                            <div key={e}>{e}</div>
                        ))}
                    </div>
                </div>
            )}
            {over && (
                <div className="bg-warning/10 text-warning flex flex-col gap-2 rounded-lg p-3 text-sm sm:flex-row sm:items-center">
                    <AlertTriangle className="size-4 shrink-0" />
                    <span className="flex-1">Ada barang yang diterima melebihi sisa PO. Periksa kembali atau setujui kelebihannya.</span>
                    <div className="sm:w-72">
                        <SwitchField label="Terima kelebihan" checked={d.allow_over} onChange={(v) => form.setData('allow_over', v)} />
                    </div>
                </div>
            )}
            <Panel className="grid gap-4 p-4 md:grid-cols-4 md:p-5">
                {!order && (
                    <Field label="Supplier" required error={form.errors.supplier_id} className="md:col-span-2">
                        <SelectInput
                            value={d.supplier_id}
                            onChange={(v) => form.setData('supplier_id', v)}
                            options={suppliers}
                            placeholder="Pilih supplier"
                        />
                    </Field>
                )}
                <Field label="Tanggal terima" required>
                    <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                </Field>
                <Field label="Gudang" required>
                    <SelectInput value={d.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={warehouses} />
                </Field>
                <Field label="No. surat jalan">
                    <Input
                        className="h-9"
                        value={d.supplier_delivery_number}
                        onChange={(e) => form.setData('supplier_delivery_number', e.target.value)}
                    />
                </Field>
                <Field label="No. faktur supplier">
                    <Input
                        className="h-9"
                        value={d.supplier_invoice_number}
                        onChange={(e) => form.setData('supplier_invoice_number', e.target.value)}
                    />
                </Field>
                <div className="md:col-span-4">
                    <ProofPicker
                        value={d.proof_ids}
                        onChange={(ids) => form.setData('proof_ids', ids)}
                        required
                        error={form.errors.proof_ids ?? form.errors['proof_ids.0' as keyof typeof form.errors]}
                        label="Bukti penerimaan (foto nota/faktur supplier atau surat jalan)"
                        onUse={(p) =>
                            form.setData((x) => ({
                                ...x,
                                date: p.doc_date ?? x.date,
                                supplier_invoice_number: x.supplier_invoice_number || p.reference || '',
                            }))
                        }
                    />
                </div>
            </Panel>
            <Panel title="Barang diterima" actions={!order && <ProductPicker stock onPick={add} label="Tambah / scan barang" />}>
                {d.items.length === 0 ? (
                    <p className="text-muted-foreground px-5 py-8 text-center text-sm">Belum ada barang.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[820px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Barang</th>
                                    {order && <th className="px-3 py-2 text-right">Sisa PO</th>}
                                    <th className="w-28 px-3 py-2 text-right">Qty terima</th>
                                    <th className="w-40 px-3 py-2 text-right">Harga beli</th>
                                    <th className="w-32 px-3 py-2 text-right">Diskon</th>
                                    <th className="w-20 px-3 py-2 text-right">PPN %</th>
                                    <th className="px-3 py-2 text-right">Subtotal</th>
                                    <th className="w-10" />
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {d.items.map((l, i) => {
                                    const isOver = l.remaining !== null && Number(l.qty) > l.remaining;
                                    return (
                                        <tr key={`${l.product_id}-${l.purchase_order_item_id}`} className={cn(isOver && 'bg-warning/5')}>
                                            <td className="px-3 py-2">
                                                <div className="font-medium">{l.name}</div>
                                                <div className="text-muted-foreground text-xs">
                                                    {l.sku} · {l.unit}
                                                </div>
                                                {l.container && (
                                                    <label className="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                                                        <span className="text-muted-foreground">{l.container} diserahkan</span>
                                                        <Input
                                                            type="number"
                                                            min={0}
                                                            step="any"
                                                            className="tabular h-7 w-20 text-right text-xs"
                                                            placeholder={String(Number(l.qty || 0) * l.conversion)}
                                                            value={l.container_return}
                                                            onChange={(e) => upd(i, { container_return: e.target.value })}
                                                        />
                                                        <span className="text-muted-foreground">(kosongkan = sama dengan qty)</span>
                                                    </label>
                                                )}
                                                {l.use_serial && (
                                                    <SerialField
                                                        value={l.serials}
                                                        onChange={(serials) => upd(i, { serials })}
                                                        expected={Math.round(Number(l.qty || 0) * l.conversion)}
                                                        productId={l.product_id}
                                                        direction="in"
                                                        productName={l.name}
                                                    />
                                                )}
                                            </td>
                                            {order && <td className="tabular px-3 py-2 text-right">{qty(l.remaining)}</td>}
                                            <td className="px-3 py-2">
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    step="any"
                                                    className={cn('tabular h-9 text-right', isOver && 'border-warning')}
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
                                                {!l.purchase_order_item_id && (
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
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                <div className="ml-auto grid w-full max-w-sm gap-1 border-t p-4 text-sm">
                    <div className="flex justify-between">
                        <span className="text-muted-foreground">Subtotal</span>
                        <span className="tabular">{rupiah(subtotal)}</span>
                    </div>
                    <div className="flex items-center justify-between gap-3">
                        <span className="text-muted-foreground flex items-center gap-1">
                            Ongkir / biaya tambahan <InfoTip text="Dibagi ke setiap barang sesuai nilainya dan masuk ke HPP." />
                        </span>
                        <MoneyInput className="w-36" value={d.extra_cost} onChange={(v) => form.setData('extra_cost', v)} />
                    </div>
                    <div className="flex justify-between">
                        <span className="text-muted-foreground">PPN masukan</span>
                        <span className="tabular">{rupiah(tax)}</span>
                    </div>
                    <div className="flex justify-between border-t pt-1 text-base font-semibold">
                        <span>Total faktur</span>
                        <span className="tabular">{rupiah(subtotal + tax + Number(d.extra_cost || 0))}</span>
                    </div>
                </div>
            </Panel>
        </AppLayout>
    );
}
