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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { relativeTime } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { KeyRound, LoaderCircle, Pencil, Plus, ShieldCheck, Users } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';

interface Row {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    is_active: boolean;
    branch: string | null;
    branch_id: number | null;
    roles: { id: number; name: string; label: string }[];
    two_factor: boolean;
    last_login_at: string | null;
    last_login_ip: string | null;
}

interface Props {
    users: Paginated<Row>;
    filters: { q: string };
    roles: { id: number; name: string; label: string; description: string; area: 'admin' | 'kasir' }[];
    branches: Option[];
    can: { manage: boolean };
}

export default function UsersPage({ users, filters, roles, branches, can }: Props) {
    const [f, setF] = useFilters({ q: filters.q ?? '' });
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Row | null>(null);
    const [reset2fa, setReset2fa] = useState<Row | null>(null);

    const form = useForm({
        name: '',
        email: '',
        phone: '',
        password: '',
        password_confirmation: '',
        branch_id: '',
        roles: [] as number[],
        is_active: true as boolean,
    });

    const openCreate = () => {
        setEditing(null);
        form.reset();
        form.clearErrors();
        setOpen(true);
    };
    useEffect(() => {
        if (can.manage && new URLSearchParams(window.location.search).get('new') === '1') openCreate();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const openEdit = (u: Row) => {
        setEditing(u);
        form.clearErrors();
        form.setData({
            name: u.name,
            email: u.email,
            phone: u.phone ?? '',
            password: '',
            password_confirmation: '',
            branch_id: u.branch_id ? String(u.branch_id) : '',
            roles: u.roles.map((r) => r.id),
            is_active: u.is_active,
        });
        setOpen(true);
    };
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/admin/users/${editing.id}`, opts);
        else form.post('/admin/users', opts);
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Pengguna', href: '/admin/users' }]}>
            <Head title="Pengguna" />
            <PageHeader
                icon={Users}
                title="Pengguna"
                description="Kelola akun tim dan perannya. Setiap peran menentukan menu & tindakan yang boleh dilakukan."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href="/admin/roles">
                                <ShieldCheck /> Role & hak akses
                            </Link>
                        </Button>
                        {can.manage && (
                            <Button onClick={openCreate}>
                                <Plus /> Tambah pengguna
                            </Button>
                        )}
                    </>
                }
            />
            <Panel>
                <div className="border-b p-3">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Cari nama atau email…" />
                </div>
                {users.data.length === 0 ? (
                    <EmptyState icon={Users} title="Tidak ada pengguna" />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nama</TableHead>
                                <TableHead>Role</TableHead>
                                <TableHead className="hidden md:table-cell">Cabang</TableHead>
                                <TableHead className="hidden lg:table-cell">Login terakhir</TableHead>
                                <TableHead>Status</TableHead>
                                {can.manage && <TableHead className="w-24 text-right">Aksi</TableHead>}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {users.data.map((u) => (
                                <TableRow key={u.id}>
                                    <TableCell>
                                        <div className="font-medium">{u.name}</div>
                                        <div className="text-muted-foreground text-xs">{u.email}</div>
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {u.roles.map((r) => (
                                                <Badge key={r.id} variant="secondary">
                                                    {r.label}
                                                </Badge>
                                            ))}
                                            {u.two_factor && (
                                                <Badge variant="outline" className="text-success border-success/30">
                                                    2FA
                                                </Badge>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell className="hidden md:table-cell">{u.branch ?? 'Semua'}</TableCell>
                                    <TableCell className="hidden text-sm lg:table-cell">
                                        {u.last_login_at ? relativeTime(u.last_login_at) : 'Belum pernah'}
                                        {u.last_login_ip && <div className="text-muted-foreground text-xs">{u.last_login_ip}</div>}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge active={u.is_active} />
                                    </TableCell>
                                    {can.manage && (
                                        <TableCell className="text-right">
                                            {u.two_factor && (
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8"
                                                    title="Reset 2FA"
                                                    onClick={() => setReset2fa(u)}
                                                >
                                                    <KeyRound />
                                                </Button>
                                            )}
                                            <Button variant="ghost" size="icon" className="size-8" onClick={() => openEdit(u)} aria-label="Ubah">
                                                <Pencil />
                                            </Button>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={users} />
            </Panel>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-lg">
                    <form onSubmit={submit} className="flex h-full flex-col">
                        <SheetHeader className="border-b">
                            <SheetTitle>{editing ? 'Ubah pengguna' : 'Tambah pengguna'}</SheetTitle>
                            <SheetDescription>
                                {editing
                                    ? 'Kosongkan password bila tidak ingin mengganti.'
                                    : 'Berikan email & password awal kepada pengguna. Minta mereka menggantinya setelah login.'}
                            </SheetDescription>
                        </SheetHeader>
                        <div className="grid flex-1 content-start gap-4 p-4">
                            <Field label="Nama lengkap" required error={form.errors.name}>
                                <Input
                                    className="h-9"
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    placeholder="Contoh: Siti Aminah"
                                />
                            </Field>
                            <Field label="Email (untuk login)" required error={form.errors.email}>
                                <Input
                                    className="h-9"
                                    type="email"
                                    value={form.data.email}
                                    onChange={(e) => form.setData('email', e.target.value)}
                                    placeholder="siti@toko.com"
                                />
                            </Field>
                            <Field label="No. HP" error={form.errors.phone}>
                                <Input className="h-9" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} />
                            </Field>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Password" required={!editing} error={form.errors.password} help="Min. 8 karakter, huruf & angka">
                                    <Input
                                        className="h-9"
                                        type="password"
                                        autoComplete="new-password"
                                        value={form.data.password}
                                        onChange={(e) => form.setData('password', e.target.value)}
                                    />
                                </Field>
                                <Field label="Ulangi password" required={!editing} error={form.errors.password_confirmation}>
                                    <Input
                                        className="h-9"
                                        type="password"
                                        autoComplete="new-password"
                                        value={form.data.password_confirmation}
                                        onChange={(e) => form.setData('password_confirmation', e.target.value)}
                                    />
                                </Field>
                            </div>
                            <Field label="Cabang" error={form.errors.branch_id} help="Kosongkan bila boleh mengakses semua cabang">
                                <SelectInput
                                    value={form.data.branch_id}
                                    onChange={(v) => form.setData('branch_id', v)}
                                    options={branches}
                                    allowEmpty
                                    emptyLabel="Semua cabang"
                                />
                            </Field>
                            <Field label="Role / peran" required error={form.errors.roles ?? (form.errors as Record<string, string>)['roles.0']}>
                                <div className="grid gap-3">
                                    {(
                                        [
                                            ['kasir', 'Area kasir', 'Hanya layar kasir: login langsung ke kasir, sidebar khusus kasir.'],
                                            [
                                                'admin',
                                                'Back office',
                                                'Pengelolaan toko: stok, pembelian, keuangan, laporan. Layar kasir dibuka dari menu Penjualan bila punya akses kasir.',
                                            ],
                                        ] as const
                                    ).map(([area, title, hint]) => (
                                        <div key={area} className="grid gap-2">
                                            <div>
                                                <div className="text-sm font-semibold">{title}</div>
                                                <div className="text-muted-foreground text-xs">{hint}</div>
                                            </div>
                                            {roles
                                                .filter((r) => r.area === area)
                                                .map((r) => (
                                                    <label
                                                        key={r.id}
                                                        className="hover:bg-muted/50 flex cursor-pointer items-start gap-3 rounded-lg border p-3"
                                                    >
                                                        <Checkbox
                                                            checked={form.data.roles.includes(r.id)}
                                                            onCheckedChange={(v) =>
                                                                form.setData(
                                                                    'roles',
                                                                    v ? [...form.data.roles, r.id] : form.data.roles.filter((x) => x !== r.id),
                                                                )
                                                            }
                                                            className="mt-0.5"
                                                        />
                                                        <span>
                                                            <span className="block text-sm font-medium">{r.label}</span>
                                                            <span className="text-muted-foreground block text-xs">{r.description}</span>
                                                        </span>
                                                    </label>
                                                ))}
                                        </div>
                                    ))}
                                </div>
                                {roles.some((r) => r.area === 'kasir' && form.data.roles.includes(r.id)) &&
                                    roles.some((r) => r.area === 'admin' && form.data.roles.includes(r.id)) && (
                                        <p className="text-warning mt-2 text-xs">
                                            Peran kasir & back office dipilih bersamaan: pengguna masuk sebagai back office dan hanya melihat sidebar
                                            back office.
                                        </p>
                                    )}
                            </Field>
                            <SwitchField
                                label="Akun aktif"
                                help="Akun nonaktif langsung dikeluarkan dari semua perangkat."
                                checked={form.data.is_active}
                                onChange={(v) => form.setData('is_active', v)}
                            />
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
                open={!!reset2fa}
                onOpenChange={(v) => !v && setReset2fa(null)}
                title="Reset verifikasi 2 langkah?"
                description={`${reset2fa?.name} akan bisa login hanya dengan password, lalu perlu mengaktifkan 2FA lagi. Lakukan hanya jika pengguna kehilangan HP-nya.`}
                confirmLabel="Reset 2FA"
                destructive
                onConfirm={() =>
                    router.post(`/admin/users/${reset2fa!.id}/reset-2fa`, {}, { preserveScroll: true, onFinish: () => setReset2fa(null) })
                }
            />
        </AppLayout>
    );
}
