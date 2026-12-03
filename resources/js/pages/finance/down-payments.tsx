import { DocStatus, useIdempotency } from '@/components/app/inventory';
import {
    ConfirmDialog,
    EmptyState,
    Field,
    MoneyInput,
    PageHeader,
    Pagination,
    Panel,
    SearchInput,
    SelectInput,
    useFilters,
} from '@/components/app/page';
import { ProofPicker } from '@/components/app/proof';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { getJson } from '@/lib/http';
import { type Option, type Paginated } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { HandCoins, LoaderCircle, Plus } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    number: string;
    date: string;
    party: string;
    amount: string;
    applied: string;
    remaining: string;
    cash_account: string;
    reference: string | null;
    status: 'open' | 'used' | 'void';
    status_label: string;
    applications: { number: string; amount: string; date: string }[];
}
interface Props {
    rows: Paginated<Row>;
    filters: { party_type: 'customer' | 'supplier'; status: string; q: string };
    summary: { customer: string; supplier: string };
    options: { customers: Option[]; suppliers: Option[]; cash_accounts: Option[] };
    proof_required: boolean;
    can: { manage: boolean };
}
type Invoice = { id: number; number: string; date: string; balance_due: string };

export default function DownPayments({ rows, filters, summary, options, proof_required, can }: Props) {
    const [f, setF] = useFilters(filters);
    const idem = useIdempotency();
    const isCust = f.party_type === 'customer';
    const [creating, setCreating] = useState(false);
    const [applying, setApplying] = useState<Row | null>(null);
    const [voiding, setVoiding] = useState<Row | null>(null);
    const [invoices, setInvoices] = useState<Invoice[] | null>(null);
    const form = useForm({
        party_type: f.party_type,
        customer_id: '',
        supplier_id: '',
        date: new Date().toISOString().slice(0, 10),
        amount: '',
        cash_account_id: options.cash_accounts[0]?.value ?? '',
        reference: '',
        notes: '',
        proof_ids: [] as number[],
    });
    const apply = useForm({ invoice_id: '', amount: '' });
    const voidForm = useForm({ reason: '' });
    const opts = {
        preserveScroll: true,
        headers: idem.headers(),
        onSuccess: () => (idem.renew(), setCreating(false), setApplying(null), setVoiding(null)),
    };
    const openApply = (r: Row) => {
        setApplying(r);
        setInvoices(null);
        apply.setData({ invoice_id: '', amount: '' });
        getJson<Invoice[]>(`/finance/down-payments/${r.id}/invoices`).then(setInvoices);
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: 'Uang muka', href: '/finance/down-payments' },
            ]}
        >
            <Head title="Uang muka" />
            <PageHeader
                icon={HandCoins}
                title="Uang muka (DP)"
                description="DP pelanggan dicatat sebagai kewajiban, DP ke supplier sebagai aset — bukan pendapatan/biaya. Pakai untuk melunasi faktur saat transaksinya terjadi."
                actions={
                    can.manage && (
                        <Button
                            onClick={() => {
                                form.reset();
                                form.setData('party_type', f.party_type);
                                setCreating(true);
                            }}
                        >
                            <Plus /> Catat uang muka {isCust ? 'pelanggan' : 'supplier'}
                        </Button>
                    )
                }
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">Sisa DP pelanggan (belum dipakai)</div>
                    <div className="tabular mt-1 text-xl font-semibold">{rupiah(summary.customer)}</div>
                </div>
                <div className="bg-card rounded-xl border p-4">
                    <div className="text-muted-foreground text-sm">Sisa DP ke supplier (belum dipakai)</div>
                    <div className="tabular mt-1 text-xl font-semibold">{rupiah(summary.supplier)}</div>
                </div>
            </div>
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center">
                    <Tabs value={f.party_type} onValueChange={(v) => setF({ party_type: v as 'customer' | 'supplier' })}>
                        <TabsList>
                            <TabsTrigger value="customer">Dari pelanggan</TabsTrigger>
                            <TabsTrigger value="supplier">Ke supplier</TabsTrigger>
                        </TabsList>
                    </Tabs>
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Nomor atau nama…" />
                    <SelectInput
                        className="sm:w-44"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={[
                            { value: 'open', label: 'Tersedia' },
                            { value: 'used', label: 'Terpakai habis' },
                            { value: 'void', label: 'Dibatalkan' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={HandCoins} title="Belum ada uang muka" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>{isCust ? 'Pelanggan' : 'Supplier'}</TableHead>
                                <TableHead className="text-right">Jumlah</TableHead>
                                <TableHead className="text-right">Sisa</TableHead>
                                <TableHead>Dipakai untuk</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell className="font-mono text-xs font-medium">{r.number}</TableCell>
                                    <TableCell>{date(r.date, 'short')}</TableCell>
                                    <TableCell>
                                        {r.party}
                                        <div className="text-muted-foreground text-xs">{r.cash_account}</div>
                                    </TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.amount)}</TableCell>
                                    <TableCell className="tabular text-right font-medium">{rupiah(r.remaining)}</TableCell>
                                    <TableCell className="text-xs">
                                        {r.applications.map((a) => `${a.number} (${rupiah(a.amount)})`).join(', ') || '—'}
                                    </TableCell>
                                    <TableCell>
                                        <DocStatus
                                            status={r.status === 'open' ? 'submitted' : r.status === 'used' ? 'posted' : 'void'}
                                            label={r.status_label}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        {can.manage && r.status === 'open' && (
                                            <>
                                                <Button size="sm" variant="outline" className="h-7" onClick={() => openApply(r)}>
                                                    Pakai
                                                </Button>
                                                {Number(r.applied) === 0 && (
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        className="h-7"
                                                        onClick={() => (voidForm.reset(), setVoiding(r))}
                                                    >
                                                        Batal
                                                    </Button>
                                                )}
                                            </>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>

            <Sheet open={creating} onOpenChange={setCreating}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                    <SheetHeader className="border-b">
                        <SheetTitle>Uang muka {isCust ? 'dari pelanggan' : 'ke supplier'}</SheetTitle>
                        <SheetDescription>
                            {isCust
                                ? 'Uang masuk ke kas/bank, dicatat sebagai titipan pelanggan.'
                                : 'Uang keluar dari kas/bank, dicatat sebagai uang muka pembelian.'}
                        </SheetDescription>
                    </SheetHeader>
                    <div className="grid grid-cols-1 gap-4 p-4">
                        {isCust ? (
                            <Field label="Pelanggan" required error={form.errors.customer_id}>
                                <SelectInput
                                    value={form.data.customer_id}
                                    onChange={(v) => form.setData('customer_id', v)}
                                    options={options.customers}
                                    placeholder="Pilih pelanggan"
                                />
                            </Field>
                        ) : (
                            <Field label="Supplier" required error={form.errors.supplier_id}>
                                <SelectInput
                                    value={form.data.supplier_id}
                                    onChange={(v) => form.setData('supplier_id', v)}
                                    options={options.suppliers}
                                    placeholder="Pilih supplier"
                                />
                            </Field>
                        )}
                        <Field label="Jumlah" required error={form.errors.amount}>
                            <MoneyInput value={form.data.amount} onChange={(v) => form.setData('amount', v)} />
                        </Field>
                        <Field label={isCust ? 'Masuk ke' : 'Dibayar dari'} required error={form.errors.cash_account_id}>
                            <SelectInput
                                value={form.data.cash_account_id}
                                onChange={(v) => form.setData('cash_account_id', v)}
                                options={options.cash_accounts}
                            />
                        </Field>
                        <Field label="Tanggal" required>
                            <Input type="date" className="h-9" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                        </Field>
                        <Field label="No. referensi">
                            <Input className="h-9" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                        </Field>
                        <Field label="Catatan">
                            <Input className="h-9" value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                        <ProofPicker
                            value={form.data.proof_ids}
                            onChange={(ids) => form.setData('proof_ids', ids)}
                            required={proof_required}
                            error={form.errors.proof_ids}
                            label="Bukti (kuitansi / bukti transfer)"
                            onUse={(p) =>
                                form.setData((x) => ({
                                    ...x,
                                    amount: x.amount || (p.total ? String(Math.round(Number(p.total))) : ''),
                                    reference: x.reference || p.reference || '',
                                }))
                            }
                        />
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setCreating(false)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={() => form.post('/finance/down-payments', opts)}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>

            <ConfirmDialog
                open={!!applying}
                onOpenChange={(v) => !v && setApplying(null)}
                title={`Pakai ${applying?.number ?? ''}`}
                description={applying ? `Sisa uang muka ${rupiah(applying.remaining)}. Pilih faktur ${applying.party} yang belum lunas.` : undefined}
                confirmLabel="Pakai untuk faktur"
                processing={apply.processing}
                onConfirm={() => applying && apply.post(`/finance/down-payments/${applying.id}/apply`, opts)}
            >
                {invoices === null ? (
                    <LoaderCircle className="text-muted-foreground mx-auto size-5 animate-spin" />
                ) : invoices.length === 0 ? (
                    <p className="text-muted-foreground text-sm">Tidak ada faktur yang belum lunas untuk pihak ini.</p>
                ) : (
                    <div className="grid gap-3">
                        <Field label="Faktur" required error={apply.errors.invoice_id}>
                            <SelectInput
                                value={apply.data.invoice_id}
                                onChange={(v) => {
                                    const inv = invoices.find((x) => String(x.id) === v);
                                    apply.setData({
                                        invoice_id: v,
                                        amount: String(Math.min(Number(inv?.balance_due ?? 0), Number(applying?.remaining ?? 0))),
                                    });
                                }}
                                options={invoices.map((i) => ({
                                    value: String(i.id),
                                    label: `${i.number} · ${date(i.date, 'short')} · sisa ${rupiah(i.balance_due)}`,
                                }))}
                                placeholder="Pilih faktur"
                            />
                        </Field>
                        <Field label="Jumlah dipakai" required error={apply.errors.amount}>
                            <MoneyInput value={apply.data.amount} onChange={(v) => apply.setData('amount', v)} />
                        </Field>
                    </div>
                )}
            </ConfirmDialog>
            <ConfirmDialog
                open={!!voiding}
                onOpenChange={(v) => !v && setVoiding(null)}
                title="Batalkan uang muka?"
                description="Kas/bank dikembalikan dan jurnal dibalik."
                destructive
                confirmLabel="Batalkan"
                processing={voidForm.processing}
                onConfirm={() => voiding && voidForm.post(`/finance/down-payments/${voiding.id}/void`, opts)}
            >
                <Field label="Alasan" required error={voidForm.errors.reason}>
                    <Input value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
