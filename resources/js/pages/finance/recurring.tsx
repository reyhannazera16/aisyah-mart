import { DocStatus, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, EmptyState, Field, MoneyInput, PageHeader, Panel, SelectInput, StatusBadge, SwitchField } from '@/components/app/page';
import { emptyTagging, TaggingFields, taggingFrom, type TaggingOptions } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { CalendarClock, LoaderCircle, Pause, Pencil, Play, Plus, Repeat, Trash2, TriangleAlert, X, Zap } from 'lucide-react';
import { useState } from 'react';

type JournalLine = {
    account_id: string;
    debit: string;
    credit: string;
    memo: string;
};
interface Template {
    type?: string;
    cash_account_id?: number;
    to_cash_account_id?: number | null;
    expense_category_id?: number | null;
    account_id?: number | null;
    amount?: string;
    description?: string | null;
    reference?: string | null;
    lines?: { account_id: number; debit: string; credit: string; memo: string | null }[];
    project_id?: number | null;
    department_id?: number | null;
    tags?: string[] | null;
}
interface Row {
    id: number;
    name: string;
    kind: 'voucher' | 'journal';
    kind_label: string;
    type_label: string;
    account: string | null;
    amount: string;
    frequency: string;
    interval: number;
    schedule: string;
    start_date: string;
    end_date: string | null;
    max_runs: number | null;
    next_run: string;
    run_count: number;
    is_active: boolean;
    last_error: string | null;
    template: Template;
    upcoming: string[];
    creator: string | null;
    runs: { id: number; date: string; status: 'success' | 'failed'; number: string | null; url: string | null; message: string | null; at: string }[];
}
interface Props {
    rows: Row[];
    options: {
        frequencies: Option[];
        voucher_types: Option[];
        cash_accounts: Option[];
        categories: Option[];
        income_accounts: Option[];
        accounts: Option[];
        tagging: TaggingOptions;
    };
    can: { voucher: boolean; journal: boolean };
}

const blankLine = (): JournalLine => ({ account_id: '', debit: '', credit: '', memo: '' });

export default function Recurring({ rows, options, can }: Props) {
    const idem = useIdempotency();
    const [editing, setEditing] = useState<Row | null>(null);
    const [open, setOpen] = useState(false);
    const [removing, setRemoving] = useState<Row | null>(null);
    const today = new Date().toISOString().slice(0, 10);
    const form = useForm({
        name: '',
        kind: can.voucher ? 'voucher' : 'journal',
        frequency: 'monthly',
        interval: '1',
        start_date: today,
        end_date: '',
        max_runs: '',
        is_active: true as boolean,
        type: 'expense',
        cash_account_id: options.cash_accounts[0]?.value ?? '',
        to_cash_account_id: '',
        expense_category_id: '',
        account_id: '',
        amount: '',
        description: '',
        reference: '',
        lines: [blankLine(), blankLine()],
        ...emptyTagging,
    });
    const d = form.data;
    const err = form.errors as Record<string, string>;
    const tErr = (k: string) => err[`template.${k}`];
    const debit = d.lines.reduce((s, l) => s + Number(l.debit || 0), 0);
    const credit = d.lines.reduce((s, l) => s + Number(l.credit || 0), 0);

    const openNew = (kind: 'voucher' | 'journal') => {
        setEditing(null);
        form.reset();
        form.clearErrors();
        form.setData((x) => ({ ...x, kind }));
        setOpen(true);
    };
    const openEdit = (r: Row) => {
        const t = r.template;
        setEditing(r);
        form.clearErrors();
        form.setData({
            name: r.name,
            kind: r.kind,
            frequency: r.frequency,
            interval: String(r.interval),
            start_date: r.start_date.slice(0, 10),
            end_date: r.end_date?.slice(0, 10) ?? '',
            max_runs: r.max_runs ? String(r.max_runs) : '',
            is_active: r.is_active,
            type: t.type ?? 'expense',
            cash_account_id: t.cash_account_id ? String(t.cash_account_id) : '',
            to_cash_account_id: t.to_cash_account_id ? String(t.to_cash_account_id) : '',
            expense_category_id: t.expense_category_id ? String(t.expense_category_id) : '',
            account_id: t.account_id ? String(t.account_id) : '',
            amount: t.amount ? String(Number(t.amount)) : '',
            description: t.description ?? '',
            reference: t.reference ?? '',
            lines: t.lines?.length
                ? t.lines.map((l) => ({
                      account_id: String(l.account_id),
                      debit: Number(l.debit) ? String(Number(l.debit)) : '',
                      credit: Number(l.credit) ? String(Number(l.credit)) : '',
                      memo: l.memo ?? '',
                  }))
                : [blankLine(), blankLine()],
            ...taggingFrom(t),
        });
        setOpen(true);
    };
    const save = () => {
        form.transform((x) => ({
            name: x.name,
            kind: x.kind,
            frequency: x.frequency,
            interval: x.interval,
            start_date: x.start_date,
            end_date: x.end_date || null,
            max_runs: x.max_runs || null,
            is_active: x.is_active,
            template:
                x.kind === 'journal'
                    ? {
                          description: x.description,
                          lines: x.lines.filter((l) => l.account_id),
                          project_id: x.project_id || null,
                          department_id: x.department_id || null,
                          tags: x.tags,
                      }
                    : {
                          type: x.type,
                          cash_account_id: x.cash_account_id,
                          to_cash_account_id: x.type === 'transfer' ? x.to_cash_account_id : null,
                          expense_category_id: x.type === 'expense' ? x.expense_category_id : null,
                          account_id: x.type === 'income' ? x.account_id || null : null,
                          amount: x.amount,
                          description: x.description,
                          reference: x.reference || null,
                          project_id: x.type === 'transfer' ? null : x.project_id || null,
                          department_id: x.type === 'transfer' ? null : x.department_id || null,
                          tags: x.type === 'transfer' ? [] : x.tags,
                      },
        }));
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/finance/recurring/${editing.id}`, opts);
        else form.post('/finance/recurring', opts);
    };
    const canEdit = (r: Row) => (r.kind === 'journal' ? can.journal : can.voucher);
    const run = (r: Row) =>
        router.post(`/finance/recurring/${r.id}/run`, {}, { preserveScroll: true, headers: idem.headers(), onSuccess: () => idem.renew() });

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Kas & Bank', href: '/finance' },
                { title: 'Transaksi berulang', href: '/finance/recurring' },
            ]}
        >
            <Head title="Transaksi berulang" />
            <PageHeader
                icon={Repeat}
                title="Transaksi berulang"
                description="Biaya sewa, gaji, langganan, atau jurnal rutin dibuat otomatis setiap periode (dijalankan sistem tiap hari pukul 01:30)."
                actions={
                    <>
                        {can.journal && (
                            <Button variant="outline" onClick={() => openNew('journal')}>
                                <Plus /> Jurnal berulang
                            </Button>
                        )}
                        {can.voucher && (
                            <Button onClick={() => openNew('voucher')}>
                                <Plus /> Voucher berulang
                            </Button>
                        )}
                    </>
                }
            />
            {rows.length === 0 ? (
                <Panel>
                    <EmptyState
                        icon={CalendarClock}
                        title="Belum ada transaksi berulang"
                        description="Contoh: sewa toko Rp5.000.000 tiap tanggal 1, gaji karyawan tiap tanggal 25, langganan internet bulanan."
                    />
                </Panel>
            ) : (
                <div className="grid gap-4 xl:grid-cols-2">
                    {rows.map((r) => (
                        <Panel
                            key={r.id}
                            title={
                                <span className="flex flex-wrap items-center gap-2">
                                    {r.name} <StatusBadge active={r.is_active} labels={['Aktif', 'Berhenti']} />
                                </span>
                            }
                            description={`${r.type_label}${r.account ? ` · ${r.account}` : ''} · ${r.schedule} · mulai ${date(r.start_date)}${r.end_date ? ` s/d ${date(r.end_date)}` : ''}${r.max_runs ? ` · maks ${r.max_runs}×` : ''}`}
                            actions={
                                canEdit(r) && (
                                    <div className="flex gap-1">
                                        {r.is_active && (
                                            <Button size="sm" variant="outline" onClick={() => run(r)} title="Buat transaksi berikutnya sekarang">
                                                <Zap /> Jalankan
                                            </Button>
                                        )}
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            className="size-8"
                                            aria-label={r.is_active ? 'Hentikan' : 'Aktifkan'}
                                            onClick={() => router.post(`/finance/recurring/${r.id}/toggle`, {}, { preserveScroll: true })}
                                        >
                                            {r.is_active ? <Pause /> : <Play />}
                                        </Button>
                                        <Button size="icon" variant="ghost" className="size-8" aria-label="Ubah" onClick={() => openEdit(r)}>
                                            <Pencil />
                                        </Button>
                                        <Button size="icon" variant="ghost" className="size-8" aria-label="Hapus" onClick={() => setRemoving(r)}>
                                            <Trash2 />
                                        </Button>
                                    </div>
                                )
                            }
                        >
                            <div className="grid gap-3 p-4 text-sm sm:grid-cols-3">
                                <div>
                                    <div className="text-muted-foreground text-xs">Nominal</div>
                                    <div className="tabular font-semibold">{rupiah(r.amount)}</div>
                                </div>
                                <div>
                                    <div className="text-muted-foreground text-xs">Berikutnya</div>
                                    <div className="font-medium">{r.is_active ? date(r.next_run) : '—'}</div>
                                    {r.upcoming.length > 1 && (
                                        <div className="text-muted-foreground text-xs">
                                            lalu{' '}
                                            {r.upcoming
                                                .slice(1)
                                                .map((x) => date(x, 'short'))
                                                .join(', ')}
                                        </div>
                                    )}
                                </div>
                                <div>
                                    <div className="text-muted-foreground text-xs">Sudah dibuat</div>
                                    <div className="font-medium">{r.run_count}×</div>
                                </div>
                            </div>
                            {r.last_error && (
                                <p className="bg-destructive/10 text-destructive mx-4 mb-3 flex items-start gap-2 rounded-md px-3 py-2 text-xs">
                                    <TriangleAlert className="mt-0.5 size-3.5 shrink-0" /> Terakhir gagal: {r.last_error}. Sistem mencoba lagi pada
                                    jadwal berikutnya.
                                </p>
                            )}
                            {r.runs.length > 0 && (
                                <ul className="divide-y border-t text-sm">
                                    {r.runs.map((x) => (
                                        <li key={x.id} className="flex items-center justify-between gap-2 px-4 py-2">
                                            <span className="flex items-center gap-2">
                                                <DocStatus
                                                    status={x.status === 'success' ? 'posted' : 'void'}
                                                    label={x.status === 'success' ? 'Dibuat' : 'Gagal'}
                                                />
                                                {date(x.date)}
                                            </span>
                                            <span className="text-muted-foreground truncate text-xs">
                                                {x.url ? (
                                                    <Link href={x.url} className="text-primary font-mono hover:underline">
                                                        {x.number}
                                                    </Link>
                                                ) : null}
                                                {x.message ? ` ${x.message}` : ''} · {dateTime(x.at)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    ))}
                </div>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-lg">
                    <SheetHeader className="border-b">
                        <SheetTitle>
                            {editing ? 'Ubah' : 'Buat'} {d.kind === 'journal' ? 'jurnal berulang' : 'voucher berulang'}
                        </SheetTitle>
                        <SheetDescription>Transaksi dibuat otomatis pada tanggal jadwal, memakai data di bawah.</SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 p-4">
                        <Field label="Nama jadwal" required error={err.name}>
                            <Input value={d.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="Contoh: Sewa ruko" />
                        </Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Frekuensi" required error={err.frequency}>
                                <SelectInput value={d.frequency} onChange={(v) => form.setData('frequency', v)} options={options.frequencies} />
                            </Field>
                            <Field label="Setiap" help="mis. 3 + Bulanan = tiap 3 bulan" error={err.interval}>
                                <Input type="number" min={1} max={24} value={d.interval} onChange={(e) => form.setData('interval', e.target.value)} />
                            </Field>
                            <Field label="Mulai (jadwal pertama)" required error={err.start_date}>
                                <Input type="date" value={d.start_date} onChange={(e) => form.setData('start_date', e.target.value)} />
                            </Field>
                            <Field label="Berakhir" help="Kosongkan = tanpa batas" error={err.end_date}>
                                <Input type="date" value={d.end_date} onChange={(e) => form.setData('end_date', e.target.value)} />
                            </Field>
                            <Field label="Maksimal berapa kali" help="Opsional, mis. cicilan 12×" error={err.max_runs}>
                                <Input type="number" min={1} value={d.max_runs} onChange={(e) => form.setData('max_runs', e.target.value)} />
                            </Field>
                        </div>

                        {d.kind === 'voucher' ? (
                            <>
                                <Field label="Jenis" required>
                                    <SelectInput value={d.type} onChange={(v) => form.setData('type', v)} options={options.voucher_types} />
                                </Field>
                                {d.type === 'expense' && (
                                    <Field label="Kategori biaya" required error={tErr('expense_category_id')}>
                                        <SelectInput
                                            value={d.expense_category_id}
                                            onChange={(v) => form.setData('expense_category_id', v)}
                                            options={options.categories}
                                        />
                                    </Field>
                                )}
                                {d.type === 'income' && (
                                    <Field label="Akun pendapatan" help="Kosongkan = Pendapatan lain-lain" error={tErr('account_id')}>
                                        <SelectInput
                                            value={d.account_id}
                                            onChange={(v) => form.setData('account_id', v)}
                                            options={options.income_accounts}
                                            allowEmpty
                                        />
                                    </Field>
                                )}
                                <Field
                                    label={d.type === 'transfer' ? 'Dari akun' : d.type === 'expense' ? 'Dibayar dari' : 'Masuk ke'}
                                    required
                                    error={tErr('cash_account_id')}
                                >
                                    <SelectInput
                                        value={d.cash_account_id}
                                        onChange={(v) => form.setData('cash_account_id', v)}
                                        options={options.cash_accounts}
                                    />
                                </Field>
                                {d.type === 'transfer' && (
                                    <Field label="Ke akun" required error={tErr('to_cash_account_id')}>
                                        <SelectInput
                                            value={d.to_cash_account_id}
                                            onChange={(v) => form.setData('to_cash_account_id', v)}
                                            options={options.cash_accounts.filter((o) => o.value !== d.cash_account_id)}
                                        />
                                    </Field>
                                )}
                                <Field label="Nominal" required error={tErr('amount')}>
                                    <MoneyInput value={d.amount} onChange={(v) => form.setData('amount', v)} />
                                </Field>
                                <Field label="Keterangan" required error={tErr('description')}>
                                    <Textarea
                                        value={d.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                        placeholder="Sewa ruko bulanan"
                                    />
                                </Field>
                            </>
                        ) : (
                            <>
                                <Field label="Keterangan jurnal" error={tErr('description')}>
                                    <Input
                                        value={d.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                        placeholder="Amortisasi sewa dibayar dimuka"
                                    />
                                </Field>
                                <div className="grid gap-2">
                                    {d.lines.map((l, i) => (
                                        <div key={i} className="grid grid-cols-[1fr_96px_96px_28px] items-end gap-2">
                                            <SelectInput
                                                value={l.account_id}
                                                onChange={(v) =>
                                                    form.setData(
                                                        'lines',
                                                        d.lines.map((x, j) => (j === i ? { ...x, account_id: v } : x)),
                                                    )
                                                }
                                                options={options.accounts}
                                                placeholder="Akun"
                                            />
                                            <MoneyInput
                                                prefix=""
                                                placeholder="Debit"
                                                value={l.debit}
                                                onChange={(v) =>
                                                    form.setData(
                                                        'lines',
                                                        d.lines.map((x, j) => (j === i ? { ...x, debit: v, credit: v ? '' : x.credit } : x)),
                                                    )
                                                }
                                            />
                                            <MoneyInput
                                                prefix=""
                                                placeholder="Kredit"
                                                value={l.credit}
                                                onChange={(v) =>
                                                    form.setData(
                                                        'lines',
                                                        d.lines.map((x, j) => (j === i ? { ...x, credit: v, debit: v ? '' : x.debit } : x)),
                                                    )
                                                }
                                            />
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="size-8"
                                                aria-label="Hapus baris"
                                                disabled={d.lines.length <= 2}
                                                onClick={() =>
                                                    form.setData(
                                                        'lines',
                                                        d.lines.filter((_, j) => j !== i),
                                                    )
                                                }
                                            >
                                                <X />
                                            </Button>
                                        </div>
                                    ))}
                                    <div className="flex items-center justify-between text-xs">
                                        <Button variant="ghost" size="sm" onClick={() => form.setData('lines', [...d.lines, blankLine()])}>
                                            <Plus /> Baris
                                        </Button>
                                        <span className={debit === credit && debit > 0 ? 'text-success' : 'text-destructive'}>
                                            Debit {rupiah(debit)} · Kredit {rupiah(credit)}
                                        </span>
                                    </div>
                                    {(tErr('lines') || err.template) && <p className="text-destructive text-xs">{tErr('lines') ?? err.template}</p>}
                                </div>
                            </>
                        )}
                        {(d.kind === 'journal' || d.type !== 'transfer') && (
                            <TaggingFields
                                options={options.tagging}
                                value={{ project_id: d.project_id, department_id: d.department_id, tags: d.tags }}
                                onChange={(v) => form.setData((x) => ({ ...x, ...v }))}
                                errors={Object.fromEntries(Object.entries(err).map(([k, v]) => [k.replace('template.', ''), v]))}
                            />
                        )}
                        <SwitchField label="Aktif" checked={d.is_active} onChange={(v) => form.setData('is_active', v)} />
                        <p className="text-muted-foreground text-xs">
                            Transaksi otomatis tidak memerlukan foto bukti saat dibuat; biaya di atas batas persetujuan tetap menunggu persetujuan
                            atasan.
                        </p>
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setOpen(false)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={save}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
            <ConfirmDialog
                open={!!removing}
                onOpenChange={(v) => !v && setRemoving(null)}
                title={`Hapus "${removing?.name}"?`}
                description={
                    removing?.run_count
                        ? 'Jadwal ini sudah pernah dijalankan, jadi hanya dihentikan. Transaksi yang sudah dibuat tidak berubah.'
                        : 'Jadwal dihapus permanen.'
                }
                destructive
                confirmLabel={removing?.run_count ? 'Hentikan' : 'Hapus'}
                onConfirm={() => router.delete(`/finance/recurring/${removing!.id}`, { preserveScroll: true, onSuccess: () => setRemoving(null) })}
            />
        </AppLayout>
    );
}
