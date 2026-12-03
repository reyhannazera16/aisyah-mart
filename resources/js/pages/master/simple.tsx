import {
    ConfirmDialog,
    EmptyState,
    Field,
    PageHeader,
    Pagination,
    Panel,
    SearchInput,
    SelectInput,
    StatusBadge,
    SwitchField,
    useFilters,
} from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Database, LoaderCircle, Pencil, Plus, Trash2 } from 'lucide-react';
import { FormEvent, useState } from 'react';

interface FieldDef {
    name: string;
    label: string;
    type: 'text' | 'textarea' | 'number' | 'boolean' | 'select' | 'date';
    money?: boolean;
    placeholder?: string;
    help?: string;
    options?: string;
    default?: unknown;
    uppercase?: boolean;
}

type Row = Record<string, unknown> & { id: number; updated_at: string };

interface Props {
    entity: string;
    meta: { title: string; singular: string; description: string; group: string };
    fields: FieldDef[];
    rows: Paginated<Row>;
    filters: { q: string };
    options: Record<string, Option[]>;
    can: { manage: boolean };
}

export default function SimpleMaster({ entity, meta, fields, rows, filters, options, can }: Props) {
    const [f, setF] = useFilters({ q: filters.q ?? '' });
    const [editing, setEditing] = useState<Row | null>(null);
    const [open, setOpen] = useState(false);
    const [deleting, setDeleting] = useState<Row | null>(null);
    const [processing, setProcessing] = useState(false);

    const blank = () =>
        Object.fromEntries(fields.map((fd) => [fd.name, fd.type === 'boolean' ? Boolean(fd.default ?? false) : String(fd.default ?? '')]));
    const form = useForm<Record<string, string | boolean>>(blank() as Record<string, string | boolean>);

    const openCreate = () => {
        setEditing(null);
        form.clearErrors();
        form.setData(blank() as Record<string, string | boolean>);
        setOpen(true);
    };
    const openEdit = (row: Row) => {
        setEditing(row);
        form.clearErrors();
        form.setData(
            Object.fromEntries(
                fields.map((fd) => [
                    fd.name,
                    fd.type === 'boolean'
                        ? Boolean(row[fd.name])
                        : row[fd.name] == null
                          ? ''
                          : fd.type === 'date'
                            ? String(row[fd.name]).slice(0, 10)
                            : String(row[fd.name]),
                ]),
            ),
        );
        setOpen(true);
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/master/${entity}/${editing.id}`, opts);
        else form.post(`/master/${entity}`, opts);
    };

    const display = (fd: FieldDef, row: Row) => {
        const v = row[fd.name];
        if (fd.type === 'boolean') return fd.name === 'is_active' ? <StatusBadge active={Boolean(v)} /> : v ? 'Ya' : '—';
        if (fd.type === 'select') return options[fd.options!]?.find((o) => o.value === String(v))?.label ?? '—';
        if (fd.type === 'date') return v ? date(String(v)) : '—';
        if (fd.money) return rupiah(String(v ?? 0));
        return v ? String(v) : '—';
    };

    const columns = fields.filter((fd) => fd.type !== 'textarea');

    return (
        <AppLayout
            breadcrumbs={[
                { title: meta.group, href: '#' },
                { title: meta.title, href: `/master/${entity}` },
            ]}
        >
            <Head title={meta.title} />
            <PageHeader
                title={meta.title}
                description={meta.description}
                icon={Database}
                actions={
                    can.manage && (
                        <Button onClick={openCreate}>
                            <Plus /> Tambah {meta.singular}
                        </Button>
                    )
                }
            />

            <Panel>
                <div className="flex items-center gap-2 border-b p-3">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder={`Cari ${meta.singular}…`} />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState
                        title={f.q ? 'Tidak ada data yang cocok' : `Belum ada ${meta.singular}`}
                        description={f.q ? 'Coba kata kunci lain.' : meta.description}
                        action={
                            can.manage &&
                            !f.q && (
                                <Button onClick={openCreate}>
                                    <Plus /> Tambah {meta.singular}
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {columns.map((c) => (
                                    <TableHead key={c.name}>{c.label}</TableHead>
                                ))}
                                <TableHead>Diperbarui</TableHead>
                                {can.manage && <TableHead className="w-24 text-right">Aksi</TableHead>}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((row) => (
                                <TableRow key={row.id}>
                                    {columns.map((c, i) => (
                                        <TableCell key={c.name} className={i === 0 ? 'font-medium' : ''}>
                                            {display(c, row)}
                                        </TableCell>
                                    ))}
                                    <TableCell className="text-muted-foreground text-xs">{dateTime(row.updated_at)}</TableCell>
                                    {can.manage && (
                                        <TableCell className="text-right">
                                            <Button variant="ghost" size="icon" className="size-8" onClick={() => openEdit(row)} aria-label="Ubah">
                                                <Pencil />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="text-destructive size-8"
                                                onClick={() => setDeleting(row)}
                                                aria-label="Hapus"
                                            >
                                                <Trash2 />
                                            </Button>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-lg">
                    <form onSubmit={submit} className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>{editing ? `Ubah ${meta.singular}` : `Tambah ${meta.singular}`}</DialogTitle>
                            <DialogDescription>Kolom bertanda * wajib diisi.</DialogDescription>
                        </DialogHeader>
                        {fields.map((fd) => {
                            const err = form.errors[fd.name];
                            const val = form.data[fd.name];
                            if (fd.type === 'boolean') {
                                return (
                                    <SwitchField
                                        key={fd.name}
                                        label={fd.label}
                                        help={fd.help}
                                        checked={Boolean(val)}
                                        onChange={(v) => form.setData(fd.name, v)}
                                    />
                                );
                            }
                            return (
                                <Field
                                    key={fd.name}
                                    label={fd.label}
                                    htmlFor={fd.name}
                                    error={err}
                                    help={fd.help}
                                    required={['code', 'name'].includes(fd.name) && !fd.placeholder?.includes('opsional')}
                                >
                                    {fd.type === 'textarea' ? (
                                        <Textarea
                                            id={fd.name}
                                            value={String(val ?? '')}
                                            onChange={(e) => form.setData(fd.name, e.target.value)}
                                            placeholder={fd.placeholder}
                                        />
                                    ) : fd.type === 'select' ? (
                                        <SelectInput
                                            id={fd.name}
                                            value={String(val ?? '')}
                                            onChange={(v) => form.setData(fd.name, v)}
                                            options={(options[fd.options!] ?? []).filter(
                                                (o) => !(entity === 'categories' && editing && o.value === String(editing.id)),
                                            )}
                                            allowEmpty={
                                                !['payment_types', 'cash_types', 'project_statuses'].includes(fd.options!) &&
                                                !(fd.name === 'warehouse_id' || (entity === 'pos-terminals' && fd.name === 'cash_account_id'))
                                            }
                                        />
                                    ) : (
                                        <Input
                                            id={fd.name}
                                            type={fd.type === 'date' ? 'date' : fd.type === 'number' ? 'number' : 'text'}
                                            value={String(val ?? '')}
                                            onChange={(e) => form.setData(fd.name, fd.uppercase ? e.target.value.toUpperCase() : e.target.value)}
                                            placeholder={fd.placeholder ? `Contoh: ${fd.placeholder}` : undefined}
                                            className="h-9"
                                            aria-invalid={!!err}
                                        />
                                    )}
                                </Field>
                            );
                        })}
                        <DialogFooter className="gap-2">
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Batal
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && <LoaderCircle className="animate-spin" />}
                                Simpan
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={!!deleting}
                onOpenChange={(v) => !v && setDeleting(null)}
                title={`Hapus ${meta.singular}?`}
                description={`Data "${deleting?.name ?? deleting?.code}" akan dihapus. Jika sudah dipakai di produk atau transaksi, sistem akan menolak penghapusan.`}
                confirmLabel="Hapus"
                destructive
                processing={processing}
                onConfirm={() =>
                    router.delete(`/master/${entity}/${deleting!.id}`, {
                        preserveScroll: true,
                        onStart: () => setProcessing(true),
                        onFinish: () => {
                            setProcessing(false);
                            setDeleting(null);
                        },
                    })
                }
            />
        </AppLayout>
    );
}
