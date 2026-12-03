import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProofPicker } from '@/components/app/proof';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { Ban, FileText, HandCoins, Undo2 } from 'lucide-react';
import { useState } from 'react';

interface Props {
    invoice: {
        id: number;
        supplier_id: number;
        number: string;
        supplier_invoice_number: string | null;
        date: string;
        due_date: string | null;
        status: string;
        payment_status: string;
        subtotal: string;
        extra_cost: string;
        tax_amount: string;
        total: string;
        paid_amount: string;
        returned_amount: string;
        balance_due: string;
        supplier: { name: string; bank_name: string | null; bank_account_number: string | null; bank_account_name: string | null };
        goods_receipt: {
            id: number;
            number: string;
            date: string;
            warehouse: { name: string };
            purchase_order: { id: number; number: string } | null;
            supplier_delivery_number: string | null;
            items: {
                id: number;
                product_id: number;
                product: { sku: string; name: string };
                unit: { code: string };
                qty: string;
                base_qty: string;
                unit_price: string;
                discount: string;
                extra_cost: string;
                unit_cost: string;
                total_cost: string;
                returned_qty: string;
            }[];
        } | null;
        is_opening: boolean;
        payments: {
            id: number;
            number: string;
            date: string;
            amount: string;
            reference: string | null;
            cash_account: { name: string };
            creator: { name: string } | null;
        }[];
        returns: {
            id: number;
            number: string;
            date: string;
            reason: string;
            total: string;
            settlement: string;
            items: { product: { name: string }; qty: string }[];
        }[];
    };
    cash_accounts: Option[];
    can: { pay: boolean; return: boolean; void: boolean };
}
const pay: Record<string, [string, string]> = { paid: ['Lunas', 'posted'], partial: ['Sebagian', 'requested'], unpaid: ['Belum bayar', 'void'] };

export default function InvoiceShow({ invoice: inv, cash_accounts, can }: Props) {
    const idem = useIdempotency();
    const [dialog, setDialog] = useState<null | 'pay' | 'return' | 'void'>(null);
    const opts = {
        preserveScroll: true,
        headers: idem.headers(),
        onSuccess: () => {
            idem.renew();
            setDialog(null);
        },
    };
    const payForm = useForm({
        amount: String(Number(inv.balance_due)),
        cash_account_id: cash_accounts[0]?.value ?? '',
        date: new Date().toISOString().slice(0, 10),
        reference: '',
        notes: '',
        proof_ids: [] as number[],
    });
    const retForm = useForm({
        reason: '',
        settlement: Number(inv.balance_due) > 0 ? 'reduce_payable' : 'refund',
        cash_account_id: cash_accounts[0]?.value ?? '',
        items: (inv.goods_receipt?.items ?? []).map((i) => ({ goods_receipt_item_id: i.id, qty: '0' })),
    });
    const voidForm = useForm({ reason: '' });
    const gr = inv.goods_receipt;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Faktur & hutang', href: '/purchases/invoices' },
                { title: inv.number, href: '#' },
            ]}
        >
            <Head title={inv.number} />
            <PageHeader
                icon={FileText}
                title={inv.number}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {inv.supplier.name} · {date(inv.date)} ·{' '}
                        {inv.status === 'void' ? (
                            <DocStatus status="void" label="Dibatalkan" />
                        ) : (
                            <DocStatus status={pay[inv.payment_status][1]} label={pay[inv.payment_status][0]} />
                        )}
                    </span>
                }
                actions={
                    <>
                        {can.void && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('void')}>
                                <Ban /> Batalkan penerimaan
                            </Button>
                        )}
                        {can.return && (
                            <Button variant="outline" onClick={() => setDialog('return')}>
                                <Undo2 /> Retur ke supplier
                            </Button>
                        )}
                        {can.pay && (
                            <Button variant="outline" asChild>
                                <Link href={`/finance/notes?party_type=supplier&party=${inv.supplier_id}&invoice=${inv.id}`}>Nota debit</Link>
                            </Button>
                        )}
                        {can.pay && (
                            <Button variant="outline" asChild>
                                <Link href="/finance/giros?direction=out">Bayar giro</Link>
                            </Button>
                        )}
                        {can.pay && (
                            <Button onClick={() => setDialog('pay')}>
                                <HandCoins /> Bayar
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
                <div className="flex flex-col gap-4">
                    <Panel
                        title={gr ? 'Barang diterima' : 'Saldo awal hutang'}
                        description={
                            gr
                                ? `Penerimaan ${gr.number} · ${gr.warehouse.name}`
                                : 'Faktur belum lunas yang dibawa dari sistem lama (Beecloud), tanpa rincian barang.'
                        }
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                    <tr>
                                        <th className="px-4 py-2 text-left">Barang</th>
                                        <th className="px-4 py-2 text-right">Qty</th>
                                        <th className="px-4 py-2 text-right">Harga</th>
                                        <th className="px-4 py-2 text-right">Biaya tamb.</th>
                                        <th className="px-4 py-2 text-right">HPP / unit</th>
                                        <th className="px-4 py-2 text-right">Total HPP</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {(gr?.items ?? []).map((i) => (
                                        <tr key={i.id}>
                                            <td className="px-4 py-2">
                                                <Link href={`/inventory/card/${i.product_id}`} className="hover:text-primary font-medium">
                                                    {i.product.name}
                                                </Link>
                                                <div className="text-muted-foreground text-xs">
                                                    {i.product.sku}
                                                    {Number(i.returned_qty) > 0 ? ` · diretur ${qty(i.returned_qty)}` : ''}
                                                </div>
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">
                                                {qty(i.qty)} {i.unit.code}
                                            </td>
                                            <td className="tabular px-4 py-2 text-right">{rupiah(i.unit_price)}</td>
                                            <td className="tabular px-4 py-2 text-right">{rupiah(i.extra_cost)}</td>
                                            <td className="tabular px-4 py-2 text-right">{rupiah(i.unit_cost, true)}</td>
                                            <td className="tabular px-4 py-2 text-right">{rupiah(i.total_cost)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <div className="ml-auto grid w-full max-w-sm gap-1 border-t p-4 text-sm">
                            {[
                                ['Subtotal', inv.subtotal],
                                ['Biaya tambahan', inv.extra_cost],
                                ['PPN masukan', inv.tax_amount],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between">
                                    <span className="text-muted-foreground">{k}</span>
                                    <span className="tabular">{rupiah(v)}</span>
                                </div>
                            ))}
                            <div className="flex justify-between border-t pt-1 font-semibold">
                                <span>Total faktur</span>
                                <span className="tabular">{rupiah(inv.total)}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Dibayar</span>
                                <span className="tabular">{rupiah(inv.paid_amount)}</span>
                            </div>
                            {Number(inv.returned_amount) > 0 && (
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">Retur</span>
                                    <span className="tabular">−{rupiah(inv.returned_amount)}</span>
                                </div>
                            )}
                            <div className="text-warning flex justify-between text-base font-semibold">
                                <span>Sisa hutang</span>
                                <span className="tabular">{rupiah(inv.balance_due)}</span>
                            </div>
                        </div>
                    </Panel>
                    <Panel title="Riwayat pembayaran">
                        {inv.payments.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-3 text-sm">Belum ada pembayaran.</p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {inv.payments.map((p) => (
                                    <li key={p.id} className="flex items-center gap-3 px-4 py-2">
                                        <span className="font-mono text-xs">{p.number}</span>
                                        <span className="text-muted-foreground flex-1 text-xs">
                                            {date(p.date)} · {p.cash_account.name}
                                            {p.reference ? ` · ${p.reference}` : ''} · {p.creator?.name}
                                        </span>
                                        <span className="tabular font-medium">{rupiah(p.amount)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                    {inv.returns.length > 0 && (
                        <Panel title="Retur ke supplier">
                            <ul className="divide-y text-sm">
                                {inv.returns.map((r) => (
                                    <li key={r.id} className="px-4 py-2">
                                        <div className="flex justify-between">
                                            <span className="font-mono text-xs">{r.number}</span>
                                            <span className="tabular font-medium">{rupiah(r.total)}</span>
                                        </div>
                                        <div className="text-muted-foreground text-xs">
                                            {dateTime(r.date)} · {r.reason} · {r.settlement === 'refund' ? 'dana dikembalikan' : 'mengurangi hutang'}{' '}
                                            · {r.items.map((x) => `${x.product.name} ${qty(x.qty)}`).join(', ')}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>
                <Panel title="Detail">
                    <dl className="divide-y text-sm">
                        {[
                            ['Supplier', inv.supplier.name],
                            ['No. faktur supplier', inv.supplier_invoice_number ?? '—'],
                            ['Surat jalan', gr?.supplier_delivery_number ?? '—'],
                            ['PO', gr?.purchase_order?.number ?? (gr ? 'Tanpa PO' : 'Saldo awal')],
                            ['Jatuh tempo', inv.due_date ? date(inv.due_date) : '—'],
                            [
                                'Rekening supplier',
                                inv.supplier.bank_account_number
                                    ? `${inv.supplier.bank_name ?? ''} ${inv.supplier.bank_account_number} a.n. ${inv.supplier.bank_account_name ?? ''}`
                                    : '—',
                            ],
                        ].map(([k, v]) => (
                            <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd className="text-right">{v}</dd>
                            </div>
                        ))}
                    </dl>
                    {gr?.purchase_order && (
                        <Link
                            href={`/purchases/orders/${gr.purchase_order.id}`}
                            className="text-primary block border-t px-4 py-2 text-sm hover:underline"
                        >
                            Lihat PO {gr.purchase_order.number}
                        </Link>
                    )}
                </Panel>
            </div>

            <ConfirmDialog
                open={dialog === 'pay'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Bayar hutang"
                description={`Sisa hutang ${rupiah(inv.balance_due)}`}
                confirmLabel="Simpan pembayaran"
                processing={payForm.processing}
                onConfirm={() => payForm.post(`/purchases/invoices/${inv.id}/pay`, opts)}
            >
                <div className="grid gap-3">
                    <Field label="Jumlah" required error={payForm.errors.amount}>
                        <MoneyInput value={payForm.data.amount} onChange={(v) => payForm.setData('amount', v)} />
                    </Field>
                    <Field label="Dibayar dari" required error={payForm.errors.cash_account_id}>
                        <SelectInput
                            value={payForm.data.cash_account_id}
                            onChange={(v) => payForm.setData('cash_account_id', v)}
                            options={cash_accounts}
                        />
                    </Field>
                    <Field label="Tanggal">
                        <Input type="date" value={payForm.data.date} onChange={(e) => payForm.setData('date', e.target.value)} />
                    </Field>
                    <Field label="No. referensi transfer">
                        <Input value={payForm.data.reference} onChange={(e) => payForm.setData('reference', e.target.value)} />
                    </Field>
                    <ProofPicker
                        value={payForm.data.proof_ids}
                        onChange={(ids) => payForm.setData('proof_ids', ids)}
                        required
                        error={payForm.errors.proof_ids ?? payForm.errors['proof_ids.0' as keyof typeof payForm.errors]}
                        label="Bukti pembayaran (bukti transfer / kuitansi)"
                        onUse={(p) => payForm.setData((x) => ({ ...x, date: p.doc_date ?? x.date, reference: x.reference || p.reference || '' }))}
                    />
                </div>
            </ConfirmDialog>

            <Dialog open={dialog === 'return'} onOpenChange={(v) => !v && setDialog(null)}>
                <DialogContent className="sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>Retur ke supplier</DialogTitle>
                        <DialogDescription>Qty dalam satuan dasar. Stok berkurang di HPP pembelian asal.</DialogDescription>
                    </DialogHeader>
                    <table className="w-full text-sm">
                        <tbody className="divide-y">
                            {(gr?.items ?? []).map((i, idx) => {
                                const avail = Number(i.base_qty) - Number(i.returned_qty);
                                return (
                                    <tr key={i.id}>
                                        <td className="py-2">
                                            {i.product.name}
                                            <div className="text-muted-foreground text-xs">bisa diretur {qty(avail)}</div>
                                        </td>
                                        <td className="w-28 py-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                max={avail}
                                                step="any"
                                                className="h-8 text-right"
                                                value={retForm.data.items[idx].qty}
                                                onChange={(e) =>
                                                    retForm.setData(
                                                        'items',
                                                        retForm.data.items.map((x, j) => (j === idx ? { ...x, qty: e.target.value } : x)),
                                                    )
                                                }
                                            />
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Penyelesaian">
                            <SelectInput
                                value={retForm.data.settlement}
                                onChange={(v) => retForm.setData('settlement', v)}
                                options={[
                                    ...(Number(inv.balance_due) > 0 ? [{ value: 'reduce_payable', label: 'Kurangi hutang' }] : []),
                                    { value: 'refund', label: 'Supplier mengembalikan dana' },
                                ]}
                            />
                        </Field>
                        {retForm.data.settlement === 'refund' && (
                            <Field label="Dana masuk ke">
                                <SelectInput
                                    value={retForm.data.cash_account_id}
                                    onChange={(v) => retForm.setData('cash_account_id', v)}
                                    options={cash_accounts}
                                />
                            </Field>
                        )}
                        <Field label="Alasan" required error={retForm.errors.reason} className="sm:col-span-2">
                            <Input value={retForm.data.reason} onChange={(e) => retForm.setData('reason', e.target.value)} />
                        </Field>
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setDialog(null)}>
                            Batal
                        </Button>
                        <Button disabled={retForm.processing} onClick={() => retForm.post(`/purchases/invoices/${inv.id}/returns`, opts)}>
                            Simpan retur
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={dialog === 'void'}
                onOpenChange={(v) => !v && setDialog(null)}
                title="Batalkan penerimaan?"
                description="Stok dikurangi kembali dengan transaksi pembalik dan faktur dibatalkan."
                confirmLabel="Batalkan"
                destructive
                processing={voidForm.processing}
                onConfirm={() => gr && voidForm.post(`/purchases/receipts/${gr.id}/void`, opts)}
            >
                <Field label="Alasan" required error={voidForm.errors.reason}>
                    <Textarea value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
