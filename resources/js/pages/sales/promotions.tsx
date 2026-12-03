import {
    ConfirmDialog,
    EmptyState,
    Field,
    MoneyInput,
    PageHeader,
    Pagination,
    Panel,
    SelectInput,
    StatusBadge,
    SwitchField,
} from '@/components/app/page';
import { ProductPicker } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Pencil, Plus, Tag, Trash2, X } from 'lucide-react';
import { useState } from 'react';

interface Promo {
    id: number;
    code: string;
    name: string;
    type: 'percent' | 'amount' | 'buy_x_get_y';
    value: string;
    buy_qty: string | null;
    free_qty: string | null;
    min_qty: string;
    scope: string;
    product_ids: number[] | null;
    category_ids: number[] | null;
    branch_id: number | null;
    starts_at: string | null;
    ends_at: string | null;
    priority: number;
    is_active: boolean;
    products: Option[];
    running: boolean;
}

export default function Promotions({
    promotions,
    categories,
    branches,
    can,
}: {
    promotions: Paginated<Promo>;
    categories: Option[];
    branches: Option[];
    can: { manage: boolean };
}) {
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Promo | null>(null);
    const [del, setDel] = useState<Promo | null>(null);
    const [products, setProducts] = useState<Option[]>([]);
    const blank = {
        code: '',
        name: '',
        type: 'percent',
        value: '',
        buy_qty: '',
        free_qty: '',
        min_qty: '1',
        scope: 'products',
        product_ids: [] as string[],
        category_ids: [] as string[],
        branch_id: '',
        starts_at: '',
        ends_at: '',
        priority: '1',
        is_active: true as boolean,
    };
    const form = useForm(blank);
    const d = form.data;

    const edit = (p: Promo | null) => {
        setEditing(p);
        form.clearErrors();
        setProducts(p?.products ?? []);
        form.setData(
            p
                ? {
                      code: p.code,
                      name: p.name,
                      type: p.type,
                      value: String(Number(p.value)),
                      buy_qty: p.buy_qty ? String(Number(p.buy_qty)) : '',
                      free_qty: p.free_qty ? String(Number(p.free_qty)) : '',
                      min_qty: String(Number(p.min_qty)),
                      scope: p.scope,
                      product_ids: (p.product_ids ?? []).map(String),
                      category_ids: (p.category_ids ?? []).map(String),
                      branch_id: p.branch_id ? String(p.branch_id) : '',
                      starts_at: p.starts_at?.slice(0, 16) ?? '',
                      ends_at: p.ends_at?.slice(0, 16) ?? '',
                      priority: String(p.priority),
                      is_active: p.is_active,
                  }
                : blank,
        );
        setOpen(true);
    };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/promotions/${editing.id}`, opts);
        else form.post('/promotions', opts);
    };
    const describe = (p: Promo) =>
        p.type === 'percent'
            ? `Diskon ${Number(p.value)}%`
            : p.type === 'amount'
              ? `Potongan ${rupiah(p.value)}/unit`
              : `Beli ${Number(p.buy_qty)} gratis ${Number(p.free_qty)}`;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title: 'Promosi', href: '/promotions' },
            ]}
        >
            <Head title="Promosi" />
            <PageHeader
                icon={Tag}
                title="Promosi"
                description="Diskon persen, potongan harga, atau beli X gratis Y. Promo aktif otomatis diterapkan di kasir & invoice; bila beberapa promo cocok, prioritas terkecil yang dipakai."
                actions={
                    can.manage && (
                        <Button onClick={() => edit(null)}>
                            <Plus /> Buat promo
                        </Button>
                    )
                }
            />
            <Panel>
                {promotions.data.length === 0 ? (
                    <EmptyState
                        icon={Tag}
                        title="Belum ada promo"
                        action={
                            can.manage && (
                                <Button onClick={() => edit(null)}>
                                    <Plus /> Buat promo
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Promo</TableHead>
                                <TableHead>Aturan</TableHead>
                                <TableHead>Berlaku untuk</TableHead>
                                <TableHead>Periode</TableHead>
                                <TableHead>Status</TableHead>
                                {can.manage && <TableHead className="w-24" />}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {promotions.data.map((p) => (
                                <TableRow key={p.id}>
                                    <TableCell>
                                        <div className="font-medium">{p.name}</div>
                                        <div className="text-muted-foreground font-mono text-xs">
                                            {p.code} · prioritas {p.priority}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {describe(p)}
                                        {Number(p.min_qty) > 1 && <div className="text-muted-foreground text-xs">min. {Number(p.min_qty)}</div>}
                                    </TableCell>
                                    <TableCell className="max-w-xs text-sm">
                                        {p.scope === 'all'
                                            ? 'Semua produk'
                                            : p.scope === 'categories'
                                              ? `${p.category_ids?.length} kategori`
                                              : p.products.map((x) => x.label).join(', ')}
                                    </TableCell>
                                    <TableCell className="text-xs">
                                        {p.starts_at ? date(p.starts_at, 'short') : 'Sekarang'} –{' '}
                                        {p.ends_at ? date(p.ends_at, 'short') : 'tanpa batas'}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge active={p.running} labels={['Berjalan', p.is_active ? 'Di luar periode' : 'Nonaktif']} />
                                    </TableCell>
                                    {can.manage && (
                                        <TableCell className="text-right">
                                            <Button variant="ghost" size="icon" className="size-8" onClick={() => edit(p)}>
                                                <Pencil />
                                            </Button>
                                            <Button variant="ghost" size="icon" className="text-destructive size-8" onClick={() => setDel(p)}>
                                                <Trash2 />
                                            </Button>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={promotions} />
            </Panel>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-lg">
                    <SheetHeader className="border-b">
                        <SheetTitle>{editing ? 'Ubah promo' : 'Buat promo'}</SheetTitle>
                        <SheetDescription>Promo berlaku otomatis selama aktif dan dalam periode.</SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 p-4">
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Kode" required error={form.errors.code}>
                                <Input
                                    className="h-9"
                                    value={d.code}
                                    onChange={(e) => form.setData('code', e.target.value.toUpperCase())}
                                    placeholder="PROMO11"
                                />
                            </Field>
                            <Field label="Prioritas" error={form.errors.priority} tip="Angka kecil = didahulukan bila ada beberapa promo cocok.">
                                <Input
                                    className="h-9"
                                    type="number"
                                    min={1}
                                    value={d.priority}
                                    onChange={(e) => form.setData('priority', e.target.value)}
                                />
                            </Field>
                        </div>
                        <Field label="Nama promo" required error={form.errors.name}>
                            <Input
                                className="h-9"
                                value={d.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="Diskon akhir bulan"
                            />
                        </Field>
                        <Field label="Jenis" required>
                            <SelectInput
                                value={d.type}
                                onChange={(v) => form.setData('type', v)}
                                options={[
                                    { value: 'percent', label: 'Diskon persen (%)' },
                                    { value: 'amount', label: 'Potongan rupiah per unit' },
                                    { value: 'buy_x_get_y', label: 'Beli X gratis Y' },
                                ]}
                            />
                        </Field>
                        {d.type === 'buy_x_get_y' ? (
                            <div className="grid grid-cols-2 gap-3">
                                <Field label="Beli (X)" required error={form.errors.buy_qty}>
                                    <Input
                                        className="h-9"
                                        type="number"
                                        min={1}
                                        value={d.buy_qty}
                                        onChange={(e) => form.setData('buy_qty', e.target.value)}
                                    />
                                </Field>
                                <Field label="Gratis (Y)" required error={form.errors.free_qty}>
                                    <Input
                                        className="h-9"
                                        type="number"
                                        min={1}
                                        value={d.free_qty}
                                        onChange={(e) => form.setData('free_qty', e.target.value)}
                                    />
                                </Field>
                            </div>
                        ) : d.type === 'percent' ? (
                            <Field label="Diskon (%)" required error={form.errors.value}>
                                <Input
                                    className="h-9"
                                    type="number"
                                    min={0}
                                    max={100}
                                    value={d.value}
                                    onChange={(e) => form.setData('value', e.target.value)}
                                />
                            </Field>
                        ) : (
                            <Field label="Potongan per unit" required error={form.errors.value}>
                                <MoneyInput value={d.value} onChange={(v) => form.setData('value', v)} />
                            </Field>
                        )}
                        <Field label="Minimal qty" help="Promo berlaku bila jumlah beli minimal sebanyak ini">
                            <Input
                                className="h-9"
                                type="number"
                                min={1}
                                value={d.min_qty}
                                onChange={(e) => form.setData('min_qty', e.target.value)}
                            />
                        </Field>
                        <Field label="Berlaku untuk">
                            <SelectInput
                                value={d.scope}
                                onChange={(v) => form.setData('scope', v)}
                                options={[
                                    { value: 'products', label: 'Produk tertentu' },
                                    { value: 'categories', label: 'Kategori tertentu' },
                                    { value: 'all', label: 'Semua produk' },
                                ]}
                            />
                        </Field>
                        {d.scope === 'products' && (
                            <Field label="Produk" error={form.errors.product_ids}>
                                <div className="flex flex-wrap gap-1">
                                    {products.map((p) => (
                                        <span key={p.value} className="bg-accent inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs">
                                            {p.label}
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setProducts(products.filter((x) => x.value !== p.value));
                                                    form.setData(
                                                        'product_ids',
                                                        d.product_ids.filter((x) => x !== p.value),
                                                    );
                                                }}
                                            >
                                                <X className="size-3" />
                                            </button>
                                        </span>
                                    ))}
                                </div>
                                <ProductPicker
                                    exclude={d.product_ids}
                                    label="Tambah produk"
                                    onPick={(p) => {
                                        setProducts([...products, { value: String(p.id), label: p.name }]);
                                        form.setData('product_ids', [...d.product_ids, String(p.id)]);
                                    }}
                                />
                            </Field>
                        )}
                        {d.scope === 'categories' && (
                            <Field label="Kategori" error={form.errors.category_ids}>
                                <div className="grid max-h-40 gap-1 overflow-y-auto rounded-md border p-2">
                                    {categories.map((c) => (
                                        <label key={c.value} className="flex items-center gap-2 text-sm">
                                            <input
                                                type="checkbox"
                                                checked={d.category_ids.includes(c.value)}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'category_ids',
                                                        e.target.checked ? [...d.category_ids, c.value] : d.category_ids.filter((x) => x !== c.value),
                                                    )
                                                }
                                            />
                                            {c.label}
                                        </label>
                                    ))}
                                </div>
                            </Field>
                        )}
                        {branches.length > 1 && (
                            <Field label="Cabang">
                                <SelectInput
                                    value={d.branch_id}
                                    onChange={(v) => form.setData('branch_id', v)}
                                    options={branches}
                                    allowEmpty
                                    emptyLabel="Semua cabang"
                                />
                            </Field>
                        )}
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Mulai" error={form.errors.starts_at}>
                                <Input
                                    type="datetime-local"
                                    className="h-9"
                                    value={d.starts_at}
                                    onChange={(e) => form.setData('starts_at', e.target.value)}
                                />
                            </Field>
                            <Field label="Berakhir" error={form.errors.ends_at}>
                                <Input
                                    type="datetime-local"
                                    className="h-9"
                                    value={d.ends_at}
                                    onChange={(e) => form.setData('ends_at', e.target.value)}
                                />
                            </Field>
                        </div>
                        <SwitchField label="Aktif" checked={d.is_active} onChange={(v) => form.setData('is_active', v)} />
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setOpen(false)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={save}>
                            Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
            <ConfirmDialog
                open={!!del}
                onOpenChange={(v) => !v && setDel(null)}
                title="Hapus promo?"
                description="Promo yang pernah dipakai hanya akan dinonaktifkan."
                confirmLabel="Hapus"
                destructive
                onConfirm={() => router.delete(`/promotions/${del!.id}`, { onFinish: () => setDel(null) })}
            />
        </AppLayout>
    );
}
