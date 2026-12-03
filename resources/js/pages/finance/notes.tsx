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
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { getJson } from '@/lib/http';
import { type Option, type Paginated } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { FileMinus, LoaderCircle, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Row {
    id: number;
    number: string;
    date: string;
    party: string | null;
    amount: string;
    reason: string;
    account: string | null;
    status: 'posted' | 'void';
    void_reason: string | null;
    creator: string | null;
    invoice: { number: string; url: string } | null;
}
interface Props {
    rows: Paginated<Row>;
    filters: { party_type: 'customer' | 'supplier'; status: string; q: string };
    options: { parties: Option[]; accounts: (Option & { default: boolean })[] };
    preset: { invoice?: string; party?: string };
    proof_required: boolean;
    can: { manage: boolean };
}
type Invoice = { id: number; number: string; date: string; balance_due: string };

export default function Notes({ rows, filters, options, preset, proof_required, can }: Props) {
    const [f, setF] = useFilters(filters);
    const idem = useIdempotency();
    const isCust = f.party_type === 'customer';
    const defaultAccount = options.accounts.find((a) => a.default)?.value ?? '';
    const [creating, setCreating] = useState(Boolean(preset.party && preset.invoice && can.manage));
    const [voiding, setVoiding] = useState<Row | null>(null);
    const [invoices, setInvoices] = useState<Invoice[] | null>(null);
    const form = useForm({
        party_type: f.party_type as string,
        party: preset.party ?? '',
        invoice_id: preset.invoice ?? '',
        date: new Date().toISOString().slice(0, 10),
        amount: '',
        account_id: defaultAccount,
        reason: '',
        proof_ids: [] as number[],
    });
    const voidForm = useForm({ reason: '' });
    useEffect(() => {
        setInvoices(null);
        if (!creating || !form.data.party) return;
        getJson<Invoice[]>(`/finance/giros/invoices?direction=${isCust ? 'in' : 'out'}&party=${form.data.party}`).then(setInvoices);
    }, [form.data.party, creating, isCust]);
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setCreating(false), setVoiding(null)) };
    const picked = invoices?.find((i) => String(i.id) === form.data.invoice_id);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: 'Nota potong', href: '/finance/notes' },
            ]}
        >
            <Head title="Nota potong" />
            <PageHeader
                icon={FileMinus}
                title="Nota potong (kredit/debit)"
                description="Kurangi tagihan tanpa barang kembali: potongan harga, klaim rusak, kekurangan kirim, atau selisih harga. Untuk barang yang dikembalikan, pakai retur."
                actions={
                    can.manage && (
                        <Button
                            onClick={() => {
                                form.reset();
                                form.setData((x) => ({ ...x, party_type: f.party_type, account_id: defaultAccount }));
                                setCreating(true);
                            }}
                        >
                            <Plus /> {isCust ? 'Nota kredit pelanggan' : 'Nota debit supplier'}
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center">
                    <Tabs value={f.party_type} onValueChange={(v) => setF({ party_type: v as 'customer' | 'supplier' })}>
                        <TabsList>
                            <TabsTrigger value="customer">Nota kredit (pelanggan)</TabsTrigger>
                            <TabsTrigger value="supplier">Nota debit (supplier)</TabsTrigger>
                        </TabsList>
                    </Tabs>
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Nomor, nama, alasan…" />
                    <SelectInput
                        className="sm:w-40"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={[
                            { value: 'posted', label: 'Berlaku' },
                            { value: 'void', label: 'Dibatalkan' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={FileMinus} title="Belum ada nota potong" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>{isCust ? 'Pelanggan' : 'Supplier'}</TableHead>
                                <TableHead>Faktur</TableHead>
                                <TableHead>Alasan</TableHead>
                                <TableHead className="text-right">Nominal</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell className="font-mono text-xs font-medium">{r.number}</TableCell>
                                    <TableCell>{date(r.date, 'short')}</TableCell>
                                    <TableCell>{r.party}</TableCell>
                                    <TableCell>
                                        {r.invoice && (
                                            <Link href={r.invoice.url} className="text-primary font-mono text-xs hover:underline">
                                                {r.invoice.number}
                                            </Link>
                                        )}
                                    </TableCell>
                                    <TableCell className="max-w-64">
                                        <div className="truncate">{r.reason}</div>
                                        <div className="text-muted-foreground truncate text-xs">{r.account}</div>
                                    </TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.amount)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={r.status} label={r.status === 'posted' ? 'Berlaku' : 'Dibatalkan'} />
                                        {r.void_reason && <div className="text-muted-foreground text-xs">{r.void_reason}</div>}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {can.manage && r.status === 'posted' && (
                                            <Button size="sm" variant="ghost" className="h-7" onClick={() => (voidForm.reset(), setVoiding(r))}>
                                                Batal
                                            </Button>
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
                        <SheetTitle>{isCust ? 'Nota kredit untuk pelanggan' : 'Nota debit dari supplier'}</SheetTitle>
                        <SheetDescription>
                            {isCust
                                ? 'Piutang pelanggan berkurang; dicatat sebagai diskon penjualan.'
                                : 'Hutang ke supplier berkurang; dicatat sebagai potongan pembelian.'}
                        </SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 p-4">
                        <Field label={isCust ? 'Pelanggan' : 'Supplier'} required>
                            <SelectInput
                                value={form.data.party}
                                onChange={(v) => form.setData((x) => ({ ...x, party: v, invoice_id: '' }))}
                                options={options.parties}
                                placeholder={isCust ? 'Pilih pelanggan' : 'Pilih supplier'}
                            />
                        </Field>
                        <Field label="Faktur" required error={form.errors.invoice_id}>
                            <SelectInput
                                value={form.data.invoice_id}
                                onChange={(v) => form.setData('invoice_id', v)}
                                options={(invoices ?? []).map((i) => ({ value: String(i.id), label: `${i.number} · sisa ${rupiah(i.balance_due)}` }))}
                                placeholder={
                                    !form.data.party
                                        ? 'Pilih pihak dulu'
                                        : invoices === null
                                          ? 'Memuat…'
                                          : invoices.length
                                            ? 'Pilih faktur'
                                            : 'Tidak ada faktur terbuka'
                                }
                                disabled={!invoices?.length}
                            />
                        </Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Nominal potongan" required error={form.errors.amount}>
                                <MoneyInput value={form.data.amount} onChange={(v) => form.setData('amount', v)} />
                            </Field>
                            <Field label="Tanggal" required error={form.errors.date}>
                                <Input type="date" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                            </Field>
                        </div>
                        {picked && Number(form.data.amount) > Number(picked.balance_due) && (
                            <p className="text-destructive text-xs">Melebihi sisa tagihan {rupiah(picked.balance_due)}.</p>
                        )}
                        <Field label="Dicatat ke akun" help="Default sudah sesuai untuk kebanyakan kasus" error={form.errors.account_id}>
                            <SelectInput value={form.data.account_id} onChange={(v) => form.setData('account_id', v)} options={options.accounts} />
                        </Field>
                        <Field label="Alasan" required error={form.errors.reason}>
                            <Textarea
                                value={form.data.reason}
                                onChange={(e) => form.setData('reason', e.target.value)}
                                placeholder={isCust ? 'Potongan harga karena kemasan penyok' : 'Klaim 2 karton rusak saat kirim'}
                            />
                        </Field>
                        <ProofPicker
                            value={form.data.proof_ids}
                            onChange={(ids) => form.setData('proof_ids', ids)}
                            required={proof_required}
                            error={form.errors.proof_ids}
                            label="Bukti (nota potong / surat klaim / chat persetujuan)"
                            onUse={(p) => form.setData((x) => ({ ...x, amount: x.amount || (p.total ? String(Math.round(Number(p.total))) : '') }))}
                        />
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setCreating(false)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={() => form.post('/finance/notes', opts)}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
            <ConfirmDialog
                open={!!voiding}
                onOpenChange={(v) => !v && setVoiding(null)}
                title={`Batalkan ${voiding?.number}?`}
                description="Jurnal dibalik dan sisa tagihan faktur dikembalikan."
                destructive
                confirmLabel="Batalkan nota"
                processing={voidForm.processing}
                onConfirm={() => voidForm.post(`/finance/notes/${voiding!.id}/void`, opts)}
            >
                <Field label="Alasan" required error={voidForm.errors.reason}>
                    <Input value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
