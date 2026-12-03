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
import { Head, Link, useForm } from '@inertiajs/react';
import { BellRing, LoaderCircle, Plus, ScrollText } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Row {
    id: number;
    number: string;
    instrument: string;
    giro_number: string;
    bank_name: string | null;
    party: string | null;
    date: string;
    due_date: string;
    amount: string;
    status: 'pending' | 'cleared' | 'bounced' | 'void';
    status_label: string;
    settled_date: string | null;
    status_reason: string | null;
    cash_account: string | null;
    cash_account_id: string;
    invoice: { number: string; url: string } | null;
    due: boolean;
}
interface Props {
    rows: Paginated<Row>;
    filters: { direction: 'in' | 'out'; status: string; q: string };
    summary: Record<'in' | 'out', { pending: string; count: number; due: number }>;
    options: { customers: Option[]; suppliers: Option[]; cash_accounts: Option[]; statuses: Option[]; instruments: Option[] };
    proof_required: boolean;
    can: { manage: boolean };
}
type Invoice = { id: number; number: string; date: string; due_date: string | null; balance_due: string };
const tone: Record<Row['status'], string> = { pending: 'submitted', cleared: 'posted', bounced: 'rejected', void: 'void' };

export default function Giros({ rows, filters, summary, options, proof_required, can }: Props) {
    const [f, setF] = useFilters(filters);
    const idem = useIdempotency();
    const isIn = f.direction === 'in';
    const today = new Date().toISOString().slice(0, 10);
    const [creating, setCreating] = useState(false);
    const [acting, setActing] = useState<{ row: Row; action: 'clear' | 'bounce' | 'void' } | null>(null);
    const [invoices, setInvoices] = useState<Invoice[] | null>(null);
    const form = useForm({
        direction: f.direction as string,
        instrument: 'giro',
        customer_id: '',
        supplier_id: '',
        invoice_id: '',
        giro_number: '',
        bank_name: '',
        date: today,
        due_date: today,
        amount: '',
        cash_account_id: '',
        notes: '',
        proof_ids: [] as number[],
    });
    const act = useForm({ cash_account_id: '', date: today, reason: '' });
    const party = isIn ? form.data.customer_id : form.data.supplier_id;
    useEffect(() => {
        setInvoices(null);
        if (!creating || !party) return;
        getJson<Invoice[]>(`/finance/giros/invoices?direction=${f.direction}&party=${party}`).then(setInvoices);
    }, [party, creating, f.direction]);
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setCreating(false), setActing(null)) };
    const picked = invoices?.find((i) => String(i.id) === form.data.invoice_id);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: 'Cek & giro', href: '/finance/giros' },
            ]}
        >
            <Head title="Cek & giro" />
            <PageHeader
                icon={ScrollText}
                title="Cek & giro"
                description="Giro mundur dari pelanggan / ke supplier. Tagihan faktur langsung berkurang; saldo bank baru bergerak saat giro cair."
                actions={
                    can.manage && (
                        <Button
                            onClick={() => {
                                form.reset();
                                form.setData('direction', f.direction);
                                setCreating(true);
                            }}
                        >
                            <Plus /> {isIn ? 'Terima giro' : 'Berikan giro'}
                        </Button>
                    )
                }
            />
            <div className="grid gap-3 sm:grid-cols-2">
                {(['in', 'out'] as const).map((d) => (
                    <div key={d} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">{d === 'in' ? 'Giro masuk belum cair' : 'Giro keluar belum cair'}</div>
                        <div className="tabular mt-1 text-xl font-semibold">{rupiah(summary[d].pending)}</div>
                        <div className="text-muted-foreground text-xs">
                            {summary[d].count} lembar
                            {summary[d].due > 0 && (
                                <span className="text-warning ml-2 inline-flex items-center gap-1 font-medium">
                                    <BellRing className="size-3" /> {summary[d].due} jatuh tempo ≤ 3 hari
                                </span>
                            )}
                        </div>
                    </div>
                ))}
            </div>
            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center">
                    <Tabs value={f.direction} onValueChange={(v) => setF({ direction: v as 'in' | 'out' })}>
                        <TabsList>
                            <TabsTrigger value="in">Dari pelanggan</TabsTrigger>
                            <TabsTrigger value="out">Ke supplier</TabsTrigger>
                        </TabsList>
                    </Tabs>
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. giro, nomor, nama…" />
                    <SelectInput
                        className="sm:w-48"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={options.statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState icon={ScrollText} title={f.status === 'pending' ? 'Tidak ada giro yang menunggu cair' : 'Belum ada giro'} />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. giro</TableHead>
                                <TableHead>{isIn ? 'Pelanggan' : 'Supplier'}</TableHead>
                                <TableHead>Faktur</TableHead>
                                <TableHead>Jatuh tempo</TableHead>
                                <TableHead className="text-right">Nominal</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell>
                                        <div className="font-medium">{r.giro_number}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {r.instrument}
                                            {r.bank_name ? ` · ${r.bank_name}` : ''} · <span className="font-mono">{r.number}</span>
                                        </div>
                                    </TableCell>
                                    <TableCell>{r.party}</TableCell>
                                    <TableCell>
                                        {r.invoice ? (
                                            <Link href={r.invoice.url} className="text-primary font-mono text-xs hover:underline">
                                                {r.invoice.number}
                                            </Link>
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell className={r.due ? 'text-warning font-medium' : ''}>
                                        {date(r.due_date, 'short')}
                                        <div className="text-muted-foreground text-xs font-normal">diterima {date(r.date, 'short')}</div>
                                    </TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.amount)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={tone[r.status]} label={r.status_label} />
                                        {r.settled_date && (
                                            <div className="text-muted-foreground mt-0.5 text-xs">
                                                {date(r.settled_date, 'short')}
                                                {r.cash_account ? ` · ${r.cash_account}` : ''}
                                                {r.status_reason ? ` · ${r.status_reason}` : ''}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        {can.manage && r.status === 'pending' && (
                                            <>
                                                <Button
                                                    size="sm"
                                                    className="h-7"
                                                    onClick={() => {
                                                        act.setData({ cash_account_id: r.cash_account_id, date: today, reason: '' });
                                                        setActing({ row: r, action: 'clear' });
                                                    }}
                                                >
                                                    Cairkan
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7"
                                                    onClick={() => (
                                                        act.setData({ cash_account_id: '', date: today, reason: '' }),
                                                        setActing({ row: r, action: 'bounce' })
                                                    )}
                                                >
                                                    Ditolak
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-7"
                                                    onClick={() => (
                                                        act.setData({ cash_account_id: '', date: today, reason: '' }),
                                                        setActing({ row: r, action: 'void' })
                                                    )}
                                                >
                                                    Batal
                                                </Button>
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
                        <SheetTitle>{isIn ? 'Terima cek/giro dari pelanggan' : 'Berikan cek/giro ke supplier'}</SheetTitle>
                        <SheetDescription>Sisa tagihan faktur langsung berkurang. Tandai "Cairkan" saat dana masuk/keluar rekening.</SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 p-4">
                        {isIn ? (
                            <Field label="Pelanggan" required error={form.errors.customer_id}>
                                <SelectInput
                                    value={form.data.customer_id}
                                    onChange={(v) => form.setData((x) => ({ ...x, customer_id: v, invoice_id: '' }))}
                                    options={options.customers}
                                    placeholder="Pilih pelanggan"
                                />
                            </Field>
                        ) : (
                            <Field label="Supplier" required error={form.errors.supplier_id}>
                                <SelectInput
                                    value={form.data.supplier_id}
                                    onChange={(v) => form.setData((x) => ({ ...x, supplier_id: v, invoice_id: '' }))}
                                    options={options.suppliers}
                                    placeholder="Pilih supplier"
                                />
                            </Field>
                        )}
                        <Field label="Untuk faktur" required error={form.errors.invoice_id}>
                            <SelectInput
                                value={form.data.invoice_id}
                                onChange={(v) => {
                                    const inv = invoices?.find((i) => String(i.id) === v);
                                    form.setData((x) => ({ ...x, invoice_id: v, amount: x.amount || (inv ? String(Number(inv.balance_due)) : '') }));
                                }}
                                options={(invoices ?? []).map((i) => ({ value: String(i.id), label: `${i.number} · sisa ${rupiah(i.balance_due)}` }))}
                                placeholder={
                                    !party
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
                            <Field label="Jenis">
                                <SelectInput
                                    value={form.data.instrument}
                                    onChange={(v) => form.setData('instrument', v)}
                                    options={options.instruments}
                                />
                            </Field>
                            <Field label="No. cek/giro" required error={form.errors.giro_number}>
                                <Input value={form.data.giro_number} onChange={(e) => form.setData('giro_number', e.target.value)} />
                            </Field>
                            <Field label="Bank penerbit">
                                <Input value={form.data.bank_name} onChange={(e) => form.setData('bank_name', e.target.value)} placeholder="BCA" />
                            </Field>
                            <Field label="Nominal" required error={form.errors.amount}>
                                <MoneyInput value={form.data.amount} onChange={(v) => form.setData('amount', v)} />
                            </Field>
                            <Field label={isIn ? 'Tanggal terima' : 'Tanggal diberikan'} required error={form.errors.date}>
                                <Input type="date" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                            </Field>
                            <Field label="Jatuh tempo" required error={form.errors.due_date}>
                                <Input type="date" value={form.data.due_date} onChange={(e) => form.setData('due_date', e.target.value)} />
                            </Field>
                        </div>
                        {picked && Number(form.data.amount) > Number(picked.balance_due) && (
                            <p className="text-destructive text-xs">Nominal melebihi sisa tagihan {rupiah(picked.balance_due)}.</p>
                        )}
                        <Field label={isIn ? 'Rencana disetor ke' : 'Ditarik dari rekening'} help="Bisa diubah saat dicairkan">
                            <SelectInput
                                value={form.data.cash_account_id}
                                onChange={(v) => form.setData('cash_account_id', v)}
                                options={options.cash_accounts}
                                allowEmpty
                            />
                        </Field>
                        <Field label="Catatan">
                            <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                        <ProofPicker
                            value={form.data.proof_ids}
                            onChange={(ids) => form.setData('proof_ids', ids)}
                            required={proof_required}
                            error={form.errors.proof_ids}
                            label="Bukti (foto lembar cek/giro)"
                            onUse={(p) => form.setData((x) => ({ ...x, amount: x.amount || (p.total ? String(Math.round(Number(p.total))) : '') }))}
                        />
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setCreating(false)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={() => form.post('/finance/giros', opts)}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>

            <ConfirmDialog
                open={!!acting}
                onOpenChange={(v) => !v && setActing(null)}
                title={
                    acting?.action === 'clear'
                        ? `Cairkan giro ${acting.row.giro_number}?`
                        : acting?.action === 'bounce'
                          ? 'Giro ditolak bank?'
                          : 'Batalkan giro (salah input)?'
                }
                description={
                    acting?.action === 'clear'
                        ? `${rupiah(acting.row.amount)} ${isIn ? 'masuk ke' : 'keluar dari'} rekening yang dipilih.`
                        : acting?.action === 'bounce'
                          ? `Tagihan ${acting.row.invoice?.number ?? ''} dibuka kembali sebesar ${rupiah(acting.row.amount)}.`
                          : 'Jurnal giro dibalik dan tagihan faktur kembali seperti semula.'
                }
                confirmLabel={acting?.action === 'clear' ? 'Cairkan' : acting?.action === 'bounce' ? 'Tandai ditolak' : 'Batalkan giro'}
                destructive={acting?.action !== 'clear'}
                processing={act.processing}
                onConfirm={() => act.post(`/finance/giros/${acting!.row.id}/${acting!.action}`, opts)}
            >
                <div className="grid gap-3">
                    {acting?.action === 'clear' && (
                        <Field label="Rekening" required error={act.errors.cash_account_id}>
                            <SelectInput
                                value={act.data.cash_account_id}
                                onChange={(v) => act.setData('cash_account_id', v)}
                                options={options.cash_accounts}
                            />
                        </Field>
                    )}
                    {acting?.action !== 'void' && (
                        <Field label="Tanggal" required error={act.errors.date}>
                            <Input type="date" value={act.data.date} onChange={(e) => act.setData('date', e.target.value)} />
                        </Field>
                    )}
                    {acting?.action !== 'clear' && (
                        <Field label="Alasan" required error={act.errors.reason}>
                            <Input
                                value={act.data.reason}
                                onChange={(e) => act.setData('reason', e.target.value)}
                                placeholder={acting?.action === 'bounce' ? 'Saldo tidak cukup' : ''}
                            />
                        </Field>
                    )}
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
