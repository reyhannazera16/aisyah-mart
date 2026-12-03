import { Direction, DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Ban, CheckCircle2, FileText, PackageMinus, PackagePlus, Pencil, Printer, Trash2 } from 'lucide-react';
import { useState } from 'react';

interface Item {
    id: number;
    product_id: number;
    product: { sku: string; name: string };
    unit: { code: string };
    qty: string;
    base_qty: string;
    conversion: string;
    unit_price: string | null;
    discount: string | null;
    extra_cost: string | null;
    unit_cost: string | null;
    total_cost: string | null;
    notes: string | null;
}

interface Props {
    direction: 'in' | 'out';
    document: {
        id: number;
        number: string;
        date: string;
        status: 'draft' | 'posted' | 'void';
        source_label: string;
        reference: string | null;
        notes: string | null;
        extra_cost: string;
        total: string | null;
        warehouse: { name: string };
        supplier: { code: string; name: string } | null;
        customer: { code: string; name: string } | null;
        creator: { name: string } | null;
        poster: { name: string } | null;
        voider: { name: string } | null;
        posted_at: string | null;
        voided_at: string | null;
        void_reason: string | null;
        created_at: string;
        items: Item[];
        attachments: { id: number; name: string; size: number; url: string }[];
    };
    movements: {
        id: number;
        product: string;
        product_id: number;
        direction: string;
        type: string;
        qty: string;
        unit_cost: string | null;
        total_cost: string | null;
        before: string;
        after: string;
        reason: string | null;
    }[];
    can: { edit: boolean; post: boolean; void: boolean; view_cost: boolean };
}

export default function StockDocumentShow({ direction, document: doc, movements, can }: Props) {
    const isIn = direction === 'in';
    const title = isIn ? 'Barang Masuk' : 'Barang Keluar';
    const [postOpen, setPostOpen] = useState(false);
    const [voidOpen, setVoidOpen] = useState(false);
    const [delOpen, setDelOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const idem = useIdempotency();
    const voidForm = useForm({ reason: '' });

    const post = () =>
        router.post(
            `/inventory/${direction}/${doc.id}/post`,
            {},
            {
                headers: idem.headers(),
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => {
                    setBusy(false);
                    setPostOpen(false);
                    idem.renew();
                },
            },
        );

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title, href: `/inventory/${direction}` },
                { title: doc.number, href: '#' },
            ]}
        >
            <Head title={doc.number} />
            <PageHeader
                icon={isIn ? PackagePlus : PackageMinus}
                title={doc.number}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {title} · {doc.source_label} · <DocStatus status={doc.status} />
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" onClick={() => window.print()}>
                            <Printer /> Cetak
                        </Button>
                        {can.edit && (
                            <Button variant="outline" asChild>
                                <Link href={`/inventory/${direction}/${doc.id}/edit`}>
                                    <Pencil /> Ubah
                                </Link>
                            </Button>
                        )}
                        {can.edit && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDelOpen(true)}>
                                <Trash2 /> Hapus draft
                            </Button>
                        )}
                        {can.void && (
                            <Button variant="outline" className="text-destructive" onClick={() => setVoidOpen(true)}>
                                <Ban /> Batalkan
                            </Button>
                        )}
                        {can.post && (
                            <Button onClick={() => setPostOpen(true)}>
                                <CheckCircle2 /> Posting
                            </Button>
                        )}
                    </>
                }
            />

            {doc.status === 'draft' && (
                <div className="bg-warning/10 text-warning rounded-lg px-4 py-3 text-sm">
                    Dokumen masih <b>draft</b> — stok belum berubah. Klik <b>Posting</b> setelah barang dicek.
                </div>
            )}
            {doc.status === 'void' && (
                <div className="bg-destructive/10 text-destructive rounded-lg px-4 py-3 text-sm">
                    Dibatalkan oleh {doc.voider?.name} pada {dateTime(doc.voided_at)}. Alasan: {doc.void_reason}. Stok sudah dikembalikan dengan
                    transaksi pembalik.
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
                <Panel title="Barang">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Barang</th>
                                    <th className="px-4 py-2 text-right">Qty</th>
                                    {can.view_cost && isIn && <th className="px-4 py-2 text-right">Harga</th>}
                                    {can.view_cost && isIn && <th className="px-4 py-2 text-right">Diskon</th>}
                                    {can.view_cost && isIn && <th className="px-4 py-2 text-right">Biaya tamb.</th>}
                                    {can.view_cost && <th className="px-4 py-2 text-right">HPP / unit</th>}
                                    {can.view_cost && <th className="px-4 py-2 text-right">Total HPP</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {doc.items.map((i) => (
                                    <tr key={i.id}>
                                        <td className="px-4 py-2">
                                            <Link href={`/inventory/card/${i.product_id}`} className="hover:text-primary font-medium">
                                                {i.product.name}
                                            </Link>
                                            <div className="text-muted-foreground text-xs">
                                                {i.product.sku}
                                                {i.notes ? ` · ${i.notes}` : ''}
                                            </div>
                                        </td>
                                        <td className="tabular px-4 py-2 text-right whitespace-nowrap">
                                            {qty(i.qty)} {i.unit.code}
                                            {Number(i.conversion) !== 1 && <div className="text-muted-foreground text-xs">= {qty(i.base_qty)}</div>}
                                        </td>
                                        {can.view_cost && isIn && <td className="tabular px-4 py-2 text-right">{rupiah(i.unit_price)}</td>}
                                        {can.view_cost && isIn && <td className="tabular px-4 py-2 text-right">{rupiah(i.discount)}</td>}
                                        {can.view_cost && isIn && <td className="tabular px-4 py-2 text-right">{rupiah(i.extra_cost)}</td>}
                                        {can.view_cost && (
                                            <td className="tabular px-4 py-2 text-right">
                                                {doc.status === 'draft' && !isIn ? '—' : rupiah(i.unit_cost, true)}
                                            </td>
                                        )}
                                        {can.view_cost && (
                                            <td className="tabular px-4 py-2 text-right font-medium">
                                                {doc.status === 'draft' && !isIn ? '—' : rupiah(i.total_cost)}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {can.view_cost && doc.total !== null && (doc.status !== 'draft' || isIn) && (
                        <div className="flex justify-end gap-6 border-t px-4 py-3 text-sm">
                            {isIn && Number(doc.extra_cost) > 0 && (
                                <span className="text-muted-foreground">Termasuk biaya tambahan {rupiah(doc.extra_cost)}</span>
                            )}
                            <span className="font-semibold">Total {rupiah(doc.total)}</span>
                        </div>
                    )}
                </Panel>

                <div className="flex flex-col gap-4">
                    <Panel title="Detail">
                        <dl className="divide-y text-sm">
                            {[
                                ['Tanggal', dateTime(doc.date)],
                                [isIn ? 'Gudang tujuan' : 'Gudang asal', doc.warehouse.name],
                                ...(doc.supplier ? [['Supplier', doc.supplier.name]] : []),
                                ...(doc.customer ? [['Pelanggan', doc.customer.name]] : []),
                                ['Referensi', doc.reference ?? '—'],
                                ['Dibuat oleh', `${doc.creator?.name ?? '—'} · ${dateTime(doc.created_at)}`],
                                ['Diposting oleh', doc.poster ? `${doc.poster.name} · ${dateTime(doc.posted_at)}` : '—'],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-3 px-4 py-2">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right">{v}</dd>
                                </div>
                            ))}
                        </dl>
                        {doc.notes && <p className="border-t px-4 py-3 text-sm whitespace-pre-line">{doc.notes}</p>}
                    </Panel>
                    {doc.attachments.length > 0 && (
                        <Panel title="Lampiran">
                            <ul className="divide-y text-sm">
                                {doc.attachments.map((a) => (
                                    <li key={a.id}>
                                        <a
                                            href={a.url}
                                            target="_blank"
                                            rel="noopener"
                                            className="hover:bg-muted/50 flex items-center gap-2 px-4 py-2"
                                        >
                                            <FileText className="text-muted-foreground size-4" />
                                            <span className="flex-1 truncate">{a.name}</span>
                                            <span className="text-muted-foreground text-xs">{Math.ceil(a.size / 1024)} KB</span>
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>
            </div>

            {movements.length > 0 && (
                <Panel title="Jejak di kartu stok" description="Pergerakan stok yang dibuat oleh dokumen ini (termasuk pembatalannya).">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Barang</th>
                                    <th className="px-4 py-2 text-left">Jenis</th>
                                    <th className="px-4 py-2 text-right">Qty</th>
                                    <th className="px-4 py-2 text-right">Saldo sebelum</th>
                                    <th className="px-4 py-2 text-right">Saldo sesudah</th>
                                    {can.view_cost && <th className="px-4 py-2 text-right">Nilai</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {movements.map((m) => (
                                    <tr key={m.id}>
                                        <td className="px-4 py-2">
                                            <Link className="hover:text-primary" href={`/inventory/card/${m.product_id}`}>
                                                {m.product}
                                            </Link>
                                        </td>
                                        <td className="px-4 py-2">
                                            <Direction direction={m.direction} label={m.type} />
                                        </td>
                                        <td className="tabular px-4 py-2 text-right">{qty(m.qty)}</td>
                                        <td className="tabular text-muted-foreground px-4 py-2 text-right">{qty(m.before)}</td>
                                        <td className="tabular px-4 py-2 text-right font-medium">{qty(m.after)}</td>
                                        {can.view_cost && <td className="tabular px-4 py-2 text-right">{rupiah(m.total_cost)}</td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            )}

            <ConfirmDialog
                open={postOpen}
                onOpenChange={setPostOpen}
                title="Posting dokumen ini?"
                description={
                    isIn
                        ? 'Stok bertambah dan HPP dihitung ulang. Dokumen tidak bisa diubah setelah diposting.'
                        : 'Stok berkurang sesuai daftar barang. Dokumen tidak bisa diubah setelah diposting.'
                }
                confirmLabel="Ya, posting"
                processing={busy}
                onConfirm={post}
            />
            <ConfirmDialog
                open={voidOpen}
                onOpenChange={setVoidOpen}
                title="Batalkan dokumen?"
                description="Sistem membuat transaksi pembalik di kartu stok — histori asli tetap tersimpan dan tercatat di audit log."
                confirmLabel="Batalkan dokumen"
                destructive
                processing={voidForm.processing}
                onConfirm={() =>
                    voidForm.post(`/inventory/${direction}/${doc.id}/void`, {
                        headers: idem.headers(),
                        preserveScroll: true,
                        onSuccess: () => {
                            setVoidOpen(false);
                            idem.renew();
                        },
                    })
                }
            >
                <Field label="Alasan pembatalan" required error={voidForm.errors.reason}>
                    <Textarea
                        value={voidForm.data.reason}
                        onChange={(e) => voidForm.setData('reason', e.target.value)}
                        placeholder="Contoh: salah input gudang tujuan"
                    />
                </Field>
            </ConfirmDialog>
            <ConfirmDialog
                open={delOpen}
                onOpenChange={setDelOpen}
                title="Hapus draft ini?"
                description="Draft belum memengaruhi stok, sehingga aman dihapus."
                confirmLabel="Hapus"
                destructive
                onConfirm={() => router.delete(`/inventory/${direction}/${doc.id}`)}
            />
        </AppLayout>
    );
}
