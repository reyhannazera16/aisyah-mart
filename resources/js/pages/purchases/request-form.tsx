import { useIdempotency } from '@/components/app/inventory';
import { LineItems, lineFromSaved, type Line } from '@/components/app/line-items';
import { Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, ClipboardPen, LoaderCircle } from 'lucide-react';

interface Props {
    request: null | {
        id: number;
        number: string;
        date: string;
        needed_date: string | null;
        warehouse_id: number;
        notes: string | null;
        items: Parameters<typeof lineFromSaved>[0][];
    };
    options: { warehouses: Option[]; suppliers: Option[] };
}

export default function PurchaseRequestForm({ request: r, options }: Props) {
    const idem = useIdempotency();
    const form = useForm({
        date: r?.date?.slice(0, 10) ?? new Date().toISOString().slice(0, 10),
        needed_date: r?.needed_date?.slice(0, 10) ?? '',
        warehouse_id: r ? String(r.warehouse_id) : (options.warehouses[0]?.value ?? ''),
        notes: r?.notes ?? '',
        items: (r?.items ?? []).map(lineFromSaved) as Line[],
        submit: false as boolean,
    });
    const d = form.data;
    const save = (submit: boolean) => {
        form.transform((data) => ({
            ...data,
            submit,
            items: data.items.map((l) => ({
                product_id: l.product_id,
                unit_id: l.unit_id,
                qty: l.qty,
                supplier_id: l.supplier_id || null,
                notes: l.notes || null,
            })),
        }));
        const opts = { headers: idem.headers(), onSuccess: () => idem.renew() };
        if (r) form.put(`/purchases/requests/${r.id}`, opts);
        else form.post('/purchases/requests', opts);
    };
    const err = Object.values(form.errors)[0];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Permintaan pembelian', href: '/purchases/requests' },
                { title: r?.number ?? 'Baru', href: '#' },
            ]}
        >
            <Head title="Permintaan pembelian" />
            <PageHeader
                icon={ClipboardPen}
                title={r ? `Ubah ${r.number}` : 'Buat permintaan pembelian'}
                description="Cukup isi barang & jumlah yang dibutuhkan. Harga ditentukan bagian pembelian saat membuat PO."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href={r ? `/purchases/requests/${r.id}` : '/purchases/requests'}>Batal</Link>
                        </Button>
                        <Button variant="outline" disabled={form.processing || !d.items.length} onClick={() => save(false)}>
                            Simpan draft
                        </Button>
                        <Button disabled={form.processing || !d.items.length} onClick={() => save(true)}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Ajukan
                        </Button>
                    </>
                }
            />
            {err && (
                <div className="border-destructive/30 bg-destructive/5 text-destructive flex gap-2 rounded-lg border p-3 text-sm">
                    <AlertCircle className="size-4" />
                    {err}
                </div>
            )}
            <Panel className="grid gap-4 p-4 md:grid-cols-4 md:p-5">
                <Field label="Tanggal" required>
                    <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                </Field>
                <Field label="Dibutuhkan tanggal" error={form.errors.needed_date}>
                    <Input type="date" className="h-9" value={d.needed_date} onChange={(e) => form.setData('needed_date', e.target.value)} />
                </Field>
                <Field label="Untuk gudang" required>
                    <SelectInput value={d.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={options.warehouses} />
                </Field>
                <Field label="Keterangan">
                    <Textarea className="min-h-9" value={d.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
            </Panel>
            <Panel title="Barang yang dibutuhkan">
                <LineItems
                    lines={d.items}
                    onChange={(items) => form.setData('items', items)}
                    columns={{ supplier: options.suppliers, notes: true }}
                    unitPref="purchase"
                />
            </Panel>
        </AppLayout>
    );
}
