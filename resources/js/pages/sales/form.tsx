import { qty as fmtQty, useIdempotency } from '@/components/app/inventory';
import { Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { SerialField } from '@/components/app/serial-field';
import { TaggingFields, type TaggingOptions } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { getJson, postJson } from '@/lib/http';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, FilePlus2, LoaderCircle, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';

type Line = {
    product_id: number;
    name: string;
    sku: string;
    unit_id: number;
    units: { unit_id: number; code: string | null; conversion: string }[];
    qty: string;
    discount: string;
    unit_price: string;
    available: string;
    use_serial: boolean;
    serials: string[];
};
type Quote = {
    lines: { product_id: number; unit_price: string; promo_discount: string; promotion_name: string | null; subtotal: string }[];
    gross_amount: string;
    line_discount: string;
    discount_amount: string;
    net_amount: string;
    tax_amount: string;
    rounding: string;
    total: string;
};
interface Props {
    warehouses: Option[];
    salesmen: Option[];
    channels: Option[];
    payment_methods: { id: number; name: string; type: string }[];
    tagging: TaggingOptions;
    can: { discount: boolean; price: boolean };
}

export default function SaleForm({ warehouses, salesmen, channels, payment_methods, tagging, can }: Props) {
    const idem = useIdempotency();
    const [custQ, setCustQ] = useState('');
    const [customers, setCustomers] = useState<Option[]>([]);
    const [quote, setQuote] = useState<Quote | null>(null);
    const form = useForm({
        date: new Date().toISOString().slice(0, 10),
        due_date: '',
        customer_id: '',
        warehouse_id: warehouses[0]?.value ?? '',
        salesman_id: '',
        channel_id: '',
        items: [] as Line[],
        discount_amount: '',
        pay_now: '',
        pay_method: String(payment_methods.find((m) => m.type === 'bank_transfer')?.id ?? payment_methods[0]?.id ?? ''),
        notes: '',
        project_id: '',
        department_id: '',
        tags: [] as string[],
        courier: '',
        recipient_name: '',
        recipient_phone: '',
        shipping_address: '',
    });
    const d = form.data;

    useEffect(() => {
        const t = setTimeout(
            () =>
                getJson<{ id: number; name: string; phone: string | null }[]>(`/pos/customers?q=${encodeURIComponent(custQ)}`)
                    .then((r) => setCustomers(r.map((c) => ({ value: String(c.id), label: `${c.name}${c.phone ? ` · ${c.phone}` : ''}` }))))
                    .catch(() => {}),
            200,
        );
        return () => clearTimeout(t);
    }, [custQ]);

    const body = () => ({
        customer_id: d.customer_id || null,
        warehouse_id: d.warehouse_id,
        discount_amount: d.discount_amount || 0,
        items: d.items.map((l) => ({
            product_id: l.product_id,
            unit_id: l.unit_id,
            qty: l.qty,
            discount: l.discount || 0,
            unit_price: can.price && l.unit_price ? l.unit_price : undefined,
            serials: l.serials.length ? l.serials : undefined,
        })),
    });
    useEffect(() => {
        if (!d.items.length) {
            setQuote(null);
            return;
        }
        const t = setTimeout(
            () =>
                postJson<Quote>('/pos/quote', body())
                    .then(setQuote)
                    .catch(() => {}),
            300,
        );
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [JSON.stringify(d.items), d.customer_id, d.discount_amount, d.warehouse_id]);

    const add = (p: ProductHit) => {
        const existing = d.items.findIndex((l) => l.product_id === p.id);
        if (existing >= 0) {
            // scan nomor seri berikutnya untuk produk yang sama → tambah qty & nomornya
            const l = d.items[existing];
            if (p.matched_serial && !l.serials.includes(p.matched_serial))
                upd(existing, { serials: [...l.serials, p.matched_serial], qty: String(Number(l.qty) + 1) });
            return;
        }
        form.setData('items', [
            ...d.items,
            {
                product_id: p.id,
                name: p.name,
                sku: p.sku,
                unit_id: p.matched_unit?.unit_id ?? p.base_unit_id,
                units: p.units,
                qty: '1',
                discount: '',
                unit_price: '',
                available: p.available ?? '',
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
    const total = Number(quote?.total ?? 0);
    const payNow = Math.min(Number(d.pay_now || 0), total);
    const credit = payment_methods.find((m) => m.type === 'credit');

    const submit = () => {
        form.transform(
            () =>
                ({
                    ...body(),
                    date: d.date,
                    due_date: d.due_date || null,
                    salesman_id: d.salesman_id || null,
                    channel_id: d.channel_id || null,
                    notes: d.notes,
                    project_id: d.project_id || null,
                    department_id: d.department_id || null,
                    tags: d.tags,
                    payments: [
                        ...(payNow > 0 ? [{ payment_method_id: Number(d.pay_method), amount: payNow }] : []),
                        ...(total - payNow > 0 && credit ? [{ payment_method_id: credit.id, amount: total - payNow }] : []),
                    ],
                    shipping: {
                        courier: d.courier,
                        recipient_name: d.recipient_name,
                        recipient_phone: d.recipient_phone,
                        shipping_address: d.shipping_address,
                    },
                }) as unknown as typeof d,
        );
        form.post('/sales', { headers: idem.headers(), onSuccess: () => idem.renew() });
    };
    const errs = Object.values(form.errors);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title: 'Buat invoice', href: '#' },
            ]}
        >
            <Head title="Buat invoice" />
            <PageHeader
                icon={FilePlus2}
                title="Buat invoice penjualan"
                description="Untuk penjualan ke pelanggan tetap, grosir, atau pengiriman. Sisa tagihan yang belum dibayar otomatis menjadi piutang."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href="/sales">Batal</Link>
                        </Button>
                        <Button disabled={form.processing || !d.items.length || !quote} onClick={submit}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan invoice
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

            <Panel className="grid gap-4 p-4 md:grid-cols-3 md:p-5">
                <Field label="Pelanggan" help={Number(total - payNow) > 0 ? 'Wajib untuk penjualan yang belum lunas' : undefined}>
                    <div className="grid gap-1">
                        <Input placeholder="Cari nama / telepon…" value={custQ} onChange={(e) => setCustQ(e.target.value)} className="h-9" />
                        <SelectInput
                            value={d.customer_id}
                            onChange={(v) => form.setData('customer_id', v)}
                            options={customers}
                            allowEmpty
                            emptyLabel="Pelanggan umum"
                        />
                    </div>
                </Field>
                <Field label="Tanggal" required>
                    <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                </Field>
                <Field label="Jatuh tempo" help="Kosongkan untuk mengikuti termin pelanggan">
                    <Input type="date" className="h-9" value={d.due_date} onChange={(e) => form.setData('due_date', e.target.value)} />
                </Field>
                <Field label="Gudang" required>
                    <SelectInput value={d.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={warehouses} />
                </Field>
                {salesmen.length > 0 && (
                    <Field label="Salesman">
                        <SelectInput value={d.salesman_id} onChange={(v) => form.setData('salesman_id', v)} options={salesmen} allowEmpty />
                    </Field>
                )}
                {channels.length > 0 && (
                    <Field label="Channel">
                        <SelectInput value={d.channel_id} onChange={(v) => form.setData('channel_id', v)} options={channels} allowEmpty />
                    </Field>
                )}
            </Panel>

            <Panel title="Barang" actions={<ProductPicker stock={false} warehouseId={d.warehouse_id} onPick={add} label="Tambah / scan barang" />}>
                {d.items.length === 0 ? (
                    <p className="text-muted-foreground px-5 py-8 text-center text-sm">Belum ada barang.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Barang</th>
                                    <th className="w-28 px-3 py-2">Satuan</th>
                                    <th className="w-24 px-3 py-2 text-right">Qty</th>
                                    <th className="w-36 px-3 py-2 text-right">Harga</th>
                                    <th className="w-32 px-3 py-2 text-right">Diskon</th>
                                    <th className="px-3 py-2 text-right">Subtotal</th>
                                    <th className="w-10" />
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {d.items.map((l, i) => {
                                    const q = quote?.lines.find((x) => x.product_id === l.product_id);
                                    return (
                                        <tr key={l.product_id}>
                                            <td className="px-3 py-2">
                                                <div className="font-medium">{l.name}</div>
                                                <div className="text-muted-foreground text-xs">
                                                    {l.sku}
                                                    {l.available !== '' ? ` · stok ${fmtQty(l.available)}` : ''}
                                                    {q?.promotion_name ? ` · promo ${q.promotion_name}` : ''}
                                                </div>
                                                {l.use_serial && (
                                                    <SerialField
                                                        value={l.serials}
                                                        onChange={(serials) => upd(i, { serials })}
                                                        expected={Math.round(
                                                            Number(l.qty || 0) *
                                                                Number(l.units.find((u) => u.unit_id === l.unit_id)?.conversion ?? 1),
                                                        )}
                                                        productId={l.product_id}
                                                        warehouseId={d.warehouse_id}
                                                        direction="out"
                                                        productName={l.name}
                                                    />
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {l.units.length > 1 ? (
                                                    <SelectInput
                                                        value={String(l.unit_id)}
                                                        onChange={(v) => upd(i, { unit_id: Number(v) })}
                                                        options={l.units.map((u) => ({ value: String(u.unit_id), label: u.code ?? '' }))}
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
                                                {can.price ? (
                                                    <MoneyInput
                                                        value={l.unit_price || q?.unit_price || ''}
                                                        onChange={(v) => upd(i, { unit_price: v })}
                                                    />
                                                ) : (
                                                    <div className="tabular text-right">{rupiah(q?.unit_price)}</div>
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {can.discount ? (
                                                    <MoneyInput value={l.discount} onChange={(v) => upd(i, { discount: v })} />
                                                ) : (
                                                    <div className="tabular text-right">{rupiah(Number(q?.promo_discount ?? 0))}</div>
                                                )}
                                            </td>
                                            <td className="tabular px-3 py-2 text-right font-medium">{rupiah(q?.subtotal)}</td>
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
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                {quote && (
                    <div className="grid gap-4 border-t p-4 md:grid-cols-2 md:p-5">
                        <div className="grid gap-3">
                            <Field label="Catatan">
                                <Textarea value={d.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                            </Field>
                            <TaggingFields
                                options={tagging}
                                value={{ project_id: d.project_id, department_id: d.department_id, tags: d.tags }}
                                onChange={(v) => form.setData((x) => ({ ...x, ...v }))}
                                errors={form.errors as Record<string, string>}
                                compact
                            />
                            <details className="rounded-lg border p-3 text-sm">
                                <summary className="cursor-pointer font-medium">Info pengiriman (opsional)</summary>
                                <div className="mt-3 grid gap-2 sm:grid-cols-2">
                                    <Input placeholder="Kurir" value={d.courier} onChange={(e) => form.setData('courier', e.target.value)} />
                                    <Input
                                        placeholder="Nama penerima"
                                        value={d.recipient_name}
                                        onChange={(e) => form.setData('recipient_name', e.target.value)}
                                    />
                                    <Input
                                        placeholder="Telepon penerima"
                                        value={d.recipient_phone}
                                        onChange={(e) => form.setData('recipient_phone', e.target.value)}
                                    />
                                    <Textarea
                                        placeholder="Alamat kirim"
                                        className="sm:col-span-2"
                                        value={d.shipping_address}
                                        onChange={(e) => form.setData('shipping_address', e.target.value)}
                                    />
                                </div>
                            </details>
                        </div>
                        <div className="grid content-start gap-1 text-sm">
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Penjualan kotor</span>
                                <span className="tabular">{rupiah(quote.gross_amount)}</span>
                            </div>
                            {Number(quote.line_discount) > 0 && (
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">Diskon & promo</span>
                                    <span className="tabular">−{rupiah(quote.line_discount)}</span>
                                </div>
                            )}
                            {can.discount && (
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">Diskon transaksi</span>
                                    <MoneyInput className="w-36" value={d.discount_amount} onChange={(v) => form.setData('discount_amount', v)} />
                                </div>
                            )}
                            {Number(quote.tax_amount) > 0 && (
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">PPN</span>
                                    <span className="tabular">{rupiah(quote.tax_amount)}</span>
                                </div>
                            )}
                            <div className="flex justify-between border-t pt-1 text-lg font-semibold">
                                <span>Total</span>
                                <span className="tabular">{rupiah(total)}</span>
                            </div>
                            <div className="mt-2 grid grid-cols-2 gap-2">
                                <Field label="Dibayar sekarang">
                                    <MoneyInput value={d.pay_now} onChange={(v) => form.setData('pay_now', v)} />
                                </Field>
                                <Field label="Metode">
                                    <SelectInput
                                        value={d.pay_method}
                                        onChange={(v) => form.setData('pay_method', v)}
                                        options={payment_methods
                                            .filter((m) => m.type !== 'credit')
                                            .map((m) => ({ value: String(m.id), label: m.name }))}
                                    />
                                </Field>
                            </div>
                            {total - payNow > 0 && (
                                <div className="text-warning flex justify-between font-medium">
                                    <span>Menjadi piutang</span>
                                    <span className="tabular">{rupiah(total - payNow)}</span>
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </Panel>
        </AppLayout>
    );
}
