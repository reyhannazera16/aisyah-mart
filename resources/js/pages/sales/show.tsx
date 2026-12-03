import { DocStatus, payLabel, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProofPicker } from '@/components/app/proof';
import { TaggingBadges, type TaggedDoc } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { Ban, Download, HandCoins, Printer, ReceiptText, Undo2 } from 'lucide-react';
import { useState } from 'react';

interface Item {
    id: number;
    product_id: number;
    product: { sku: string; name: string };
    unit: { code: string };
    qty: string;
    conversion: string;
    base_qty: string;
    unit_price: string;
    discount: string;
    promo_discount: string;
    promotion: { name: string } | null;
    subtotal: string;
    tax_amount: string;
    net_amount: string;
    cogs: string | null;
    returned_qty: string;
}
interface Props {
    serials: Record<string, string[]>;
    sale: TaggedDoc & {
        id: number;
        customer_id: number | null;
        number: string;
        source: string;
        date: string;
        due_date: string | null;
        status: string;
        payment_status: string;
        notes: string | null;
        void_reason: string | null;
        gross_amount: string;
        line_discount: string;
        discount_amount: string;
        net_amount: string;
        tax_amount: string;
        rounding: string;
        total: string;
        paid_amount: string;
        change_amount: string;
        balance_due: string;
        returned_amount: string;
        cogs_amount: string | null;
        gross_profit: string | null;
        price_includes_tax: boolean;
        customer: { id: number; name: string; phone: string | null } | null;
        warehouse: { name: string };
        salesman: { name: string } | null;
        channel: { name: string } | null;
        creator: { name: string } | null;
        voider: { name: string } | null;
        voided_at: string | null;
        items: Item[];
        payments: {
            id: number;
            date: string;
            amount: string;
            kind: string;
            reference: string | null;
            is_void: boolean;
            method: { name: string };
            creator: { name: string } | null;
        }[];
        receipt: null | {
            id: number;
            number: string;
            status: string;
            status_label: string;
            courier: string | null;
            tracking_number: string | null;
            logs: {
                id: number;
                from_status: string | null;
                to_status: string;
                note: string | null;
                created_at: string;
                user: { name: string } | null;
            }[];
        };
        returns: {
            id: number;
            number: string;
            date: string;
            reason: string;
            total: string;
            settlement: string;
            creator: { name: string } | null;
            items: { product: { name: string }; qty: string; condition: string }[];
        }[];
    };
    payment_methods: (Option & { account: string; type: string })[];
    cash_accounts: Option[];
    statuses: Record<string, string>;
    transitions: string[];
    can: { void: boolean; pay: boolean; return: boolean; receipt_status: boolean; view_cost: boolean };
}

export default function SaleShow({ sale: s, payment_methods, cash_accounts, statuses, transitions, serials, can }: Props) {
    const idem = useIdempotency();
    const [dialog, setDialog] = useState<null | 'void' | 'pay' | 'return' | 'status'>(null);
    const close = () => setDialog(null);
    const opts = {
        preserveScroll: true,
        headers: idem.headers(),
        onSuccess: () => {
            idem.renew();
            close();
        },
    };
    const voidForm = useForm({ reason: '' });
    const payForm = useForm({
        amount: String(Number(s.balance_due)),
        payment_method_id: payment_methods[0]?.value ?? '',
        cash_account_id: payment_methods[0]?.account ?? '',
        reference: '',
        proof_ids: [] as number[],
    });
    const retForm = useForm({
        reason: '',
        settlement: Number(s.balance_due) > 0 ? 'reduce_receivable' : 'refund',
        cash_account_id: cash_accounts[0]?.value ?? '',
        items: s.items.map((i) => ({ sale_item_id: i.id, qty: '0', condition: 'good' })),
    });
    const statusForm = useForm({
        status: transitions[0] ?? '',
        note: '',
        courier: s.receipt?.courier ?? '',
        tracking_number: s.receipt?.tracking_number ?? '',
    });

    const retTotal = s.items.reduce((sum, i, idx) => {
        const q = Number(retForm.data.items[idx]?.qty || 0) * Number(i.conversion);
        return sum + (q / Number(i.base_qty)) * (Number(i.net_amount) + Number(i.tax_amount));
    }, 0);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title: s.number, href: '#' },
            ]}
        >
            <Head title={s.number} />
            <PageHeader
                icon={ReceiptText}
                title={s.number}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {s.source === 'pos' ? 'Transaksi kasir' : 'Invoice'} · {dateTime(s.date)} ·
                        {s.status === 'void' ? (
                            <DocStatus status="void" label="Dibatalkan" />
                        ) : (
                            <DocStatus status={payLabel[s.payment_status][1]} label={payLabel[s.payment_status][0]} />
                        )}
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" onClick={() => window.open(`/sales/${s.id}/print?paper=80mm`, 'struk', 'width=420,height=640')}>
                            <Printer /> Struk
                        </Button>
                        <Button variant="outline" onClick={() => window.open(`/sales/${s.id}/print?paper=A4`, '_blank')}>
                            <Printer /> Invoice A4
                        </Button>
                        <Button variant="outline" asChild>
                            <a href={`/sales/${s.id}/print?paper=pdf`}>
                                <Download /> PDF
                            </a>
                        </Button>
                        {can.return && (
                            <Button variant="outline" onClick={() => setDialog('return')}>
                                <Undo2 /> Retur
                            </Button>
                        )}
                        {can.void && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('void')}>
                                <Ban /> Batalkan
                            </Button>
                        )}
                        {can.pay && s.customer_id && (
                            <Button variant="outline" asChild>
                                <Link href={`/finance/notes?party_type=customer&party=${s.customer_id}&invoice=${s.id}`}>Nota kredit</Link>
                            </Button>
                        )}
                        {can.pay && s.customer_id && (
                            <Button variant="outline" asChild>
                                <Link href={`/finance/giros?direction=in`}>Bayar giro</Link>
                            </Button>
                        )}
                        {can.pay && (
                            <Button onClick={() => setDialog('pay')}>
                                <HandCoins /> Terima pembayaran
                            </Button>
                        )}
                    </>
                }
            />
            <TaggingBadges project={s.project} department={s.department} tags={s.tags} />
            {s.status === 'void' && (
                <div className="bg-destructive/10 text-destructive rounded-lg px-4 py-3 text-sm">
                    Dibatalkan oleh {s.voider?.name} pada {dateTime(s.voided_at)}: {s.void_reason}. Stok dan kas sudah dikembalikan.
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-[1fr_340px]">
                <div className="flex flex-col gap-4">
                    <Panel title="Barang">
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                    <tr>
                                        <th className="px-4 py-2 text-left">Barang</th>
                                        <th className="px-4 py-2 text-right">Qty</th>
                                        <th className="px-4 py-2 text-right">Harga</th>
                                        <th className="px-4 py-2 text-right">Diskon</th>
                                        <th className="px-4 py-2 text-right">Subtotal</th>
                                        {can.view_cost && <th className="px-4 py-2 text-right">HPP</th>}
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {s.items.map((i) => (
                                        <tr key={i.id}>
                                            <td className="px-4 py-2">
                                                <Link href={`/products/${i.product_id}`} className="hover:text-primary font-medium">
                                                    {i.product.name}
                                                </Link>
                                                <div className="text-muted-foreground text-xs">
                                                    {i.product.sku}
                                                    {i.promotion ? ` · promo ${i.promotion.name}` : ''}
                                                    {Number(i.returned_qty) > 0 ? ` · diretur ${qty(i.returned_qty)}` : ''}
                                                </div>
                                                {serials[i.product_id]?.length > 0 && (
                                                    <div className="text-muted-foreground mt-0.5 font-mono text-[11px]">
                                                        SN: {serials[i.product_id].join(', ')}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">
                                                {qty(i.qty)} {i.unit.code}
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">{rupiah(i.unit_price)}</td>
                                            <td className="tabular px-4 py-2 text-right">
                                                {Number(i.discount) + Number(i.promo_discount) > 0
                                                    ? `−${rupiah(Number(i.discount) + Number(i.promo_discount))}`
                                                    : '—'}
                                            </td>
                                            <td className="tabular px-4 py-2 text-right font-medium">{rupiah(i.subtotal)}</td>
                                            {can.view_cost && (
                                                <td className="tabular text-muted-foreground px-4 py-2 text-right">{rupiah(i.cogs)}</td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <div className="ml-auto grid w-full max-w-sm gap-1 border-t p-4 text-sm">
                            <Line l="Penjualan kotor" v={rupiah(s.gross_amount)} />
                            {Number(s.line_discount) > 0 && <Line l="Diskon & promo barang" v={`−${rupiah(s.line_discount)}`} />}
                            {Number(s.discount_amount) > 0 && <Line l="Diskon transaksi" v={`−${rupiah(s.discount_amount)}`} />}
                            <Line l="Penjualan bersih (DPP)" v={rupiah(s.net_amount)} />
                            {Number(s.tax_amount) > 0 && (
                                <Line l={`PPN${s.price_includes_tax ? ' (sudah termasuk)' : ''}`} v={rupiah(s.tax_amount)} />
                            )}
                            {Number(s.rounding) !== 0 && <Line l="Pembulatan" v={rupiah(s.rounding)} />}
                            <div className="flex justify-between border-t pt-1 text-base font-semibold">
                                <span>Total tagihan</span>
                                <span className="tabular">{rupiah(s.total)}</span>
                            </div>
                            <Line l="Sudah dibayar" v={rupiah(s.paid_amount)} />
                            {Number(s.change_amount) > 0 && <Line l="Kembalian" v={rupiah(s.change_amount)} />}
                            {Number(s.returned_amount) > 0 && <Line l="Nilai retur" v={`−${rupiah(s.returned_amount)}`} />}
                            {Number(s.balance_due) > 0 && (
                                <div className="text-warning flex justify-between font-semibold">
                                    <span>Sisa tagihan{s.due_date ? ` (jatuh tempo ${new Date(s.due_date).toLocaleDateString('id-ID')})` : ''}</span>
                                    <span className="tabular">{rupiah(s.balance_due)}</span>
                                </div>
                            )}
                        </div>
                        {can.view_cost && s.gross_profit !== null && (
                            <div className="bg-success/5 border-t px-4 py-3 text-sm">
                                Penjualan bersih {rupiah(s.net_amount)} − HPP {rupiah(s.cogs_amount)} ={' '}
                                <b className="text-success">laba kotor {rupiah(s.gross_profit)}</b>
                                {Number(s.net_amount) > 0 && (
                                    <span className="text-muted-foreground">
                                        {' '}
                                        ({((Number(s.gross_profit) / Number(s.net_amount)) * 100).toFixed(1)}%)
                                    </span>
                                )}
                            </div>
                        )}
                    </Panel>

                    <Panel title="Pembayaran">
                        {s.payments.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-4 text-sm">Belum ada pembayaran.</p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {s.payments.map((p) => (
                                    <li
                                        key={p.id}
                                        className={cn('flex items-center gap-3 px-4 py-2', p.is_void && 'text-muted-foreground line-through')}
                                    >
                                        <span className="w-36 text-xs">{dateTime(p.date)}</span>
                                        <span className="flex-1">
                                            {p.method.name}
                                            {p.kind === 'receivable' ? ' · pelunasan piutang' : ''}
                                            {p.reference ? ` · ${p.reference}` : ''}
                                        </span>
                                        <span className="tabular font-medium">{rupiah(p.amount)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>

                    {s.returns.length > 0 && (
                        <Panel title="Retur">
                            <ul className="divide-y text-sm">
                                {s.returns.map((r) => (
                                    <li key={r.id} className="px-4 py-2">
                                        <div className="flex justify-between">
                                            <span className="font-mono text-xs font-medium">{r.number}</span>
                                            <span className="tabular font-medium">{rupiah(r.total)}</span>
                                        </div>
                                        <div className="text-muted-foreground text-xs">
                                            {dateTime(r.date)} · {r.settlement === 'refund' ? 'uang dikembalikan' : 'mengurangi piutang'} · {r.reason}{' '}
                                            ·{' '}
                                            {r.items
                                                .map((x) => `${x.product.name} ${qty(x.qty)}${x.condition === 'damaged' ? ' (rusak)' : ''}`)
                                                .join(', ')}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>

                <div className="flex flex-col gap-4">
                    <Panel title="Detail">
                        <dl className="divide-y text-sm">
                            {[
                                ['Pelanggan', s.customer?.name ?? 'Umum'],
                                ['Gudang', s.warehouse.name],
                                ['Kasir / pembuat', s.creator?.name ?? '—'],
                                ...(s.salesman ? [['Salesman', s.salesman.name]] : []),
                                ...(s.channel ? [['Channel', s.channel.name]] : []),
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right">{v}</dd>
                                </div>
                            ))}
                        </dl>
                        {s.notes && <p className="border-t px-4 py-2 text-sm">{s.notes}</p>}
                    </Panel>
                    {s.receipt && (
                        <Panel
                            title={`Resi ${s.receipt.number}`}
                            description={s.receipt.tracking_number ? `${s.receipt.courier ?? 'Kurir'} · ${s.receipt.tracking_number}` : undefined}
                            actions={
                                can.receipt_status &&
                                transitions.length > 0 && (
                                    <Button size="sm" variant="outline" onClick={() => setDialog('status')}>
                                        Ubah status
                                    </Button>
                                )
                            }
                        >
                            <div className="px-4 pt-3">
                                <DocStatus
                                    status={
                                        ['completed', 'paid'].includes(s.receipt.status)
                                            ? 'posted'
                                            : ['cancelled', 'returned'].includes(s.receipt.status)
                                              ? 'void'
                                              : 'requested'
                                    }
                                    label={s.receipt.status_label}
                                />
                            </div>
                            <ol className="relative mx-4 my-3 border-l pl-4 text-sm">
                                {s.receipt.logs
                                    .slice()
                                    .reverse()
                                    .map((l) => (
                                        <li key={l.id} className="mb-3">
                                            <span className="bg-primary absolute -left-1 mt-1.5 size-2 rounded-full" />
                                            <div className="font-medium">{statuses[l.to_status]}</div>
                                            <div className="text-muted-foreground text-xs">
                                                {dateTime(l.created_at)} · {l.user?.name ?? 'Sistem'}
                                                {l.note ? ` · ${l.note}` : ''}
                                            </div>
                                        </li>
                                    ))}
                            </ol>
                        </Panel>
                    )}
                </div>
            </div>

            <ConfirmDialog
                open={dialog === 'void'}
                onOpenChange={(v) => !v && close()}
                title="Batalkan transaksi?"
                description="Stok dikembalikan dan uang yang diterima dicatat keluar kembali. Transaksi tetap tersimpan sebagai dibatalkan."
                confirmLabel="Batalkan"
                destructive
                processing={voidForm.processing}
                onConfirm={() => voidForm.post(`/sales/${s.id}/void`, opts)}
            >
                <Field label="Alasan" required error={voidForm.errors.reason}>
                    <Textarea value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>

            <ConfirmDialog
                open={dialog === 'pay'}
                onOpenChange={(v) => !v && close()}
                title="Terima pembayaran piutang"
                description={`Sisa tagihan ${rupiah(s.balance_due)}`}
                confirmLabel="Simpan pembayaran"
                processing={payForm.processing}
                onConfirm={() => payForm.post(`/sales/${s.id}/pay`, opts)}
            >
                <div className="grid gap-3">
                    <Field label="Jumlah" required error={payForm.errors.amount}>
                        <MoneyInput value={payForm.data.amount} onChange={(v) => payForm.setData('amount', v)} />
                    </Field>
                    <Field label="Metode" required>
                        <SelectInput
                            value={payForm.data.payment_method_id}
                            onChange={(v) =>
                                payForm.setData({
                                    ...payForm.data,
                                    payment_method_id: v,
                                    cash_account_id: payment_methods.find((m) => m.value === v)?.account ?? payForm.data.cash_account_id,
                                })
                            }
                            options={payment_methods}
                        />
                    </Field>
                    <Field label="Masuk ke akun">
                        <SelectInput
                            value={payForm.data.cash_account_id}
                            onChange={(v) => payForm.setData('cash_account_id', v)}
                            options={cash_accounts}
                        />
                    </Field>
                    <Field label="No. referensi">
                        <Input value={payForm.data.reference} onChange={(e) => payForm.setData('reference', e.target.value)} />
                    </Field>
                    <ProofPicker
                        value={payForm.data.proof_ids}
                        onChange={(ids) => payForm.setData('proof_ids', ids)}
                        required={payment_methods.find((m) => m.value === payForm.data.payment_method_id)?.type !== 'cash'}
                        error={payForm.errors.proof_ids ?? payForm.errors['proof_ids.0' as keyof typeof payForm.errors]}
                        label="Bukti pembayaran (bukti transfer / QRIS)"
                        onUse={(p) => payForm.setData((x) => ({ ...x, reference: x.reference || p.reference || '' }))}
                    />
                </div>
            </ConfirmDialog>

            <Dialog open={dialog === 'return'} onOpenChange={(v) => !v && close()}>
                <DialogContent className="sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Retur penjualan</DialogTitle>
                        <DialogDescription>
                            Isi jumlah yang dikembalikan pelanggan. Barang layak jual masuk lagi ke stok dengan HPP transaksi asal.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="max-h-72 overflow-y-auto">
                        <table className="w-full text-sm">
                            <thead className="text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="py-1 text-left">Barang</th>
                                    <th className="py-1 text-right">Bisa diretur</th>
                                    <th className="w-24 py-1">Qty</th>
                                    <th className="w-36 py-1">Kondisi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {s.items.map((i, idx) => {
                                    const avail = (Number(i.base_qty) - Number(i.returned_qty)) / Number(i.conversion);
                                    const row = retForm.data.items[idx];
                                    const upd = (patch: Partial<typeof row>) =>
                                        retForm.setData(
                                            'items',
                                            retForm.data.items.map((x, j) => (j === idx ? { ...x, ...patch } : x)),
                                        );
                                    return (
                                        <tr key={i.id}>
                                            <td className="py-2">{i.product.name}</td>
                                            <td className="tabular py-2 text-right">
                                                {qty(avail)} {i.unit.code}
                                            </td>
                                            <td className="py-2 pl-2">
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    max={avail}
                                                    step="any"
                                                    className="h-8 text-right"
                                                    value={row.qty}
                                                    onChange={(e) => upd({ qty: e.target.value })}
                                                />
                                            </td>
                                            <td className="py-2 pl-2">
                                                <SelectInput
                                                    value={row.condition}
                                                    onChange={(v) => upd({ condition: v })}
                                                    options={[
                                                        { value: 'good', label: 'Layak jual' },
                                                        { value: 'damaged', label: 'Rusak' },
                                                    ]}
                                                />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Penyelesaian" required>
                            <SelectInput
                                value={retForm.data.settlement}
                                onChange={(v) => retForm.setData('settlement', v)}
                                options={[
                                    { value: 'refund', label: 'Kembalikan uang' },
                                    ...(Number(s.balance_due) > 0 ? [{ value: 'reduce_receivable', label: 'Kurangi piutang' }] : []),
                                ]}
                            />
                        </Field>
                        {retForm.data.settlement === 'refund' && (
                            <Field label="Uang keluar dari" required error={retForm.errors.cash_account_id}>
                                <SelectInput
                                    value={retForm.data.cash_account_id}
                                    onChange={(v) => retForm.setData('cash_account_id', v)}
                                    options={cash_accounts}
                                />
                            </Field>
                        )}
                        <Field label="Alasan retur" required error={retForm.errors.reason} className="sm:col-span-2">
                            <Input
                                value={retForm.data.reason}
                                onChange={(e) => retForm.setData('reason', e.target.value)}
                                placeholder="Contoh: kemasan bocor"
                            />
                        </Field>
                    </div>
                    <DialogFooter className="items-center gap-2">
                        <span className="text-sm sm:mr-auto">
                            Nilai retur ± <b className="tabular">{rupiah(retTotal)}</b>
                        </span>
                        <Button variant="outline" onClick={close}>
                            Batal
                        </Button>
                        <Button disabled={retForm.processing || retTotal <= 0} onClick={() => retForm.post(`/sales/${s.id}/returns`, opts)}>
                            Simpan retur
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {s.receipt && (
                <ConfirmDialog
                    open={dialog === 'status'}
                    onOpenChange={(v) => !v && close()}
                    title="Ubah status resi"
                    confirmLabel="Simpan"
                    processing={statusForm.processing}
                    onConfirm={() => statusForm.put(`/receipts/${s.receipt!.id}/status`, { preserveScroll: true, onSuccess: close })}
                >
                    <div className="grid gap-3">
                        <Field label="Status baru">
                            <SelectInput
                                value={statusForm.data.status}
                                onChange={(v) => statusForm.setData('status', v)}
                                options={transitions.map((t) => ({ value: t, label: statuses[t] }))}
                            />
                        </Field>
                        {statusForm.data.status === 'shipped' && (
                            <>
                                <Field label="Kurir">
                                    <Input
                                        value={statusForm.data.courier}
                                        onChange={(e) => statusForm.setData('courier', e.target.value)}
                                        placeholder="JNE / J&T / SiCepat"
                                    />
                                </Field>
                                <Field label="No. resi kurir" required>
                                    <Input
                                        value={statusForm.data.tracking_number}
                                        onChange={(e) => statusForm.setData('tracking_number', e.target.value)}
                                    />
                                </Field>
                            </>
                        )}
                        <Field label="Catatan">
                            <Input value={statusForm.data.note} onChange={(e) => statusForm.setData('note', e.target.value)} />
                        </Field>
                    </div>
                </ConfirmDialog>
            )}
        </AppLayout>
    );
}

function Line({ l, v }: { l: string; v: string }) {
    return (
        <div className="flex justify-between">
            <span className="text-muted-foreground">{l}</span>
            <span className="tabular">{v}</span>
        </div>
    );
}
