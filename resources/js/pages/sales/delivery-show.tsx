import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { FileText, Printer, Truck, X } from 'lucide-react';
import { useState } from 'react';

interface Props {
    delivery: {
        id: number;
        number: string;
        date: string;
        status: string;
        status_label: string;
        ship_to: string | null;
        courier: string | null;
        tracking_number: string | null;
        notes: string | null;
        cost_amount: string | null;
        void_reason: string | null;
        customer: { name: string; phone: string | null };
        warehouse: { name: string };
        order: { id: number; number: string };
        sale: { id: number; number: string } | null;
        creator: { name: string } | null;
        items: {
            id: number;
            qty: string;
            cogs: string;
            product: { sku: string; name: string };
            unit: { code: string };
            order_item: { unit_price: string; discount: string; qty: string; tax_rate: string };
        }[];
    };
    payment_methods: (Option & { type: string })[];
    can: { invoice: boolean; void: boolean };
}

export default function DeliveryShow({ delivery: d, payment_methods, can }: Props) {
    const idem = useIdempotency();
    const [dialog, setDialog] = useState<null | 'invoice' | 'void'>(null);
    const estimate = d.items.reduce((s, i) => {
        const disc = Number(i.order_item.qty) ? (Number(i.order_item.discount) * Number(i.qty)) / Number(i.order_item.qty) : 0;
        return s + Number(i.qty) * Number(i.order_item.unit_price) - disc;
    }, 0);
    const credit = payment_methods.find((m) => m.type === 'credit');
    const inv = useForm({
        date: new Date().toISOString().slice(0, 10),
        payment_method_id: credit?.value ?? payment_methods[0]?.value ?? '',
        amount: '',
    });
    const voidForm = useForm({ reason: '' });
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setDialog(null)) };
    const createInvoice = () => {
        inv.transform((data) => ({
            date: data.date,
            payments: data.payment_method_id
                ? [
                      {
                          payment_method_id: data.payment_method_id,
                          amount: data.amount || (credit && data.payment_method_id === credit.value ? 1 : estimate),
                      },
                  ]
                : [],
        }));
        inv.post(`/deliveries/${d.id}/invoice`, opts);
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pengiriman', href: '/deliveries' },
                { title: d.number, href: '#' },
            ]}
        >
            <Head title={d.number} />
            <PageHeader
                icon={Truck}
                title={`Pengiriman ${d.number}`}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {d.customer.name} · {date(d.date)} ·{' '}
                        <DocStatus status={d.status === 'invoiced' ? 'posted' : d.status === 'void' ? 'void' : 'submitted'} label={d.status_label} />
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" size="sm" asChild>
                            <a href={`/print/delivery/${d.id}`} target="_blank" rel="noreferrer">
                                <Printer /> Cetak surat jalan
                            </a>
                        </Button>
                        {can.void && (
                            <Button variant="outline" size="sm" onClick={() => setDialog('void')}>
                                <X /> Batalkan
                            </Button>
                        )}
                        {can.invoice && (
                            <Button size="sm" onClick={() => setDialog('invoice')}>
                                <FileText /> Buat faktur
                            </Button>
                        )}
                        {d.sale && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={`/sales/${d.sale.id}`}>Faktur {d.sale.number}</Link>
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-[1fr_300px]">
                <Panel title="Barang dikirim">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-4 py-2 text-left">Barang</th>
                                <th className="px-4 py-2 text-right">Qty</th>
                                <th className="px-4 py-2 text-right">Harga SO</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {d.items.map((i) => (
                                <tr key={i.id}>
                                    <td className="px-4 py-2">
                                        <div className="font-medium">{i.product.name}</div>
                                        <div className="text-muted-foreground text-xs">{i.product.sku}</div>
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">
                                        {qty(i.qty)} {i.unit.code}
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">{rupiah(i.order_item.unit_price)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </Panel>
                <Panel title="Detail">
                    <dl className="divide-y text-sm">
                        {[
                            ['Sales Order', d.order.number],
                            ['Gudang', d.warehouse.name],
                            ['Alamat kirim', d.ship_to ?? '—'],
                            ['Kurir / resi', [d.courier, d.tracking_number].filter(Boolean).join(' · ') || '—'],
                            ['Nilai barang (HPP)', d.cost_amount !== null ? rupiah(d.cost_amount) : '—'],
                            ['Perkiraan tagihan (sebelum PPN)', rupiah(estimate)],
                            ['Dibuat oleh', d.creator?.name ?? '—'],
                        ].map(([k, v]) => (
                            <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd className="text-right">{v}</dd>
                            </div>
                        ))}
                    </dl>
                    <Link href={`/sales-orders/${d.order.id}`} className="text-primary block border-t px-4 py-2 text-sm hover:underline">
                        Lihat {d.order.number}
                    </Link>
                    {d.void_reason && <p className="text-muted-foreground border-t px-4 py-2 text-xs">Alasan batal: {d.void_reason}</p>}
                </Panel>
            </div>
            <ConfirmDialog
                open={dialog === 'invoice'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Buat faktur dari pengiriman ini?"
                description="Harga & PPN sesuai Sales Order. Stok tidak dikurangi lagi. Pilih “Tempo” bila belum dibayar (jadi piutang)."
                confirmLabel="Buat faktur"
                processing={inv.processing}
                onConfirm={createInvoice}
            >
                <div className="grid gap-3">
                    <Field label="Tanggal faktur">
                        <Input type="date" className="h-9" value={inv.data.date} onChange={(e) => inv.setData('date', e.target.value)} />
                    </Field>
                    <Field label="Pembayaran">
                        <SelectInput
                            value={inv.data.payment_method_id}
                            onChange={(v) => inv.setData('payment_method_id', v)}
                            options={payment_methods}
                        />
                    </Field>
                    {inv.data.payment_method_id !== credit?.value && (
                        <Field label="Jumlah dibayar" help="Kosongkan = lunas sesuai total faktur">
                            <MoneyInput value={inv.data.amount} onChange={(v) => inv.setData('amount', v)} />
                        </Field>
                    )}
                    {Object.values(inv.errors)[0] && <p className="text-destructive text-sm">{Object.values(inv.errors)[0]}</p>}
                </div>
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'void'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Batalkan pengiriman?"
                description="Stok dikembalikan ke gudang dan qty terkirim di Sales Order dikurangi."
                confirmLabel="Batalkan pengiriman"
                destructive
                processing={voidForm.processing}
                onConfirm={() => voidForm.post(`/deliveries/${d.id}/void`, opts)}
            >
                <Field label="Alasan" required error={voidForm.errors.reason}>
                    <Input value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
