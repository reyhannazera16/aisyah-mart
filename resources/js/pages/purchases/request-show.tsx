import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, ClipboardPen, Pencil, Send, ShoppingBag, X } from 'lucide-react';
import { useState } from 'react';
import { prTone } from './requests';

interface Props {
    request: {
        id: number;
        number: string;
        date: string;
        needed_date: string | null;
        status: string;
        status_label: string;
        notes: string | null;
        reject_reason: string | null;
        warehouse: { name: string };
        creator: { name: string } | null;
        approver: { name: string } | null;
        approved_at: string | null;
        items: {
            id: number;
            qty: string;
            ordered_qty: string;
            notes: string | null;
            product: { sku: string; name: string };
            unit: { code: string };
            supplier: { name: string } | null;
        }[];
        orders: { id: number; number: string; status: string; total: string; supplier: { name: string } }[];
    };
    suppliers: Option[];
    can: { edit: boolean; submit: boolean; approve: boolean; cancel: boolean; convert: boolean };
}

export default function PurchaseRequestShow({ request: r, suppliers, can }: Props) {
    const idem = useIdempotency();
    const [dialog, setDialog] = useState<null | 'reject' | 'convert' | 'cancel'>(null);
    const reason = useForm({ reason: '' });
    const convert = useForm({ supplier_id: '' });
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setDialog(null)) };
    const act = (a: string) => router.post(`/purchases/requests/${r.id}/${a}`, {}, opts);
    const missingSupplier = r.items.some((i) => !i.supplier && Number(i.qty) > Number(i.ordered_qty));

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Permintaan pembelian', href: '/purchases/requests' },
                { title: r.number, href: '#' },
            ]}
        >
            <Head title={r.number} />
            <PageHeader
                icon={ClipboardPen}
                title={`Permintaan ${r.number}`}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {r.warehouse.name} · {date(r.date)} · <DocStatus status={prTone[r.status] ?? 'draft'} label={r.status_label} />
                    </span>
                }
                actions={
                    <>
                        {can.edit && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={`/purchases/requests/${r.id}/edit`}>
                                    <Pencil /> Ubah
                                </Link>
                            </Button>
                        )}
                        {can.cancel && (
                            <Button variant="outline" size="sm" onClick={() => setDialog('cancel')}>
                                <X /> Batalkan
                            </Button>
                        )}
                        {can.submit && (
                            <Button size="sm" onClick={() => act('submit')}>
                                <Send /> Ajukan
                            </Button>
                        )}
                        {can.approve && (
                            <>
                                <Button variant="outline" size="sm" onClick={() => setDialog('reject')}>
                                    <X /> Tolak
                                </Button>
                                <Button size="sm" onClick={() => act('approve')}>
                                    <Check /> Setujui
                                </Button>
                            </>
                        )}
                        {can.convert && (
                            <Button size="sm" onClick={() => setDialog('convert')}>
                                <ShoppingBag /> Jadikan PO
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-[1fr_300px]">
                <Panel title="Barang">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-4 py-2 text-left">Barang</th>
                                <th className="px-3 py-2 text-right">Diminta</th>
                                <th className="px-3 py-2 text-right">Sudah PO</th>
                                <th className="px-4 py-2 text-left">Supplier</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {r.items.map((i) => (
                                <tr key={i.id}>
                                    <td className="px-4 py-2">
                                        <div className="font-medium">{i.product.name}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {i.product.sku}
                                            {i.notes ? ` · ${i.notes}` : ''}
                                        </div>
                                    </td>
                                    <td className="tabular px-3 py-2 text-right">
                                        {qty(i.qty)} {i.unit.code}
                                    </td>
                                    <td className="tabular px-3 py-2 text-right">{qty(i.ordered_qty)}</td>
                                    <td className="px-4 py-2">{i.supplier?.name ?? <span className="text-muted-foreground">Supplier utama</span>}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </Panel>
                <div className="flex flex-col gap-4">
                    <Panel title="Detail">
                        <dl className="divide-y text-sm">
                            {[
                                ['Diminta oleh', r.creator?.name ?? '—'],
                                ['Dibutuhkan', r.needed_date ? date(r.needed_date) : '—'],
                                ['Disetujui', r.approver ? `${r.approver.name} · ${date(r.approved_at as string, 'short')}` : '—'],
                                ['Keterangan', r.notes ?? '—'],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right">{v}</dd>
                                </div>
                            ))}
                        </dl>
                        {r.reject_reason && <p className="text-destructive border-t px-4 py-2 text-xs">Ditolak: {r.reject_reason}</p>}
                    </Panel>
                    {r.orders.length > 0 && (
                        <Panel title="PO yang dibuat">
                            <ul className="divide-y">
                                {r.orders.map((o) => (
                                    <li key={o.id}>
                                        <Link
                                            href={`/purchases/orders/${o.id}`}
                                            className="hover:bg-muted/50 flex justify-between gap-2 px-4 py-2 text-sm"
                                        >
                                            <span>
                                                <span className="font-mono text-xs">{o.number}</span>
                                                <span className="text-muted-foreground block text-xs">{o.supplier.name}</span>
                                            </span>
                                            <span className="tabular">{rupiah(o.total)}</span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>
            </div>
            <ConfirmDialog
                open={dialog === 'convert'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Jadikan PO?"
                description="Barang dikelompokkan per supplier menjadi PO draft. Harga awal = harga beli terakhir; periksa lalu setujui PO-nya."
                confirmLabel="Buat PO"
                processing={convert.processing}
                onConfirm={() => convert.post(`/purchases/requests/${r.id}/convert`, opts)}
            >
                {missingSupplier && (
                    <Field label="Supplier untuk barang tanpa supplier" help="Dipakai bila barang belum punya supplier utama.">
                        <SelectInput
                            value={convert.data.supplier_id}
                            onChange={(v) => convert.setData('supplier_id', v)}
                            options={suppliers}
                            allowEmpty
                        />
                    </Field>
                )}
                {Object.values(convert.errors)[0] && <p className="text-destructive text-sm">{Object.values(convert.errors)[0]}</p>}
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'reject' || dialog === 'cancel'}
                onOpenChange={(v) => !v && setDialog(null)}
                title={dialog === 'reject' ? 'Tolak permintaan?' : 'Batalkan permintaan?'}
                confirmLabel={dialog === 'reject' ? 'Tolak' : 'Batalkan'}
                destructive
                processing={reason.processing}
                onConfirm={() => (dialog === 'cancel' ? act('cancel') : reason.post(`/purchases/requests/${r.id}/reject`, opts))}
            >
                {dialog === 'reject' && (
                    <Field label="Alasan" required error={reason.errors.reason}>
                        <Input value={reason.data.reason} onChange={(e) => reason.setData('reason', e.target.value)} />
                    </Field>
                )}
            </ConfirmDialog>
        </AppLayout>
    );
}
