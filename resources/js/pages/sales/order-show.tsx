import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { TaggingBadges, type TaggedDoc } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, FileSignature, LoaderCircle, Pencil, Printer, Send, Truck, X } from 'lucide-react';
import { useState } from 'react';
import { orderTone } from './orders';

interface Item {
    id: number;
    qty: string;
    delivered_qty: string;
    unit_price: string;
    discount: string;
    tax_rate: string;
    subtotal: string;
    product: { id: number; sku: string; name: string };
    unit: { code: string };
}
interface Props {
    order: TaggedDoc & {
        id: number;
        number: string;
        kind: 'quotation' | 'order';
        date: string;
        valid_until: string | null;
        expected_date: string | null;
        status: string;
        status_label: string;
        approval_reason: string | null;
        subtotal: string;
        discount_amount: string;
        tax_amount: string;
        total: string;
        notes: string | null;
        terms: string | null;
        cancel_reason: string | null;
        warehouse_id: number;
        customer: { id: number; name: string; address: string | null; phone: string | null };
        warehouse: { name: string };
        salesman: { name: string } | null;
        quotation: { id: number; number: string } | null;
        orders: { id: number; number: string }[];
        creator: { name: string } | null;
        items: Item[];
        deliveries: { id: number; number: string; date: string; status: string; status_label: string; sale: { id: number; number: string } | null }[];
    };
    warehouses: Option[];
    can: { edit: boolean; send: boolean; convert: boolean; reject: boolean; deliver: boolean; cancel: boolean; approve: boolean };
}

export default function SalesOrderShow({ order: o, warehouses, can }: Props) {
    const idem = useIdempotency();
    const [dialog, setDialog] = useState<null | 'deliver' | 'reject' | 'cancel' | 'convert'>(null);
    const remaining = (i: Item) => Math.max(0, Number(i.qty) - Number(i.delivered_qty));
    const deliver = useForm({
        date: new Date().toISOString().slice(0, 10),
        warehouse_id: String(o.warehouse_id),
        ship_to: o.customer.address ?? '',
        courier: '',
        tracking_number: '',
        items: o.items.map((i) => ({ sales_order_item_id: i.id, qty: String(remaining(i)) })),
    });
    const reason = useForm({ reason: '' });
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setDialog(null)) };
    const q = o.kind === 'quotation';
    const act = (a: string) => router.post(`/sales-orders/${o.id}/${a}`, {}, opts);

    return (
        <AppLayout
            breadcrumbs={[
                { title: q ? 'Penawaran' : 'Sales Order', href: `/sales-docs/${q ? 'quotations' : 'orders'}` },
                { title: o.number, href: '#' },
            ]}
        >
            <Head title={o.number} />
            <PageHeader
                icon={FileSignature}
                title={`${q ? 'Penawaran' : 'Sales Order'} ${o.number}`}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {o.customer.name} · {date(o.date)} · <DocStatus status={orderTone[o.status] ?? 'draft'} label={o.status_label} />
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" size="sm" asChild>
                            <a href={`/print/order/${o.id}`} target="_blank" rel="noreferrer">
                                <Printer /> Cetak / PDF
                            </a>
                        </Button>
                        {can.edit && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={`/sales-orders/${o.id}/edit`}>
                                    <Pencil /> Ubah
                                </Link>
                            </Button>
                        )}
                        {can.send && (
                            <Button variant="outline" size="sm" onClick={() => act('send')}>
                                <Send /> Tandai terkirim
                            </Button>
                        )}
                        {can.reject && (
                            <Button variant="outline" size="sm" onClick={() => setDialog('reject')}>
                                <X /> Ditolak
                            </Button>
                        )}
                        {can.convert && (
                            <Button size="sm" onClick={() => setDialog('convert')}>
                                Jadikan Sales Order
                            </Button>
                        )}
                        {can.cancel && (
                            <Button variant="outline" size="sm" onClick={() => setDialog('cancel')}>
                                <X /> {o.deliveries.some((d) => d.status !== 'void') ? 'Tutup sisa pesanan' : 'Batalkan'}
                            </Button>
                        )}
                        {can.approve && (
                            <Button size="sm" onClick={() => act('approve')}>
                                <Check /> Setujui SO
                            </Button>
                        )}
                        {can.deliver && (
                            <Button size="sm" onClick={() => setDialog('deliver')}>
                                <Truck /> Kirim barang
                            </Button>
                        )}
                    </>
                }
            />
            <TaggingBadges project={o.project} department={o.department} tags={o.tags} />
            {o.status === 'pending' && (
                <p className="bg-warning/10 text-warning rounded-md px-3 py-2 text-sm">
                    Menunggu persetujuan: {o.approval_reason}. Barang belum bisa dikirim sampai SO disetujui.
                </p>
            )}
            <div className="grid gap-4 lg:grid-cols-[1fr_300px]">
                <Panel title="Barang">
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[620px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Barang</th>
                                    <th className="px-3 py-2 text-right">Qty</th>
                                    {!q && <th className="px-3 py-2 text-right">Terkirim</th>}
                                    <th className="px-3 py-2 text-right">Harga</th>
                                    <th className="px-3 py-2 text-right">Diskon</th>
                                    <th className="px-4 py-2 text-right">Jumlah</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {o.items.map((i) => (
                                    <tr key={i.id}>
                                        <td className="px-4 py-2">
                                            <div className="font-medium">{i.product.name}</div>
                                            <div className="text-muted-foreground text-xs">{i.product.sku}</div>
                                        </td>
                                        <td className="tabular px-3 py-2 text-right">
                                            {qty(i.qty)} {i.unit.code}
                                        </td>
                                        {!q && <td className="tabular px-3 py-2 text-right">{qty(i.delivered_qty)}</td>}
                                        <td className="tabular px-3 py-2 text-right">{rupiah(i.unit_price)}</td>
                                        <td className="tabular px-3 py-2 text-right">{Number(i.discount) ? rupiah(i.discount) : '–'}</td>
                                        <td className="tabular px-4 py-2 text-right">{rupiah(i.subtotal)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="ml-auto grid w-full max-w-xs gap-1 border-t p-4 text-sm">
                        {[
                            ['Subtotal', o.subtotal],
                            ['Diskon nota', Number(o.discount_amount) ? `-${o.discount_amount}` : null],
                            ['PPN', o.tax_amount],
                        ]
                            .filter(([, v]) => v !== null)
                            .map(([k, v]) => (
                                <div key={k} className="flex justify-between">
                                    <span className="text-muted-foreground">{k}</span>
                                    <span className="tabular">{rupiah(v as string)}</span>
                                </div>
                            ))}
                        <div className="flex justify-between border-t pt-1 text-base font-semibold">
                            <span>Total</span>
                            <span className="tabular">{rupiah(o.total)}</span>
                        </div>
                    </div>
                </Panel>
                <div className="flex flex-col gap-4">
                    <Panel title="Detail">
                        <dl className="divide-y text-sm">
                            {[
                                ['Pelanggan', o.customer.name],
                                ['Gudang', o.warehouse.name],
                                ['Salesman', o.salesman?.name ?? '—'],
                                [
                                    q ? 'Berlaku s/d' : 'Rencana kirim',
                                    (q ? o.valid_until : o.expected_date) ? date((q ? o.valid_until : o.expected_date) as string) : '—',
                                ],
                                ['Dibuat oleh', o.creator?.name ?? '—'],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right">{v}</dd>
                                </div>
                            ))}
                        </dl>
                        {o.quotation && (
                            <Link href={`/sales-orders/${o.quotation.id}`} className="text-primary block border-t px-4 py-2 text-sm hover:underline">
                                Dari penawaran {o.quotation.number}
                            </Link>
                        )}
                        {o.orders.map((so) => (
                            <Link
                                key={so.id}
                                href={`/sales-orders/${so.id}`}
                                className="text-primary block border-t px-4 py-2 text-sm hover:underline"
                            >
                                Sales Order {so.number}
                            </Link>
                        ))}
                        {o.cancel_reason && <p className="text-muted-foreground border-t px-4 py-2 text-xs">Alasan: {o.cancel_reason}</p>}
                    </Panel>
                    {!q && (
                        <Panel title="Pengiriman">
                            {o.deliveries.length === 0 ? (
                                <p className="text-muted-foreground px-4 py-6 text-center text-sm">Belum ada pengiriman.</p>
                            ) : (
                                <ul className="divide-y">
                                    {o.deliveries.map((d) => (
                                        <li key={d.id}>
                                            <Link
                                                href={`/deliveries/${d.id}`}
                                                className="hover:bg-muted/50 flex items-center justify-between gap-2 px-4 py-2 text-sm"
                                            >
                                                <span>
                                                    <span className="font-mono text-xs">{d.number}</span>
                                                    <span className="text-muted-foreground block text-xs">
                                                        {date(d.date, 'short')} {d.sale ? `· faktur ${d.sale.number}` : ''}
                                                    </span>
                                                </span>
                                                <DocStatus
                                                    status={d.status === 'invoiced' ? 'posted' : d.status === 'void' ? 'void' : 'submitted'}
                                                    label={d.status_label}
                                                />
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    )}
                </div>
            </div>

            <Dialog open={dialog === 'deliver'} onOpenChange={(v) => !v && setDialog(null)}>
                <DialogContent className="sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Kirim barang</DialogTitle>
                        <DialogDescription>Stok berkurang saat pengiriman disimpan. Faktur dibuat dari halaman pengiriman.</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <Field label="Tanggal kirim" required error={deliver.errors.date}>
                            <Input type="date" className="h-9" value={deliver.data.date} onChange={(e) => deliver.setData('date', e.target.value)} />
                        </Field>
                        <Field label="Dari gudang">
                            <SelectInput
                                value={deliver.data.warehouse_id}
                                onChange={(v) => deliver.setData('warehouse_id', v)}
                                options={warehouses}
                            />
                        </Field>
                        <Field label="Kurir">
                            <Input className="h-9" value={deliver.data.courier} onChange={(e) => deliver.setData('courier', e.target.value)} />
                        </Field>
                        <Field label="Alamat kirim" className="sm:col-span-2">
                            <Input className="h-9" value={deliver.data.ship_to} onChange={(e) => deliver.setData('ship_to', e.target.value)} />
                        </Field>
                        <Field label="No. resi">
                            <Input
                                className="h-9"
                                value={deliver.data.tracking_number}
                                onChange={(e) => deliver.setData('tracking_number', e.target.value)}
                            />
                        </Field>
                    </div>
                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="py-1 text-left">Barang</th>
                                <th className="py-1 text-right">Sisa pesanan</th>
                                <th className="w-28 py-1 text-right">Kirim</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {o.items.map((i, k) => (
                                <tr key={i.id}>
                                    <td className="py-1.5">{i.product.name}</td>
                                    <td className="tabular py-1.5 text-right">
                                        {qty(remaining(i))} {i.unit.code}
                                    </td>
                                    <td className="py-1.5">
                                        <Input
                                            type="number"
                                            min={0}
                                            max={remaining(i)}
                                            step="any"
                                            className="tabular h-8 text-right"
                                            value={deliver.data.items[k].qty}
                                            onChange={(e) =>
                                                deliver.setData(
                                                    'items',
                                                    deliver.data.items.map((x, j) => (j === k ? { ...x, qty: e.target.value } : x)),
                                                )
                                            }
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {Object.values(deliver.errors)[0] && <p className="text-destructive text-sm">{Object.values(deliver.errors)[0]}</p>}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDialog(null)}>
                            Batal
                        </Button>
                        <Button disabled={deliver.processing} onClick={() => deliver.post(`/sales-orders/${o.id}/deliver`, opts)}>
                            {deliver.processing && <LoaderCircle className="animate-spin" />} Simpan pengiriman
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={dialog === 'convert'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Jadikan Sales Order?"
                description="Barang, harga, dan diskon disalin ke Sales Order baru. Penawaran ditandai diterima."
                confirmLabel="Buat Sales Order"
                onConfirm={() => act('convert')}
            />
            <ConfirmDialog
                open={dialog === 'reject' || dialog === 'cancel'}
                onOpenChange={(v) => !v && setDialog(null)}
                title={dialog === 'reject' ? 'Penawaran ditolak pelanggan?' : 'Batalkan / tutup Sales Order?'}
                description={dialog === 'cancel' ? 'Barang yang sudah dikirim tetap berlaku; sisa pesanan tidak akan dikirim.' : undefined}
                confirmLabel="Ya"
                destructive
                processing={reason.processing}
                onConfirm={() => reason.post(`/sales-orders/${o.id}/${dialog}`, opts)}
            >
                <Field label="Alasan" required error={reason.errors.reason}>
                    <Input value={reason.data.reason} onChange={(e) => reason.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
