import { useIdempotency } from '@/components/app/inventory';
import { LineItems, lineFromSaved, lineNet, type Line } from '@/components/app/line-items';
import { Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { TaggingFields, taggingFrom, type TaggedDoc, type TaggingOptions } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, FileSignature, LoaderCircle } from 'lucide-react';

type Saved = Parameters<typeof lineFromSaved>[0];
interface Props {
    kind: 'quotation' | 'order';
    order:
        | null
        | (TaggedDoc & {
              id: number;
              number: string;
              customer_id: number;
              warehouse_id: number;
              salesman_id: number | null;
              date: string;
              valid_until: string | null;
              expected_date: string | null;
              discount_amount: string;
              notes: string | null;
              terms: string | null;
              items: Saved[];
          });
    options: { customers: Option[]; warehouses: Option[]; salesmen: Option[]; tagging: TaggingOptions };
    can_price: boolean;
}

export default function SalesOrderForm({ kind, order, options, can_price }: Props) {
    const idem = useIdempotency();
    const q = kind === 'quotation';
    const today = new Date().toISOString().slice(0, 10);
    const form = useForm({
        customer_id: order ? String(order.customer_id) : '',
        warehouse_id: order ? String(order.warehouse_id) : (options.warehouses[0]?.value ?? ''),
        salesman_id: order?.salesman_id ? String(order.salesman_id) : '',
        date: order?.date?.slice(0, 10) ?? today,
        valid_until: order?.valid_until?.slice(0, 10) ?? (q ? new Date(Date.now() + 14 * 864e5).toISOString().slice(0, 10) : ''),
        expected_date: order?.expected_date?.slice(0, 10) ?? '',
        discount_amount: order ? String(Number(order.discount_amount)) : '',
        notes: order?.notes ?? '',
        terms: order?.terms ?? (q ? 'Harga belum termasuk ongkos kirim.\nPembayaran sesuai termin pelanggan.' : ''),
        items: (order?.items ?? []).map(lineFromSaved) as Line[],
        ...taggingFrom(order),
    });
    const d = form.data;
    const subtotal = d.items.reduce((s, l) => s + lineNet(l), 0);
    const disc = Number(d.discount_amount || 0);
    const tax = d.items.reduce((s, l) => s + ((lineNet(l) - (subtotal ? (disc * lineNet(l)) / subtotal : 0)) * Number(l.tax_rate || 0)) / 100, 0);
    const save = () => {
        form.transform((data) => ({
            ...data,
            items: data.items.map((l) => ({
                product_id: l.product_id,
                unit_id: l.unit_id,
                qty: l.qty,
                unit_price: l.unit_price,
                discount: l.discount,
                tax_rate: l.tax_rate,
            })),
        }));
        const opts = { headers: idem.headers(), onSuccess: () => idem.renew() };
        if (order) form.put(`/sales-orders/${order.id}`, opts);
        else form.post(`/sales-docs/${q ? 'quotations' : 'orders'}`, opts);
    };
    const errs = Object.values(form.errors);
    const title = q ? 'Penawaran' : 'Sales Order';

    return (
        <AppLayout
            breadcrumbs={[
                { title, href: `/sales-docs/${q ? 'quotations' : 'orders'}` },
                { title: order?.number ?? 'Baru', href: '#' },
            ]}
        >
            <Head title={title} />
            <PageHeader
                icon={FileSignature}
                title={order ? `Ubah ${order.number}` : `Buat ${title}`}
                description={
                    can_price
                        ? 'Harga per satuan jual, sebelum PPN. Harga default mengikuti level harga pelanggan.'
                        : 'Harga mengikuti daftar harga & level harga pelanggan (Anda tidak berwenang mengubah harga).'
                }
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href={order ? `/sales-orders/${order.id}` : `/sales-docs/${q ? 'quotations' : 'orders'}`}>Batal</Link>
                        </Button>
                        <Button disabled={form.processing || !d.items.length} onClick={save}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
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
                <Field label="Pelanggan" required error={form.errors.customer_id} className="md:col-span-2">
                    <SelectInput
                        value={d.customer_id}
                        onChange={(v) => form.setData('customer_id', v)}
                        options={options.customers}
                        placeholder="Pilih pelanggan"
                    />
                </Field>
                <Field label="Tanggal" required>
                    <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                </Field>
                {q ? (
                    <Field label="Berlaku sampai" error={form.errors.valid_until}>
                        <Input type="date" className="h-9" value={d.valid_until} onChange={(e) => form.setData('valid_until', e.target.value)} />
                    </Field>
                ) : (
                    <Field label="Rencana kirim">
                        <Input type="date" className="h-9" value={d.expected_date} onChange={(e) => form.setData('expected_date', e.target.value)} />
                    </Field>
                )}
                <Field label="Gudang pengirim" required>
                    <SelectInput value={d.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={options.warehouses} />
                </Field>
                <Field label="Salesman">
                    <SelectInput value={d.salesman_id} onChange={(v) => form.setData('salesman_id', v)} options={options.salesmen} allowEmpty />
                </Field>
                <Field label="Catatan" className="md:col-span-2">
                    <Textarea className="min-h-9" value={d.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
                <div className="md:col-span-2">
                    <TaggingFields
                        options={options.tagging}
                        value={{ project_id: d.project_id, department_id: d.department_id, tags: d.tags }}
                        onChange={(v) => form.setData((x) => ({ ...x, ...v }))}
                        errors={form.errors as Record<string, string>}
                        compact
                    />
                </div>
            </Panel>
            <Panel title="Barang">
                <LineItems
                    lines={d.items}
                    onChange={(items) => form.setData('items', items)}
                    columns={{ price: true, discount: can_price, tax: true }}
                    pickPrice="sale"
                />
                <div className="flex flex-col gap-4 border-t p-4 md:flex-row md:justify-between">
                    <Field label="Syarat & ketentuan (tampil di cetakan)" className="w-full max-w-lg">
                        <Textarea value={d.terms} onChange={(e) => form.setData('terms', e.target.value)} />
                    </Field>
                    <div className="grid w-full max-w-xs gap-1 text-sm">
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">Subtotal</span>
                            <span className="tabular">{rupiah(subtotal)}</span>
                        </div>
                        {can_price && (
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">Diskon nota</span>
                                <MoneyInput className="w-36" value={d.discount_amount} onChange={(v) => form.setData('discount_amount', v)} />
                            </div>
                        )}
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">PPN</span>
                            <span className="tabular">{rupiah(tax)}</span>
                        </div>
                        <div className="flex justify-between border-t pt-1 text-base font-semibold">
                            <span>Total</span>
                            <span className="tabular">{rupiah(subtotal - disc + tax)}</span>
                        </div>
                    </div>
                </div>
            </Panel>
        </AppLayout>
    );
}
