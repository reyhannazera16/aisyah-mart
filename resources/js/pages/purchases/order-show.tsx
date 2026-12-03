import { DocStatus, poTone, qty } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Ban, CheckCircle2, ClipboardList, PackageCheck, Pencil, Printer } from 'lucide-react';
import { useState } from 'react';

interface Props {
    order: {
        id: number;
        number: string;
        date: string;
        expected_date: string | null;
        status: string;
        status_label: string;
        notes: string | null;
        cancel_reason: string | null;
        subtotal: string;
        tax_amount: string;
        total: string;
        approved_at: string | null;
        supplier: { name: string; phone: string | null; address: string | null };
        warehouse: { name: string };
        creator: { name: string } | null;
        approver: { name: string } | null;
        items: {
            id: number;
            product_id: number;
            product: { sku: string; name: string };
            unit: { code: string };
            qty: string;
            unit_price: string;
            discount: string;
            tax_rate: string;
            subtotal: string;
            received_qty: string;
        }[];
        receipts: {
            id: number;
            number: string;
            date: string;
            status: string;
            invoice: { id: number; number: string; total: string; payment_status: string } | null;
        }[];
    };
    can: { edit: boolean; approve: boolean; receive: boolean; cancel: boolean };
}

export default function OrderShow({ order: o, can }: Props) {
    const [cancel, setCancel] = useState(false);
    const form = useForm({ reason: '' });
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Purchase Order', href: '/purchases/orders' },
                { title: o.number, href: '#' },
            ]}
        >
            <Head title={o.number} />
            <PageHeader
                icon={ClipboardList}
                title={o.number}
                description={
                    <span className="flex items-center gap-2">
                        {o.supplier.name} · {date(o.date)} · <DocStatus status={poTone[o.status]} label={o.status_label} />
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" onClick={() => window.print()}>
                            <Printer /> Cetak
                        </Button>
                        {can.edit && (
                            <Button variant="outline" asChild>
                                <Link href={`/purchases/orders/${o.id}/edit`}>
                                    <Pencil /> Ubah
                                </Link>
                            </Button>
                        )}
                        {can.cancel && (
                            <Button variant="outline" className="text-destructive" onClick={() => setCancel(true)}>
                                <Ban /> {o.status === 'partial' ? 'Tutup sisa PO' : 'Batalkan'}
                            </Button>
                        )}
                        {can.approve && (
                            <Button onClick={() => router.post(`/purchases/orders/${o.id}/approve`)}>
                                <CheckCircle2 /> Setujui
                            </Button>
                        )}
                        {can.receive && (
                            <Button asChild>
                                <Link href={`/purchases/receipts/create?po=${o.id}`}>
                                    <PackageCheck /> Terima barang
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />
            {o.cancel_reason && (
                <div className="bg-destructive/10 text-destructive rounded-lg px-4 py-3 text-sm">
                    {o.status === 'closed' ? 'Sisa PO ditutup' : 'Dibatalkan'}: {o.cancel_reason}
                </div>
            )}
            <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
                <Panel title="Barang">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Barang</th>
                                    <th className="px-4 py-2 text-right">Dipesan</th>
                                    <th className="px-4 py-2 text-right">Diterima</th>
                                    <th className="px-4 py-2 text-right">Harga</th>
                                    <th className="px-4 py-2 text-right">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {o.items.map((i) => {
                                    const pct = Math.min(100, (Number(i.received_qty) / Number(i.qty)) * 100);
                                    return (
                                        <tr key={i.id}>
                                            <td className="px-4 py-2">
                                                <div className="font-medium">{i.product.name}</div>
                                                <div className="text-muted-foreground text-xs">{i.product.sku}</div>
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">
                                                {qty(i.qty)} {i.unit.code}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                <span className={cn('tabular', pct >= 100 ? 'text-success' : pct > 0 ? 'text-warning' : '')}>
                                                    {qty(i.received_qty)}
                                                </span>
                                                <div className="bg-muted mt-1 ml-auto h-1 w-20 overflow-hidden rounded">
                                                    <div className="bg-primary h-full" style={{ width: `${pct}%` }} />
                                                </div>
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">
                                                {rupiah(i.unit_price)}
                                                {Number(i.tax_rate) > 0 && (
                                                    <div className="text-muted-foreground text-xs">PPN {Number(i.tax_rate)}%</div>
                                                )}
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">{rupiah(i.subtotal)}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div className="ml-auto grid w-full max-w-xs gap-1 border-t p-4 text-sm">
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">Subtotal</span>
                            <span className="tabular">{rupiah(o.subtotal)}</span>
                        </div>
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">PPN</span>
                            <span className="tabular">{rupiah(o.tax_amount)}</span>
                        </div>
                        <div className="flex justify-between border-t pt-1 font-semibold">
                            <span>Total</span>
                            <span className="tabular">{rupiah(o.total)}</span>
                        </div>
                    </div>
                </Panel>
                <div className="flex flex-col gap-4">
                    <Panel title="Detail">
                        <dl className="divide-y text-sm">
                            {[
                                ['Supplier', o.supplier.name],
                                ['Gudang', o.warehouse.name],
                                ['Perkiraan tiba', o.expected_date ? date(o.expected_date) : '—'],
                                ['Dibuat', o.creator?.name ?? '—'],
                                ['Disetujui', o.approver ? `${o.approver.name} · ${dateTime(o.approved_at)}` : '—'],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right">{v}</dd>
                                </div>
                            ))}
                        </dl>
                        {o.notes && <p className="border-t px-4 py-2 text-sm">{o.notes}</p>}
                    </Panel>
                    <Panel title="Penerimaan & faktur">
                        {o.receipts.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-3 text-sm">Belum ada barang diterima.</p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {o.receipts.map((r) => (
                                    <li key={r.id} className="px-4 py-2">
                                        <div className="flex justify-between">
                                            <span className="font-mono text-xs">{r.number}</span>
                                            <span className="text-muted-foreground text-xs">{dateTime(r.date)}</span>
                                        </div>
                                        {r.invoice && (
                                            <Link href={`/purchases/invoices/${r.invoice.id}`} className="text-primary text-xs hover:underline">
                                                Faktur {r.invoice.number} · {rupiah(r.invoice.total)}
                                            </Link>
                                        )}
                                        {r.status === 'void' && <span className="text-destructive text-xs"> (dibatalkan)</span>}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </div>
            </div>
            <ConfirmDialog
                open={cancel}
                onOpenChange={setCancel}
                title={o.status === 'partial' ? 'Tutup sisa PO?' : 'Batalkan PO?'}
                description="Barang yang sudah diterima tetap tercatat."
                confirmLabel="Ya"
                destructive
                processing={form.processing}
                onConfirm={() => form.post(`/purchases/orders/${o.id}/cancel`, { onSuccess: () => setCancel(false) })}
            >
                <Field label="Alasan" required error={form.errors.reason}>
                    <Textarea value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
