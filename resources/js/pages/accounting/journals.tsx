import { useIdempotency } from '@/components/app/inventory';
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
import { emptyTagging, TaggingBadges, TaggingFields, type TaggedDoc, type TaggingOptions } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { NotebookPen, Plus, Trash2, Undo2 } from 'lucide-react';
import { useState } from 'react';

interface Entry extends TaggedDoc {
    id: number;
    number: string;
    date: string;
    description: string;
    source: string;
    reference_number: string | null;
    total: string;
    is_reversed: boolean;
    reversal_of_id: number | null;
    creator: { name: string } | null;
    lines: { id: number; debit: string; credit: string; memo: string | null; account: { code: string; name: string } }[];
}
interface Props {
    journals: Paginated<Entry>;
    filters: { from: string; to: string; source: string; q: string; project: string; department: string };
    sources: Option[];
    accounts: Option[];
    tagging: TaggingOptions;
    can: { manual: boolean };
}

export default function Journals({ journals, filters, sources, accounts, tagging, can }: Props) {
    const [f, setF] = useFilters(filters);
    const [open, setOpen] = useState(false);
    const [rev, setRev] = useState<Entry | null>(null);
    const idem = useIdempotency();
    const form = useForm({
        date: new Date().toISOString().slice(0, 10),
        description: '',
        lines: [
            { account_id: '', debit: '', credit: '', memo: '' },
            { account_id: '', debit: '', credit: '', memo: '' },
        ],
        ...emptyTagging,
    });
    const revForm = useForm({ reason: '' });
    const d = form.data;
    const td = d.lines.reduce((s, l) => s + Number(l.debit || 0), 0);
    const tc = d.lines.reduce((s, l) => s + Number(l.credit || 0), 0);
    const upd = (i: number, patch: Partial<(typeof d.lines)[number]>) =>
        form.setData(
            'lines',
            d.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );
    const label = Object.fromEntries(sources.map((s) => [s.value, s.label]));

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Jurnal umum', href: '#' },
            ]}
        >
            <Head title="Jurnal umum" />
            <PageHeader
                icon={NotebookPen}
                title="Jurnal umum"
                description="Semua pencatatan akuntansi. Sebagian besar dibuat otomatis dari transaksi; jurnal manual untuk penyesuaian (mis. prive, penyusutan)."
                actions={
                    can.manual && (
                        <Button onClick={() => setOpen(true)}>
                            <Plus /> Jurnal manual
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="No. jurnal, referensi, keterangan…" />
                    <SelectInput
                        className="lg:w-48"
                        value={f.source}
                        onChange={(source) => setF({ source })}
                        options={sources}
                        allowEmpty
                        emptyLabel="Semua sumber"
                        placeholder="Sumber"
                    />
                    {tagging.projects.length > 0 && (
                        <SelectInput
                            className="lg:w-48"
                            value={f.project}
                            onChange={(project) => setF({ project })}
                            options={tagging.projects}
                            allowEmpty
                            emptyLabel="Semua proyek"
                            placeholder="Proyek"
                        />
                    )}
                    {tagging.departments.length > 0 && (
                        <SelectInput
                            className="lg:w-44"
                            value={f.department}
                            onChange={(department) => setF({ department })}
                            options={tagging.departments}
                            allowEmpty
                            emptyLabel="Semua departemen"
                            placeholder="Departemen"
                        />
                    )}
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} />
                    </div>
                </div>
                {journals.data.length === 0 ? (
                    <EmptyState icon={NotebookPen} title="Belum ada jurnal" />
                ) : (
                    <div className="divide-y">
                        {journals.data.map((j) => (
                            <div key={j.id} className={j.is_reversed ? 'opacity-60' : ''}>
                                <div className="flex flex-wrap items-center gap-2 px-4 pt-3 text-sm">
                                    <span className="font-mono text-xs font-medium">{j.number}</span>
                                    <span className="text-muted-foreground text-xs">
                                        {date(j.date, 'short')} · {label[j.source] ?? j.source}
                                        {j.reference_number ? ` · ${j.reference_number}` : ''}
                                    </span>
                                    <span className="flex-1">{j.description}</span>
                                    <TaggingBadges project={j.project} department={j.department} tags={j.tags} />
                                    {j.is_reversed && <span className="text-destructive text-xs">sudah dibalik</span>}
                                    {can.manual && j.source === 'manual' && !j.is_reversed && (
                                        <Button size="sm" variant="ghost" onClick={() => setRev(j)}>
                                            <Undo2 /> Balik
                                        </Button>
                                    )}
                                </div>
                                <table className="mb-2 w-full text-sm">
                                    <tbody>
                                        {j.lines.map((l) => (
                                            <tr key={l.id}>
                                                <td className={`px-4 py-0.5 ${Number(l.credit) > 0 ? 'pl-12' : 'pl-6'}`}>
                                                    {l.account.code} · {l.account.name}
                                                    {l.memo ? <span className="text-muted-foreground"> — {l.memo}</span> : null}
                                                </td>
                                                <td className="tabular w-36 px-4 py-0.5 text-right">{Number(l.debit) > 0 ? rupiah(l.debit) : ''}</td>
                                                <td className="tabular w-36 px-4 py-0.5 text-right">
                                                    {Number(l.credit) > 0 ? rupiah(l.credit) : ''}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ))}
                    </div>
                )}
                <Pagination data={journals} />
            </Panel>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-2xl">
                    <SheetHeader className="border-b">
                        <SheetTitle>Jurnal manual</SheetTitle>
                        <SheetDescription>Total debit harus sama dengan total kredit. Gunakan hanya bila Anda memahami akuntansi.</SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-3 p-4">
                        <div className="grid gap-3 sm:grid-cols-[160px_1fr]">
                            <Field label="Tanggal" required>
                                <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                            </Field>
                            <Field label="Keterangan" required error={form.errors.description}>
                                <Textarea
                                    className="min-h-9"
                                    value={d.description}
                                    onChange={(e) => form.setData('description', e.target.value)}
                                    placeholder="Contoh: Pengambilan pribadi pemilik"
                                />
                            </Field>
                        </div>
                        <TaggingFields
                            options={tagging}
                            value={{ project_id: d.project_id, department_id: d.department_id, tags: d.tags }}
                            onChange={(v) => form.setData((x) => ({ ...x, ...v }))}
                            errors={form.errors as Record<string, string>}
                            compact
                        />
                        {d.lines.map((l, i) => (
                            <div key={i} className="grid items-end gap-2 sm:grid-cols-[1fr_130px_130px_36px]">
                                <Field label={i === 0 ? 'Akun' : ''}>
                                    <SelectInput
                                        value={l.account_id}
                                        onChange={(v) => upd(i, { account_id: v })}
                                        options={accounts}
                                        placeholder="Pilih akun"
                                    />
                                </Field>
                                <Field label={i === 0 ? 'Debit' : ''}>
                                    <MoneyInput prefix="" value={l.debit} onChange={(v) => upd(i, { debit: v, credit: v ? '' : l.credit })} />
                                </Field>
                                <Field label={i === 0 ? 'Kredit' : ''}>
                                    <MoneyInput prefix="" value={l.credit} onChange={(v) => upd(i, { credit: v, debit: v ? '' : l.debit })} />
                                </Field>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    className="text-destructive size-9"
                                    disabled={d.lines.length <= 2}
                                    onClick={() =>
                                        form.setData(
                                            'lines',
                                            d.lines.filter((_, j) => j !== i),
                                        )
                                    }
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        ))}
                        <Button
                            variant="outline"
                            size="sm"
                            className="w-fit"
                            onClick={() => form.setData('lines', [...d.lines, { account_id: '', debit: '', credit: '', memo: '' }])}
                        >
                            <Plus /> Tambah baris
                        </Button>
                        <div className={`flex justify-end gap-6 text-sm font-medium ${td !== tc ? 'text-destructive' : 'text-success'}`}>
                            <span>Debit {rupiah(td)}</span>
                            <span>Kredit {rupiah(tc)}</span>
                        </div>
                        {form.errors.lines && <p className="text-destructive text-sm">{form.errors.lines}</p>}
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setOpen(false)}>
                            Batal
                        </Button>
                        <Button
                            disabled={form.processing || td !== tc || td === 0}
                            onClick={() =>
                                form.post('/accounting/journals', {
                                    headers: idem.headers(),
                                    onSuccess: () => {
                                        idem.renew();
                                        setOpen(false);
                                        form.reset();
                                    },
                                })
                            }
                        >
                            Posting jurnal
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
            <ConfirmDialog
                open={!!rev}
                onOpenChange={(o) => !o && setRev(null)}
                title={`Balik jurnal ${rev?.number}?`}
                description="Sistem membuat jurnal kebalikan; jurnal asli tetap tersimpan."
                confirmLabel="Buat pembalik"
                processing={revForm.processing}
                onConfirm={() =>
                    revForm.post(`/accounting/journals/${rev!.id}/reverse`, {
                        headers: idem.headers(),
                        onSuccess: () => {
                            idem.renew();
                            setRev(null);
                        },
                    })
                }
            >
                <Field label="Alasan" required error={revForm.errors.reason}>
                    <Textarea value={revForm.data.reason} onChange={(e) => revForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
