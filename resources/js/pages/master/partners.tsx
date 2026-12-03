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
    StatusBadge,
    SwitchField,
    useFilters,
} from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { LoaderCircle, Pencil, Plus, Trash2, Truck, UsersRound } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';

interface Partner {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    city: string | null;
    tax_number: string | null;
    term_type: 'cash' | 'credit';
    term_days: number;
    credit_limit: string;
    is_taxable: boolean;
    price_includes_tax: boolean;
    notes: string | null;
    is_active: boolean;
    price_level_id?: number | null;
    salesman_id?: number | null;
    price_level?: { name: string } | null;
    bank_name?: string | null;
    bank_account_number?: string | null;
    bank_account_name?: string | null;
}

interface Props {
    type: 'suppliers' | 'customers';
    meta: { title: string; singular: string };
    rows: Paginated<Partner>;
    filters: { q: string; status: string };
    options: { price_levels: Option[]; salesmen: Option[] };
    defaults: { term_type: 'cash' | 'credit' | null; term_days: number | null };
    can: { manage: boolean };
}

type FormData = Record<string, string | boolean>;

export default function Partners({ type, meta, rows, filters, options, defaults, can }: Props) {
    const isCustomer = type === 'customers';
    const [f, setF] = useFilters({ q: filters.q ?? '', status: filters.status ?? 'active' });
    const [editing, setEditing] = useState<Partner | null>(null);
    const [open, setOpen] = useState(false);
    const [deleting, setDeleting] = useState<Partner | null>(null);
    const [processing, setProcessing] = useState(false);

    const blank: FormData = {
        code: '',
        name: '',
        contact_person: '',
        phone: '',
        email: '',
        address: '',
        city: '',
        tax_number: '',
        term_type: defaults.term_type ?? 'cash',
        term_days: String(defaults.term_days ?? 0),
        credit_limit: '',
        is_taxable: false,
        price_includes_tax: false,
        notes: '',
        is_active: true,
        price_level_id: '',
        salesman_id: '',
        bank_name: '',
        bank_account_number: '',
        bank_account_name: '',
    };
    const form = useForm<FormData>(blank);

    const openCreate = () => {
        setEditing(null);
        form.clearErrors();
        form.setData(blank);
        setOpen(true);
    };

    useEffect(() => {
        if (can.manage && new URLSearchParams(window.location.search).get('new') === '1') openCreate();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const openEdit = (p: Partner) => {
        setEditing(p);
        form.clearErrors();
        form.setData(
            Object.fromEntries(
                Object.keys(blank).map((k) => {
                    const v = (p as unknown as Record<string, unknown>)[k];
                    return [k, typeof blank[k] === 'boolean' ? Boolean(v) : v == null ? '' : String(v)];
                }),
            ),
        );
        setOpen(true);
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/partners/${type}/${editing.id}`, opts);
        else form.post(`/partners/${type}`, opts);
    };

    const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => form.setData(k, e.target.value);
    const Icon = isCustomer ? UsersRound : Truck;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Kontak', href: '#' },
                { title: meta.title, href: `/partners/${type}` },
            ]}
        >
            <Head title={meta.title} />
            <PageHeader
                title={meta.title}
                icon={Icon}
                description={
                    isCustomer
                        ? 'Data pelanggan untuk penjualan, piutang, dan level harga khusus.'
                        : 'Data pemasok barang untuk Purchase Order, penerimaan barang, dan hutang usaha.'
                }
                actions={
                    can.manage && (
                        <Button onClick={openCreate}>
                            <Plus /> Tambah {meta.singular}
                        </Button>
                    )
                }
            />

            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 sm:flex-row">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Cari nama, kode, telepon, kota…" />
                    <SelectInput
                        className="sm:w-40"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={[
                            { value: 'active', label: 'Aktif' },
                            { value: 'inactive', label: 'Nonaktif' },
                            { value: 'all', label: 'Semua status' },
                        ]}
                    />
                </div>

                {rows.data.length === 0 ? (
                    <EmptyState
                        icon={Icon}
                        title={f.q ? 'Tidak ada data yang cocok' : `Belum ada ${meta.singular}`}
                        description={f.q ? 'Coba kata kunci lain.' : `Tambahkan ${meta.singular} pertama Anda.`}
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
                                <TableHead>Kode</TableHead>
                                <TableHead>Nama</TableHead>
                                <TableHead className="hidden md:table-cell">Kontak</TableHead>
                                <TableHead className="hidden lg:table-cell">Kota</TableHead>
                                <TableHead>Termin</TableHead>
                                {isCustomer && <TableHead className="hidden lg:table-cell">Level Harga</TableHead>}
                                <TableHead>Status</TableHead>
                                {can.manage && <TableHead className="w-24 text-right">Aksi</TableHead>}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((p) => (
                                <TableRow key={p.id}>
                                    <TableCell className="text-muted-foreground font-mono text-xs">{p.code}</TableCell>
                                    <TableCell className="font-medium">{p.name}</TableCell>
                                    <TableCell className="hidden md:table-cell">
                                        <div className="text-sm">{p.contact_person ?? '—'}</div>
                                        <div className="text-muted-foreground text-xs">{p.phone ?? ''}</div>
                                    </TableCell>
                                    <TableCell className="hidden lg:table-cell">{p.city ?? '—'}</TableCell>
                                    <TableCell className="text-sm">
                                        {p.term_type === 'credit' ? `Tempo ${p.term_days} hari` : 'Tunai'}
                                        {Number(p.credit_limit) > 0 && (
                                            <div className="text-muted-foreground text-xs">Limit {rupiah(p.credit_limit)}</div>
                                        )}
                                    </TableCell>
                                    {isCustomer && <TableCell className="hidden lg:table-cell">{p.price_level?.name ?? 'Default'}</TableCell>}
                                    <TableCell>
                                        <StatusBadge active={p.is_active} />
                                    </TableCell>
                                    {can.manage && (
                                        <TableCell className="text-right">
                                            <Button variant="ghost" size="icon" className="size-8" onClick={() => openEdit(p)} aria-label="Ubah">
                                                <Pencil />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="text-destructive size-8"
                                                onClick={() => setDeleting(p)}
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

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-xl">
                    <form onSubmit={submit} className="flex h-full flex-col">
                        <SheetHeader className="border-b">
                            <SheetTitle>{editing ? `Ubah ${meta.singular}` : `Tambah ${meta.singular}`}</SheetTitle>
                            <SheetDescription>Kolom bertanda * wajib diisi. Kode boleh dikosongkan untuk dibuat otomatis.</SheetDescription>
                        </SheetHeader>
                        <div className="grid flex-1 gap-4 p-4 sm:grid-cols-2">
                            <Field label="Kode" htmlFor="code" error={form.errors.code} help="Kosongkan agar dibuat otomatis">
                                <Input
                                    id="code"
                                    className="h-9"
                                    value={String(form.data.code)}
                                    onChange={(e) => form.setData('code', e.target.value.toUpperCase())}
                                    placeholder={isCustomer ? 'CUS00001' : 'SUP00001'}
                                />
                            </Field>
                            <Field label="Nama" htmlFor="name" error={form.errors.name} required>
                                <Input
                                    id="name"
                                    className="h-9"
                                    value={String(form.data.name)}
                                    onChange={set('name')}
                                    placeholder={isCustomer ? 'Contoh: Toko Sumber Rejeki' : 'Contoh: PT Indomarco'}
                                    autoFocus
                                />
                            </Field>
                            <Field label="Nama Kontak" htmlFor="contact_person" error={form.errors.contact_person}>
                                <Input
                                    id="contact_person"
                                    className="h-9"
                                    value={String(form.data.contact_person)}
                                    onChange={set('contact_person')}
                                    placeholder="Contoh: Bapak Andi"
                                />
                            </Field>
                            <Field label="Telepon / WhatsApp" htmlFor="phone" error={form.errors.phone}>
                                <Input
                                    id="phone"
                                    className="h-9"
                                    inputMode="tel"
                                    value={String(form.data.phone)}
                                    onChange={set('phone')}
                                    placeholder="0812-3456-7890"
                                />
                            </Field>
                            <Field label="Email" htmlFor="email" error={form.errors.email}>
                                <Input
                                    id="email"
                                    type="email"
                                    className="h-9"
                                    value={String(form.data.email)}
                                    onChange={set('email')}
                                    placeholder="nama@email.com"
                                />
                            </Field>
                            <Field label="Kota" htmlFor="city" error={form.errors.city}>
                                <Input id="city" className="h-9" value={String(form.data.city)} onChange={set('city')} placeholder="Surabaya" />
                            </Field>
                            <Field label="Alamat" htmlFor="address" error={form.errors.address} className="sm:col-span-2">
                                <Textarea
                                    id="address"
                                    value={String(form.data.address)}
                                    onChange={set('address')}
                                    placeholder="Jl. Raya No. 1, Kel. …, Kec. …"
                                />
                            </Field>
                            <Field
                                label="Syarat Pembayaran"
                                error={form.errors.term_type}
                                tip="Tunai = dibayar saat transaksi. Tempo = boleh dibayar belakangan sesuai jumlah hari."
                            >
                                <SelectInput
                                    value={String(form.data.term_type)}
                                    onChange={(v) => form.setData('term_type', v)}
                                    options={[
                                        { value: 'cash', label: 'Tunai' },
                                        { value: 'credit', label: 'Tempo (kredit)' },
                                    ]}
                                />
                            </Field>
                            <Field label="Lama Tempo (hari)" htmlFor="term_days" error={form.errors.term_days}>
                                <Input
                                    id="term_days"
                                    type="number"
                                    min={0}
                                    className="h-9"
                                    disabled={form.data.term_type !== 'credit'}
                                    value={String(form.data.term_days)}
                                    onChange={set('term_days')}
                                    placeholder="14"
                                />
                            </Field>
                            <Field label={isCustomer ? 'Limit Piutang' : 'Limit Hutang'} error={form.errors.credit_limit} help="0 = tanpa batas">
                                <MoneyInput value={String(form.data.credit_limit)} onChange={(v) => form.setData('credit_limit', v)} />
                            </Field>
                            <Field label="NPWP" htmlFor="tax_number" error={form.errors.tax_number}>
                                <Input
                                    id="tax_number"
                                    className="h-9"
                                    value={String(form.data.tax_number)}
                                    onChange={set('tax_number')}
                                    placeholder="00.000.000.0-000.000"
                                />
                            </Field>
                            {isCustomer ? (
                                <>
                                    <Field
                                        label="Level Harga"
                                        error={form.errors.price_level_id}
                                        tip="Harga jual otomatis mengikuti level ini saat transaksi."
                                    >
                                        <SelectInput
                                            value={String(form.data.price_level_id)}
                                            onChange={(v) => form.setData('price_level_id', v)}
                                            options={options.price_levels}
                                            allowEmpty
                                            emptyLabel="Default"
                                        />
                                    </Field>
                                    <Field label="Salesman" error={form.errors.salesman_id}>
                                        <SelectInput
                                            value={String(form.data.salesman_id)}
                                            onChange={(v) => form.setData('salesman_id', v)}
                                            options={options.salesmen}
                                            allowEmpty
                                        />
                                    </Field>
                                </>
                            ) : (
                                <>
                                    <Field label="Bank" htmlFor="bank_name" error={form.errors.bank_name}>
                                        <Input
                                            id="bank_name"
                                            className="h-9"
                                            value={String(form.data.bank_name)}
                                            onChange={set('bank_name')}
                                            placeholder="BCA"
                                        />
                                    </Field>
                                    <Field label="No. Rekening" htmlFor="bank_account_number" error={form.errors.bank_account_number}>
                                        <Input
                                            id="bank_account_number"
                                            className="h-9"
                                            value={String(form.data.bank_account_number)}
                                            onChange={set('bank_account_number')}
                                        />
                                    </Field>
                                    <Field
                                        label="Atas Nama Rekening"
                                        htmlFor="bank_account_name"
                                        error={form.errors.bank_account_name}
                                        className="sm:col-span-2"
                                    >
                                        <Input
                                            id="bank_account_name"
                                            className="h-9"
                                            value={String(form.data.bank_account_name)}
                                            onChange={set('bank_account_name')}
                                        />
                                    </Field>
                                </>
                            )}
                            <div className="grid gap-2 sm:col-span-2">
                                <SwitchField
                                    label="Kena pajak (PPN)"
                                    checked={Boolean(form.data.is_taxable)}
                                    onChange={(v) => form.setData('is_taxable', v)}
                                    help="Transaksi dengan mitra ini otomatis dikenakan PPN."
                                />
                                <SwitchField
                                    label="Harga sudah termasuk pajak"
                                    checked={Boolean(form.data.price_includes_tax)}
                                    onChange={(v) => form.setData('price_includes_tax', v)}
                                    disabled={!form.data.is_taxable}
                                />
                                <SwitchField label="Aktif" checked={Boolean(form.data.is_active)} onChange={(v) => form.setData('is_active', v)} />
                            </div>
                            <Field label="Catatan" htmlFor="notes" error={form.errors.notes} className="sm:col-span-2">
                                <Textarea id="notes" value={String(form.data.notes)} onChange={set('notes')} />
                            </Field>
                        </div>
                        <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Batal
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                            </Button>
                        </div>
                    </form>
                </SheetContent>
            </Sheet>

            <ConfirmDialog
                open={!!deleting}
                onOpenChange={(v) => !v && setDeleting(null)}
                title={`Hapus ${meta.singular}?`}
                description={`"${deleting?.name}" akan dihapus. Jika sudah memiliki transaksi, data hanya akan dinonaktifkan agar histori tetap utuh.`}
                confirmLabel="Hapus"
                destructive
                processing={processing}
                onConfirm={() =>
                    router.delete(`/partners/${type}/${deleting!.id}`, {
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
