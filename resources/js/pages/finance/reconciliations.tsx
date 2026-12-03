import { DocStatus } from '@/components/app/inventory';
import { EmptyState, Field, MoneyInput, PageHeader, Pagination, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, rupiah } from '@/lib/format';
import { type Paginated } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { ListChecks, LoaderCircle, Plus } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    account: string;
    statement_date: string;
    statement_balance: string;
    cleared_balance: string;
    status: 'draft' | 'completed';
    status_label: string;
    by: string | null;
    completed_at: string | null;
}
interface Account {
    value: string;
    label: string;
    type: string;
    balance: string;
    last_date: string | null;
    last_balance: string | null;
    unreconciled: number;
}
interface Props {
    rows: Paginated<Row>;
    accounts: Account[];
    can: { manage: boolean };
}

export default function Reconciliations({ rows, accounts, can }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        cash_account_id: accounts.find((a) => a.type === 'bank')?.value ?? accounts[0]?.value ?? '',
        statement_date: new Date().toISOString().slice(0, 10),
        statement_balance: '',
        notes: '',
    });
    const acc = accounts.find((a) => a.value === form.data.cash_account_id);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: 'Rekonsiliasi bank', href: '/finance/reconciliations' },
            ]}
        >
            <Head title="Rekonsiliasi bank" />
            <PageHeader
                icon={ListChecks}
                title="Rekonsiliasi bank"
                description="Cocokkan mutasi di aplikasi dengan rekening koran. Selisih harus nol: centang transaksi yang muncul di rekening koran, catat biaya admin/bunga yang belum masuk."
                actions={
                    can.manage &&
                    accounts.length > 0 && (
                        <Button onClick={() => (form.clearErrors(), setOpen(true))}>
                            <Plus /> Rekonsiliasi baru
                        </Button>
                    )
                }
            />
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {accounts.map((a) => (
                    <div key={a.value} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground truncate text-sm">{a.label}</div>
                        <div className="tabular mt-1 text-lg font-semibold">{rupiah(a.balance)}</div>
                        <div className="text-muted-foreground text-xs">
                            {a.last_date ? `Cocok s/d ${date(a.last_date, 'short')}` : 'Belum pernah direkonsiliasi'} · {a.unreconciled} mutasi belum
                            dicocokkan
                        </div>
                    </div>
                ))}
            </div>
            <Panel>
                {rows.data.length === 0 ? (
                    <EmptyState
                        icon={ListChecks}
                        title="Belum ada rekonsiliasi"
                        description="Siapkan rekening koran bulan ini (PDF/print dari internet banking), lalu mulai rekonsiliasi."
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Akun</TableHead>
                                <TableHead>Per tanggal</TableHead>
                                <TableHead className="text-right">Saldo rekening koran</TableHead>
                                <TableHead className="text-right">Saldo cocok</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Oleh</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell>
                                        <Link href={`/finance/reconciliations/${r.id}`} className="text-primary font-medium hover:underline">
                                            {r.account}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{date(r.statement_date)}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.statement_balance)}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(r.cleared_balance)}</TableCell>
                                    <TableCell>
                                        <DocStatus status={r.status === 'completed' ? 'completed' : 'draft'} label={r.status_label} />
                                    </TableCell>
                                    <TableCell className="text-muted-foreground text-xs">
                                        {r.by ?? '—'}
                                        {r.completed_at ? ` · ${dateTime(r.completed_at)}` : ''}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Mulai rekonsiliasi</DialogTitle>
                        <DialogDescription>Isi tanggal dan saldo akhir persis seperti tertulis di rekening koran.</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-3">
                        <Field label="Akun bank" required error={form.errors.cash_account_id}>
                            <SelectInput value={form.data.cash_account_id} onChange={(v) => form.setData('cash_account_id', v)} options={accounts} />
                        </Field>
                        {acc?.last_date && (
                            <p className="text-muted-foreground text-xs">
                                Rekonsiliasi terakhir {date(acc.last_date)} dengan saldo {rupiah(acc.last_balance)}.
                            </p>
                        )}
                        <Field label="Tanggal rekening koran (saldo akhir per)" required error={form.errors.statement_date}>
                            <Input type="date" value={form.data.statement_date} onChange={(e) => form.setData('statement_date', e.target.value)} />
                        </Field>
                        <Field label="Saldo akhir rekening koran" required error={form.errors.statement_balance}>
                            <MoneyInput value={form.data.statement_balance} onChange={(v) => form.setData('statement_balance', v)} />
                        </Field>
                        <Field label="Catatan">
                            <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setOpen(false)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={() => form.post('/finance/reconciliations')}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Mulai
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
