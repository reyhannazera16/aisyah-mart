import { useIdempotency } from '@/components/app/inventory';
import { EmptyState, Field, MoneyInput, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { ProofPicker } from '@/components/app/proof';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { getJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowDownToLine, ArrowUpFromLine, LoaderCircle, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';

type Kind = 'receivable' | 'payable';
interface Row {
    id: number;
    number: string;
    date: string;
    party: string;
    total: string;
    count: number;
    cash_account: string | null;
    method: string | null;
    reference: string | null;
    notes: string | null;
    user: string | null;
    lines: { number: string; url: string; amount: string }[];
}
type MethodOption = Option & { type: string; cash_account_id: string | null };
interface Props {
    type: Kind;
    rows: Paginated<Row>;
    filters: { q: string; from: string; to: string };
    outstanding: string;
    options: { parties: Option[]; cash_accounts: Option[]; methods: MethodOption[] };
    proof_required: boolean;
    can: { manage: boolean };
}
type Invoice = { id: number; number: string; ref: string | null; date: string; due_date: string | null; total: string; balance_due: string };

const today = () => new Date().toISOString().slice(0, 10);
const num = (v: string) => Number(v || 0);

/** Kas/Bank › Penerimaan (piutang pelanggan) & Pembayaran (hutang supplier) — banyak faktur dalam satu dokumen. */
export default function PaymentBatches({ type, rows, filters, outstanding, options, proof_required, can }: Props) {
    const receivable = type === 'receivable';
    const base = receivable ? '/finance/receipts' : '/finance/payments';
    const party = receivable ? 'pelanggan' : 'supplier';
    const [f, setF] = useFilters(filters);
    const idem = useIdempotency();
    const [open, setOpen] = useState(false);
    const [invoices, setInvoices] = useState<Invoice[] | null>(null);
    const [allocate, setAllocate] = useState('');
    const form = useForm({
        party_id: '',
        payment_method_id: receivable ? (options.methods.find((m) => m.type === 'cash')?.value ?? options.methods[0]?.value ?? '') : '',
        cash_account_id: receivable ? '' : (options.cash_accounts[0]?.value ?? ''),
        date: today(),
        reference: '',
        notes: '',
        amounts: {} as Record<number, string>,
        proof_ids: [] as number[],
    });
    const method = options.methods.find((m) => m.value === form.data.payment_method_id);
    const total = useMemo(() => Object.values(form.data.amounts).reduce((s, v) => s + num(v), 0), [form.data.amounts]);
    const needProof = proof_required && (!receivable || method?.type !== 'cash');

    const pickParty = (id: string) => {
        form.setData((d) => ({ ...d, party_id: id, amounts: {} }));
        setAllocate('');
        setInvoices(null);
        if (id) getJson<Invoice[]>(`${base}/invoices?party=${id}`).then(setInvoices);
    };
    const setAmount = (id: number, v: string) => form.setData('amounts', { ...form.data.amounts, [id]: v });
    const payAll = () => form.setData('amounts', Object.fromEntries((invoices ?? []).map((i) => [i.id, String(num(i.balance_due))])));
    // bagi jumlah uang ke faktur paling lama dulu
    const distribute = (v: string) => {
        setAllocate(v);
        let left = num(v);
        const out: Record<number, string> = {};
        (invoices ?? []).forEach((i) => {
            const take = Math.min(left, num(i.balance_due));
            if (take > 0) out[i.id] = String(Math.round(take * 100) / 100);
            left -= take;
        });
        form.setData('amounts', out);
    };
    const submit = () => {
        form.transform((d) => ({
            party_id: d.party_id,
            payment_method_id: d.payment_method_id || null,
            cash_account_id: d.cash_account_id || null,
            date: d.date,
            reference: d.reference,
            notes: d.notes,
            proof_ids: d.proof_ids,
            lines: Object.entries(d.amounts)
                .filter(([, a]) => num(a) > 0)
                .map(([id, amount]) => ({ invoice_id: Number(id), amount })),
        }));
        form.post(base, {
            preserveScroll: true,
            headers: idem.headers(),
            onSuccess: () => {
                idem.renew();
                setOpen(false);
            },
        });
    };
    const err = (form.errors as Record<string, string>).lines ?? Object.entries(form.errors).find(([k]) => k.startsWith('lines'))?.[1];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: receivable ? 'Penerimaan piutang' : 'Pembayaran hutang', href: base },
            ]}
        >
            <Head title={receivable ? 'Penerimaan piutang' : 'Pembayaran hutang'} />
            <PageHeader
                icon={receivable ? ArrowDownToLine : ArrowUpFromLine}
                title={receivable ? 'Penerimaan piutang' : 'Pembayaran hutang'}
                description={
                    receivable
                        ? 'Terima pembayaran pelanggan untuk satu atau banyak faktur sekaligus dalam satu dokumen.'
                        : 'Bayar supplier untuk satu atau banyak faktur pembelian sekaligus dalam satu dokumen.'
                }
                actions={
                    can.manage && (
                        <Button
                            onClick={() => {
                                form.reset();
                                form.clearErrors();
                                setInvoices(null);
                                setAllocate('');
                                setOpen(true);
                            }}
                        >
                            <Plus /> {receivable ? 'Terima pembayaran' : 'Bayar supplier'}
                        </Button>
                    )
                }
            />
            <div className="bg-card rounded-xl border p-4">
                <div className="text-muted-foreground text-sm">
                    {receivable ? 'Total piutang pelanggan belum dibayar' : 'Total hutang ke supplier belum dibayar'}
                </div>
                <div className="tabular mt-1 text-xl font-semibold">{rupiah(outstanding)}</div>
            </div>
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder={`Nomor, referensi, atau nama ${party}…`} />
                    <div className="flex items-center gap-1.5">
                        <Input type="date" className="h-9 w-[9.5rem]" value={f.from} onChange={(e) => setF({ from: e.target.value })} />
                        <span className="text-muted-foreground text-sm">–</span>
                        <Input type="date" className="h-9 w-[9.5rem]" value={f.to} onChange={(e) => setF({ to: e.target.value })} />
                    </div>
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState
                        icon={receivable ? ArrowDownToLine : ArrowUpFromLine}
                        title={`Belum ada ${receivable ? 'penerimaan' : 'pembayaran'}`}
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead className="capitalize">{party}</TableHead>
                                <TableHead>Faktur dibayar</TableHead>
                                <TableHead>{receivable ? 'Masuk ke' : 'Dibayar dari'}</TableHead>
                                <TableHead className="text-right">Total</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell className="font-mono text-xs font-medium">
                                        {r.number}
                                        {r.reference && <div className="text-muted-foreground font-sans">{r.reference}</div>}
                                    </TableCell>
                                    <TableCell>{date(r.date, 'short')}</TableCell>
                                    <TableCell>{r.party}</TableCell>
                                    <TableCell className="text-xs">
                                        {r.lines.map((l, i) => (
                                            <span key={i}>
                                                {i > 0 && ', '}
                                                <Link href={l.url} className="text-primary hover:underline">
                                                    {l.number}
                                                </Link>{' '}
                                                ({rupiah(l.amount)})
                                            </span>
                                        ))}
                                    </TableCell>
                                    <TableCell>
                                        {r.cash_account}
                                        {r.method && <div className="text-muted-foreground text-xs">{r.method}</div>}
                                    </TableCell>
                                    <TableCell className="tabular text-right font-medium">{rupiah(r.total)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-2xl">
                    <SheetHeader className="border-b">
                        <SheetTitle>{receivable ? 'Terima pembayaran pelanggan' : 'Bayar ke supplier'}</SheetTitle>
                        <SheetDescription>Pilih {party}, lalu isi jumlah bayar per faktur — atau isi jumlah uang dan bagi otomatis.</SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 p-4 sm:grid-cols-2">
                        <Field label={receivable ? 'Pelanggan' : 'Supplier'} required error={form.errors.party_id} className="sm:col-span-2">
                            <SelectInput
                                value={form.data.party_id}
                                onChange={pickParty}
                                options={options.parties}
                                placeholder={options.parties.length ? `Pilih ${party}` : `Tidak ada ${party} dengan tagihan terbuka`}
                            />
                        </Field>
                        {receivable ? (
                            <Field label="Cara bayar" required error={form.errors.payment_method_id}>
                                <SelectInput
                                    value={form.data.payment_method_id}
                                    onChange={(v) => form.setData('payment_method_id', v)}
                                    options={options.methods}
                                />
                            </Field>
                        ) : null}
                        <Field
                            label={receivable ? 'Masuk ke akun' : 'Dibayar dari akun'}
                            required={!receivable}
                            error={form.errors.cash_account_id}
                            help={receivable ? 'Kosongkan untuk memakai akun bawaan cara bayar.' : undefined}
                        >
                            <SelectInput
                                value={form.data.cash_account_id}
                                onChange={(v) => form.setData('cash_account_id', v)}
                                options={options.cash_accounts}
                                allowEmpty={receivable}
                                emptyLabel="Akun bawaan cara bayar"
                            />
                        </Field>
                        <Field label="Tanggal" required error={form.errors.date}>
                            <Input type="date" className="h-9" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                        </Field>
                        <Field label="No. referensi" error={form.errors.reference}>
                            <Input
                                className="h-9"
                                placeholder="No. transfer / kuitansi"
                                value={form.data.reference}
                                onChange={(e) => form.setData('reference', e.target.value)}
                            />
                        </Field>
                    </div>

                    {form.data.party_id && (
                        <div className="border-t">
                            {invoices === null ? (
                                <LoaderCircle className="text-muted-foreground mx-auto my-6 size-5 animate-spin" />
                            ) : invoices.length === 0 ? (
                                <p className="text-muted-foreground p-4 text-sm">Tidak ada faktur yang belum lunas.</p>
                            ) : (
                                <>
                                    <div className="flex flex-wrap items-end gap-2 p-4">
                                        <Field label="Jumlah uang (bagi otomatis, faktur terlama dulu)" className="min-w-56 flex-1">
                                            <MoneyInput value={allocate} onChange={distribute} />
                                        </Field>
                                        <Button type="button" variant="outline" onClick={payAll}>
                                            Lunasi semua
                                        </Button>
                                    </div>
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead className="w-8" />
                                                <TableHead>Faktur</TableHead>
                                                <TableHead>Jatuh tempo</TableHead>
                                                <TableHead className="text-right">Sisa tagihan</TableHead>
                                                <TableHead className="w-40 text-right">Dibayar</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {invoices.map((i) => {
                                                const v = form.data.amounts[i.id] ?? '';
                                                const overdue = i.due_date && i.due_date < today();
                                                return (
                                                    <TableRow key={i.id}>
                                                        <TableCell>
                                                            <Checkbox
                                                                checked={num(v) > 0}
                                                                onCheckedChange={(c) => setAmount(i.id, c ? String(num(i.balance_due)) : '')}
                                                                aria-label={`Bayar ${i.number}`}
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            <div className="font-mono text-xs font-medium">{i.number}</div>
                                                            <div className="text-muted-foreground text-xs">
                                                                {date(i.date, 'short')}
                                                                {i.ref && ` · ${i.ref}`}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className={cn('text-xs', overdue && 'text-destructive font-medium')}>
                                                            {i.due_date ? date(i.due_date, 'short') : '—'}
                                                        </TableCell>
                                                        <TableCell className="tabular text-right">{rupiah(i.balance_due)}</TableCell>
                                                        <TableCell>
                                                            <MoneyInput value={v} onChange={(x) => setAmount(i.id, x)} />
                                                            {num(v) > num(i.balance_due) && (
                                                                <div className="text-destructive mt-1 text-xs">Melebihi sisa tagihan</div>
                                                            )}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                </>
                            )}
                        </div>
                    )}

                    <div className="grid gap-4 border-t p-4">
                        <Field label="Catatan" error={form.errors.notes}>
                            <Input className="h-9" value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                        <ProofPicker
                            value={form.data.proof_ids}
                            onChange={(ids) => form.setData('proof_ids', ids)}
                            required={needProof}
                            error={form.errors.proof_ids}
                            label="Bukti (bukti transfer / kuitansi)"
                            onUse={(p) => form.setData((x) => ({ ...x, reference: x.reference || p.reference || '' }))}
                        />
                        {err && <p className="text-destructive text-sm">{err}</p>}
                    </div>
                    <div className="bg-background sticky bottom-0 flex items-center justify-between gap-2 border-t p-4">
                        <div className="text-sm">
                            Total <b className="tabular text-base">{rupiah(total)}</b>
                        </div>
                        <div className="flex gap-2">
                            <Button variant="outline" onClick={() => setOpen(false)}>
                                Batal
                            </Button>
                            <Button disabled={form.processing || total <= 0} onClick={submit}>
                                {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                            </Button>
                        </div>
                    </div>
                </SheetContent>
            </Sheet>
        </AppLayout>
    );
}
