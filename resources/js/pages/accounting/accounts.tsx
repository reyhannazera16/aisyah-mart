import { Field, PageHeader, Panel, SelectInput, StatusBadge, SwitchField } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { BookMarked, Lock, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';

interface Acc {
    id: number;
    code: string;
    name: string;
    type: string;
    type_label: string;
    normal_balance: string;
    parent_id: number | null;
    system_key: string | null;
    is_postable: boolean;
    is_active: boolean;
    balance: string;
}

export default function Accounts({ accounts, types, can }: { accounts: Acc[]; types: Option[]; can: { manage: boolean } }) {
    const [edit, setEdit] = useState<Acc | null | 'new'>(null);
    const form = useForm({ code: '', name: '', type: 'expense', parent_id: '', is_active: true as boolean });
    const groups = accounts.filter((a) => !a.is_postable);
    const open = (a: Acc | 'new') => {
        setEdit(a);
        form.clearErrors();
        form.setData(
            a === 'new'
                ? { code: '', name: '', type: 'expense', parent_id: '', is_active: true }
                : { code: a.code, name: a.name, type: a.type, parent_id: a.parent_id ? String(a.parent_id) : '', is_active: a.is_active },
        );
    };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setEdit(null) };
        if (edit === 'new') form.post('/accounting/accounts', opts);
        else if (edit) {
            // jenis akun tidak boleh diubah setelah dibuat → tidak dikirim
            form.transform((data) => ({ code: data.code, name: data.name, parent_id: data.parent_id, is_active: data.is_active }) as typeof data);
            form.put(`/accounting/accounts/${edit.id}`, opts);
        }
    };
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Bagan akun', href: '#' },
            ]}
        >
            <Head title="Bagan akun" />
            <PageHeader
                icon={BookMarked}
                title="Bagan akun (COA)"
                description="Daftar akun yang dipakai jurnal. Akun bertanda gembok dipakai pencatatan otomatis — nama & kodenya boleh diubah, fungsinya tetap."
                actions={
                    can.manage && (
                        <Button onClick={() => open('new')}>
                            <Plus /> Tambah akun
                        </Button>
                    )
                }
            />
            <Panel>
                <table className="w-full text-sm">
                    <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                        <tr>
                            <th className="px-4 py-2 text-left">Akun</th>
                            <th className="hidden px-4 py-2 text-left md:table-cell">Jenis</th>
                            <th className="px-4 py-2 text-right">Saldo</th>
                            <th className="hidden px-4 py-2 sm:table-cell">Status</th>
                            {can.manage && <th className="w-12" />}
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {accounts.map((a) => (
                            <tr key={a.id} className={cn(!a.is_postable && 'bg-muted/30 font-semibold')}>
                                <td className={cn('px-4 py-2', a.parent_id && 'pl-8')}>
                                    {a.is_postable ? (
                                        <Link className="hover:text-primary" href={`/accounting/ledger?account_id=${a.id}`}>
                                            {a.code} · {a.name}
                                        </Link>
                                    ) : (
                                        `${a.code} · ${a.name}`
                                    )}
                                    {a.system_key && a.is_postable && <Lock className="text-muted-foreground ml-1 inline size-3" />}
                                </td>
                                <td className="text-muted-foreground hidden px-4 py-2 md:table-cell">{a.type_label}</td>
                                <td className="tabular px-4 py-2 text-right">{a.is_postable ? rupiah(a.balance) : ''}</td>
                                <td className="hidden px-4 py-2 sm:table-cell">{a.is_postable && <StatusBadge active={a.is_active} />}</td>
                                {can.manage && (
                                    <td className="px-2">
                                        {a.is_postable && (
                                            <Button variant="ghost" size="icon" className="size-8" onClick={() => open(a)}>
                                                <Pencil />
                                            </Button>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Panel>
            <Dialog open={!!edit} onOpenChange={(o) => !o && setEdit(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{edit === 'new' ? 'Tambah akun' : 'Ubah akun'}</DialogTitle>
                        <DialogDescription>Kode menentukan urutan di laporan.</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-3">
                        <div className="grid grid-cols-[120px_1fr] gap-3">
                            <Field label="Kode" required error={form.errors.code}>
                                <Input
                                    className="h-9"
                                    value={form.data.code}
                                    onChange={(e) => form.setData('code', e.target.value)}
                                    placeholder="6960"
                                />
                            </Field>
                            <Field label="Nama" required error={form.errors.name}>
                                <Input
                                    className="h-9"
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    placeholder="Beban kebersihan"
                                />
                            </Field>
                        </div>
                        {edit === 'new' && (
                            <Field label="Jenis" required error={form.errors.type}>
                                <SelectInput value={form.data.type} onChange={(v) => form.setData('type', v)} options={types} />
                            </Field>
                        )}
                        <Field label="Kelompok">
                            <SelectInput
                                value={form.data.parent_id}
                                onChange={(v) => form.setData('parent_id', v)}
                                options={groups.map((g) => ({ value: String(g.id), label: `${g.code} · ${g.name}` }))}
                                allowEmpty
                            />
                        </Field>
                        <SwitchField label="Aktif" checked={form.data.is_active} onChange={(v) => form.setData('is_active', v)} />
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setEdit(null)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={save}>
                            Simpan
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
