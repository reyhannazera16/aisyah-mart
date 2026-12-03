import { DocStatus, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, EmptyState, Field, MoneyInput, PageHeader, Panel, SearchInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { cashTypes } from '@/lib/cash-types';
import { date, dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, router, useForm } from '@inertiajs/react';
import { CheckCheck, ListChecks, LockOpen, Minus, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';

interface Tx {
    id: number;
    date: string;
    direction: 'in' | 'out';
    type: string;
    amount: string;
    reference_number: string | null;
    description: string | null;
    checked: boolean;
}
interface Props {
    rec: {
        id: number;
        account: { id: number; name: string; bank_name: string | null; account_number: string | null };
        statement_date: string;
        statement_balance: string;
        opening_balance: string;
        cleared_balance: string;
        difference: string;
        book_balance: string;
        status: 'draft' | 'completed';
        status_label: string;
        notes: string | null;
        creator: string | null;
        completer: string | null;
        completed_at: string | null;
    };
    transactions: Tx[];
    can: { edit: boolean; reopen: boolean };
}

export default function ReconciliationShow({ rec, transactions, can }: Props) {
    const idem = useIdempotency();
    const [q, setQ] = useState('');
    const [dialog, setDialog] = useState<null | 'fee' | 'interest' | 'complete' | 'delete' | 'reopen'>(null);
    const adj = useForm({ kind: 'fee', amount: '', date: rec.statement_date.slice(0, 10), description: '' });
    const checked = useMemo(() => new Set(transactions.filter((t) => t.checked).map((t) => t.id)), [transactions]);
    const save = (ids: Set<number>) =>
        router.put(
            `/finance/reconciliations/${rec.id}`,
            { ids: [...ids] },
            { preserveScroll: true, preserveState: true, only: ['rec', 'transactions'] },
        );
    const toggle = (id: number) => {
        const next = new Set(checked);
        if (next.has(id)) next.delete(id);
        else next.add(id);
        save(next);
    };
    const shown = transactions.filter(
        (t) =>
            !q || [t.reference_number, t.description, String(Math.round(Number(t.amount)))].some((v) => v?.toLowerCase().includes(q.toLowerCase())),
    );
    const diff = Number(rec.difference);
    const sumIn = transactions.filter((t) => t.checked && t.direction === 'in').reduce((s, t) => s + Number(t.amount), 0);
    const sumOut = transactions.filter((t) => t.checked && t.direction === 'out').reduce((s, t) => s + Number(t.amount), 0);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Rekonsiliasi bank', href: '/finance/reconciliations' },
                { title: rec.account.name, href: '#' },
            ]}
        >
            <Head title={`Rekonsiliasi ${rec.account.name}`} />
            <PageHeader
                icon={ListChecks}
                title={`Rekonsiliasi ${rec.account.name}`}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        Per {date(rec.statement_date)}
                        {rec.account.account_number ? ` · ${rec.account.bank_name ?? ''} ${rec.account.account_number}` : ''} ·{' '}
                        <DocStatus status={rec.status === 'completed' ? 'completed' : 'draft'} label={rec.status_label} />
                    </span>
                }
                actions={
                    <>
                        {can.edit && (
                            <>
                                <Button variant="ghost" size="sm" onClick={() => setDialog('delete')}>
                                    <Trash2 /> Hapus draft
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => (adj.setData({ ...adj.data, kind: 'fee', amount: '', description: '' }), setDialog('fee'))}
                                >
                                    <Minus /> Biaya bank
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => (
                                        adj.setData({ ...adj.data, kind: 'interest', amount: '', description: '' }), setDialog('interest')
                                    )}
                                >
                                    <Plus /> Bunga bank
                                </Button>
                                <Button size="sm" disabled={diff !== 0} onClick={() => setDialog('complete')}>
                                    <CheckCheck /> Selesaikan
                                </Button>
                            </>
                        )}
                        {can.reopen && (
                            <Button variant="outline" size="sm" onClick={() => setDialog('reopen')}>
                                <LockOpen /> Buka kembali
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {[
                    ['Saldo rekening koran', rec.statement_balance, 'Sesuai yang Anda masukkan'],
                    [
                        'Saldo cocok',
                        rec.cleared_balance,
                        `Sebelumnya ${rupiah(rec.opening_balance)} · +${rupiah(sumIn)} −${rupiah(sumOut)} dicentang`,
                    ],
                    ['Selisih', rec.difference, diff === 0 ? 'Cocok — bisa diselesaikan' : 'Harus nol untuk menyelesaikan'],
                    ['Saldo buku per tanggal itu', rec.book_balance, 'Semua mutasi di aplikasi s/d tanggal rekening koran'],
                ].map(([label, value, hint], i) => (
                    <div key={label} className={cn('bg-card rounded-xl border p-4', i === 2 && diff !== 0 && 'border-destructive/50')}>
                        <div className="text-muted-foreground text-sm">{label}</div>
                        <div className={cn('tabular mt-1 text-lg font-semibold', i === 2 && (diff === 0 ? 'text-success' : 'text-destructive'))}>
                            {rupiah(value)}
                        </div>
                        <div className="text-muted-foreground text-xs">{hint}</div>
                    </div>
                ))}
            </div>
            <Panel
                title={rec.status === 'draft' ? 'Centang mutasi yang ada di rekening koran' : 'Mutasi yang dicocokkan'}
                description={
                    rec.status === 'draft'
                        ? 'Tersimpan otomatis setiap kali dicentang. Mutasi yang dibatalkan beserta pembaliknya dicocokkan otomatis.'
                        : undefined
                }
                actions={
                    can.edit &&
                    transactions.length > 0 && (
                        <div className="flex gap-1">
                            <Button size="sm" variant="ghost" onClick={() => save(new Set(transactions.map((t) => t.id)))}>
                                Centang semua
                            </Button>
                            <Button size="sm" variant="ghost" onClick={() => save(new Set())}>
                                Kosongkan
                            </Button>
                        </div>
                    )
                }
            >
                <div className="border-b p-3">
                    <SearchInput value={q} onChange={setQ} placeholder="Cari nominal, nomor, keterangan…" />
                </div>
                {shown.length === 0 ? (
                    <EmptyState icon={ListChecks} title="Tidak ada mutasi" description="Semua mutasi sampai tanggal ini sudah direkonsiliasi." />
                ) : (
                    <ul className="divide-y">
                        {shown.map((t) => (
                            <li key={t.id}>
                                <label
                                    className={cn(
                                        'flex items-center gap-3 px-4 py-2 text-sm',
                                        can.edit && 'hover:bg-muted/50 cursor-pointer',
                                        t.checked && 'bg-success/5',
                                    )}
                                >
                                    {can.edit && (
                                        <Checkbox
                                            checked={t.checked}
                                            onCheckedChange={() => toggle(t.id)}
                                            aria-label={`Centang ${t.reference_number ?? t.id}`}
                                        />
                                    )}
                                    <span className="text-muted-foreground w-24 shrink-0 text-xs">{date(t.date, 'short')}</span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate">{t.description ?? cashTypes[t.type] ?? t.type}</span>
                                        <span className="text-muted-foreground text-xs">
                                            {cashTypes[t.type] ?? t.type}
                                            {t.reference_number ? ` · ${t.reference_number}` : ''}
                                        </span>
                                    </span>
                                    <span
                                        className={cn(
                                            'tabular shrink-0 text-right font-medium',
                                            t.direction === 'in' ? 'text-success' : 'text-foreground',
                                        )}
                                    >
                                        {t.direction === 'in' ? '+' : '−'}
                                        {rupiah(t.amount)}
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
            {rec.status === 'completed' && (
                <p className="text-muted-foreground text-xs">
                    Diselesaikan oleh {rec.completer ?? '—'} · {dateTime(rec.completed_at)}
                </p>
            )}

            <ConfirmDialog
                open={dialog === 'fee' || dialog === 'interest'}
                onOpenChange={(v) => !v && setDialog(null)}
                title={dialog === 'fee' ? 'Catat biaya administrasi bank' : 'Catat pendapatan bunga bank'}
                description="Dibuat sebagai voucher kas pada akun ini dan langsung dicentang."
                confirmLabel="Catat"
                processing={adj.processing}
                onConfirm={() =>
                    adj.post(`/finance/reconciliations/${rec.id}/adjust`, {
                        preserveScroll: true,
                        headers: idem.headers(),
                        onSuccess: () => (idem.renew(), setDialog(null)),
                    })
                }
            >
                <div className="grid gap-3">
                    <Field label="Nominal" required error={adj.errors.amount}>
                        <MoneyInput value={adj.data.amount} onChange={(v) => adj.setData('amount', v)} />
                    </Field>
                    <Field label="Tanggal" required error={adj.errors.date}>
                        <Input type="date" value={adj.data.date} onChange={(e) => adj.setData('date', e.target.value)} />
                    </Field>
                    <Field label="Keterangan">
                        <Input
                            value={adj.data.description}
                            onChange={(e) => adj.setData('description', e.target.value)}
                            placeholder={dialog === 'fee' ? 'Biaya admin bulanan' : 'Bunga jasa giro'}
                        />
                    </Field>
                </div>
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'complete' || dialog === 'delete' || dialog === 'reopen'}
                onOpenChange={(v) => !v && setDialog(null)}
                title={
                    dialog === 'complete'
                        ? 'Selesaikan rekonsiliasi?'
                        : dialog === 'delete'
                          ? 'Hapus draft rekonsiliasi?'
                          : 'Buka kembali rekonsiliasi?'
                }
                description={
                    dialog === 'complete'
                        ? 'Mutasi yang dicentang ditandai cocok dengan rekening koran dan tidak muncul lagi di rekonsiliasi berikutnya.'
                        : dialog === 'delete'
                          ? 'Centang dilepas. Transaksi tidak berubah.'
                          : 'Centang bisa diubah lagi lalu diselesaikan ulang.'
                }
                destructive={dialog === 'delete'}
                onConfirm={() => {
                    const done = { preserveScroll: true, onSuccess: () => setDialog(null) };
                    if (dialog === 'delete') router.delete(`/finance/reconciliations/${rec.id}`, done);
                    else router.post(`/finance/reconciliations/${rec.id}/${dialog}`, {}, done);
                }}
            />
        </AppLayout>
    );
}
