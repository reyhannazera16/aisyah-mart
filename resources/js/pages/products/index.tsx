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
    useFilters,
} from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { number, percent, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ImageOff, Package, Plus } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    sku: string;
    name: string;
    type: string;
    image_url: string | null;
    category: string | null;
    brand: string | null;
    unit: string | null;
    barcode: string | null;
    selling_price: string;
    current_cost: string | null;
    margin_percent: number | null;
    min_stock: string;
    stock: string | null;
    variants_count: number;
    is_active: boolean;
}

interface Props {
    products: Paginated<Row>;
    filters: { q: string; category_id: string; brand_id: string; type: string; status: string };
    options: { categories: Option[]; brands: Option[]; types: Option[] };
    can: { create: boolean; update: boolean; delete: boolean; view_cost: boolean; update_price: boolean };
    total: number;
}

const typeLabel: Record<string, string> = { goods: 'Barang', service: 'Jasa', bundle: 'Paket', raw_material: 'Bahan baku' };

export default function ProductsIndex({ products, filters, options, can, total }: Props) {
    const [f, setF] = useFilters(filters);
    const [selected, setSelected] = useState<number[]>([]);
    const [allMatching, setAllMatching] = useState(false);
    const [bulkOpen, setBulkOpen] = useState(false);
    const bulk = useForm({ action: 'category', category_id: '', brand_id: '', price_mode: 'percent', price_value: '', rounding: '100' });
    const pageIds = products.data.map((p) => p.id);
    const allOnPage = pageIds.length > 0 && pageIds.every((id) => selected.includes(id));
    const toggle = (id: number) => (setAllMatching(false), setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id])));
    const count = allMatching ? total : selected.length;
    const runBulk = () => {
        bulk.transform((x) => ({ ...x, scope: allMatching ? 'filter' : 'ids', ids: selected, filters: f }));
        bulk.post('/products-bulk', { preserveScroll: true, onSuccess: () => (setBulkOpen(false), setSelected([]), setAllMatching(false)) });
    };
    const actions: Option[] = [
        { value: 'category', label: 'Pindah kategori' },
        { value: 'brand', label: 'Ganti merek' },
        ...(can.update_price ? [{ value: 'price', label: 'Ubah harga jual' }] : []),
        { value: 'activate', label: 'Aktifkan' },
        { value: 'deactivate', label: 'Nonaktifkan' },
        { value: 'pos_show', label: 'Tampilkan di kasir' },
        { value: 'pos_hide', label: 'Sembunyikan dari kasir' },
    ];

    return (
        <AppLayout breadcrumbs={[{ title: 'Produk', href: '/products' }]}>
            <Head title="Produk" />
            <PageHeader
                icon={Package}
                title="Produk"
                description="Semua barang & jasa yang Anda jual atau beli. Stok dihitung otomatis dari histori barang masuk dan keluar."
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/products/create">
                                <Plus /> Tambah produk
                            </Link>
                        </Button>
                    )
                }
            />

            <Panel>
                <div className="flex flex-col gap-2 border-b p-3 lg:flex-row lg:flex-wrap">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Cari nama, SKU, atau scan barcode…" className="lg:w-80" />
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:flex">
                        <SelectInput
                            className="lg:w-44"
                            value={f.category_id}
                            onChange={(category_id) => setF({ category_id })}
                            options={options.categories}
                            allowEmpty
                            emptyLabel="Semua kategori"
                            placeholder="Kategori"
                        />
                        <SelectInput
                            className="lg:w-40"
                            value={f.brand_id}
                            onChange={(brand_id) => setF({ brand_id })}
                            options={options.brands}
                            allowEmpty
                            emptyLabel="Semua merek"
                            placeholder="Merek"
                        />
                        <SelectInput
                            className="lg:w-36"
                            value={f.type}
                            onChange={(type) => setF({ type })}
                            options={options.types}
                            allowEmpty
                            emptyLabel="Semua tipe"
                            placeholder="Tipe"
                        />
                        <SelectInput
                            className="lg:w-36"
                            value={f.status}
                            onChange={(status) => setF({ status })}
                            options={[
                                { value: 'active', label: 'Aktif' },
                                { value: 'inactive', label: 'Nonaktif' },
                                { value: 'all', label: 'Semua status' },
                            ]}
                        />
                    </div>
                </div>

                {can.update && count > 0 && (
                    <div className="bg-accent/50 flex flex-wrap items-center gap-2 border-b px-3 py-2 text-sm">
                        <span className="font-medium">{count} produk dipilih</span>
                        {allOnPage && !allMatching && total > pageIds.length && (
                            <button type="button" className="text-primary hover:underline" onClick={() => setAllMatching(true)}>
                                Pilih semua {total} produk sesuai filter
                            </button>
                        )}
                        <Button size="sm" className="ml-auto" onClick={() => (bulk.clearErrors(), setBulkOpen(true))}>
                            Aksi massal
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => (setSelected([]), setAllMatching(false))}>
                            Batal pilih
                        </Button>
                    </div>
                )}
                {products.data.length === 0 ? (
                    <EmptyState
                        icon={Package}
                        title={f.q || f.category_id || f.brand_id ? 'Tidak ada produk yang cocok' : 'Belum ada produk'}
                        description={
                            f.q
                                ? 'Coba kata kunci lain atau periksa filter.'
                                : 'Tambahkan produk pertama Anda, lengkap dengan barcode, satuan, dan harga jual.'
                        }
                        action={
                            can.create &&
                            !f.q && (
                                <Button asChild>
                                    <Link href="/products/create">
                                        <Plus /> Tambah produk
                                    </Link>
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {can.update && (
                                    <TableHead className="w-8">
                                        <Checkbox
                                            checked={allOnPage}
                                            onCheckedChange={(v) => (
                                                setAllMatching(false),
                                                setSelected(
                                                    v ? [...new Set([...selected, ...pageIds])] : selected.filter((id) => !pageIds.includes(id)),
                                                )
                                            )}
                                            aria-label="Pilih semua di halaman ini"
                                        />
                                    </TableHead>
                                )}
                                <TableHead>Produk</TableHead>
                                <TableHead className="hidden md:table-cell">Kategori</TableHead>
                                {can.view_cost && <TableHead className="hidden text-right lg:table-cell">HPP</TableHead>}
                                <TableHead className="text-right">Harga Jual</TableHead>
                                {can.view_cost && <TableHead className="hidden text-right lg:table-cell">Margin</TableHead>}
                                <TableHead className="text-right">Stok</TableHead>
                                <TableHead className="hidden sm:table-cell">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {products.data.map((p) => {
                                const low = p.stock !== null && Number(p.min_stock) > 0 && Number(p.stock) <= Number(p.min_stock);
                                return (
                                    <TableRow key={p.id} className="cursor-pointer" onClick={() => router.visit(`/products/${p.id}`)}>
                                        {can.update && (
                                            <TableCell onClick={(e) => e.stopPropagation()}>
                                                <Checkbox
                                                    checked={allMatching || selected.includes(p.id)}
                                                    onCheckedChange={() => toggle(p.id)}
                                                    aria-label={`Pilih ${p.name}`}
                                                />
                                            </TableCell>
                                        )}
                                        <TableCell>
                                            <div className="flex items-center gap-3">
                                                <div className="bg-muted flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-md">
                                                    {p.image_url ? (
                                                        <img src={p.image_url} alt="" className="size-full object-cover" loading="lazy" />
                                                    ) : (
                                                        <ImageOff className="text-muted-foreground size-4" />
                                                    )}
                                                </div>
                                                <div className="min-w-0">
                                                    <Link
                                                        href={`/products/${p.id}`}
                                                        className="hover:text-primary line-clamp-1 font-medium"
                                                        onClick={(e) => e.stopPropagation()}
                                                    >
                                                        {p.name}
                                                    </Link>
                                                    <div className="text-muted-foreground flex flex-wrap gap-x-2 text-xs">
                                                        <span className="font-mono">{p.sku}</span>
                                                        {p.barcode && p.barcode !== p.sku && <span className="font-mono">· {p.barcode}</span>}
                                                        {p.type !== 'goods' && <span>· {typeLabel[p.type]}</span>}
                                                        {p.variants_count > 0 && <span className="text-primary">· {p.variants_count} varian</span>}
                                                    </div>
                                                </div>
                                            </div>
                                        </TableCell>
                                        <TableCell className="hidden md:table-cell">
                                            <div className="text-sm">{p.category ?? '—'}</div>
                                            {p.brand && <div className="text-muted-foreground text-xs">{p.brand}</div>}
                                        </TableCell>
                                        {can.view_cost && (
                                            <TableCell className="tabular hidden text-right lg:table-cell">{rupiah(p.current_cost)}</TableCell>
                                        )}
                                        <TableCell className="tabular text-right font-medium">{rupiah(p.selling_price)}</TableCell>
                                        {can.view_cost && (
                                            <TableCell
                                                className={cn(
                                                    'tabular hidden text-right lg:table-cell',
                                                    p.margin_percent !== null && p.margin_percent < 0 && 'text-destructive',
                                                )}
                                            >
                                                {percent(p.margin_percent)}
                                            </TableCell>
                                        )}
                                        <TableCell className={cn('tabular text-right', low && 'text-warning font-medium')}>
                                            {p.type === 'service' || p.type === 'bundle'
                                                ? '—'
                                                : p.stock === null
                                                  ? '—'
                                                  : `${number(p.stock)} ${p.unit ?? ''}`}
                                        </TableCell>
                                        <TableCell className="hidden sm:table-cell">
                                            <StatusBadge active={p.is_active} />
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={products} />
            </Panel>
            <ConfirmDialog
                open={bulkOpen}
                onOpenChange={setBulkOpen}
                title={`Aksi massal untuk ${count} produk`}
                description="Perubahan dicatat di riwayat audit. Varian ikut induknya (kecuali harga)."
                confirmLabel="Terapkan"
                processing={bulk.processing}
                onConfirm={runBulk}
            >
                <div className="grid gap-3">
                    <Field label="Aksi">
                        <SelectInput value={bulk.data.action} onChange={(v) => bulk.setData('action', v)} options={actions} />
                    </Field>
                    {bulk.data.action === 'category' && (
                        <Field label="Kategori tujuan" required error={bulk.errors.category_id}>
                            <SelectInput
                                value={bulk.data.category_id}
                                onChange={(v) => bulk.setData('category_id', v)}
                                options={options.categories}
                            />
                        </Field>
                    )}
                    {bulk.data.action === 'brand' && (
                        <Field label="Merek" help="Kosongkan untuk menghapus merek">
                            <SelectInput
                                value={bulk.data.brand_id}
                                onChange={(v) => bulk.setData('brand_id', v)}
                                options={options.brands}
                                allowEmpty
                            />
                        </Field>
                    )}
                    {bulk.data.action === 'price' && (
                        <>
                            <Field label="Cara ubah">
                                <SelectInput
                                    value={bulk.data.price_mode}
                                    onChange={(v) => bulk.setData('price_mode', v)}
                                    options={[
                                        { value: 'percent', label: 'Naik/turun persen (mis. 10 atau -5)' },
                                        { value: 'amount', label: 'Tambah/kurang rupiah (mis. 500 atau -500)' },
                                        { value: 'set', label: 'Samakan ke harga tertentu' },
                                    ]}
                                />
                            </Field>
                            <Field label={bulk.data.price_mode === 'percent' ? 'Persen' : 'Nilai (Rp)'} required error={bulk.errors.price_value}>
                                {bulk.data.price_mode === 'set' ? (
                                    <MoneyInput value={bulk.data.price_value} onChange={(v) => bulk.setData('price_value', v)} />
                                ) : (
                                    <Input
                                        type="number"
                                        step="any"
                                        value={bulk.data.price_value}
                                        onChange={(e) => bulk.setData('price_value', e.target.value)}
                                    />
                                )}
                            </Field>
                            <Field label="Bulatkan ke atas">
                                <SelectInput
                                    value={bulk.data.rounding}
                                    onChange={(v) => bulk.setData('rounding', v)}
                                    options={[
                                        { value: '0', label: 'Tidak dibulatkan' },
                                        { value: '100', label: 'Kelipatan Rp100' },
                                        { value: '500', label: 'Kelipatan Rp500' },
                                        { value: '1000', label: 'Kelipatan Rp1.000' },
                                    ]}
                                />
                            </Field>
                            <p className="text-muted-foreground text-xs">
                                Mengubah harga jual utama. Harga per satuan lain & level harga tidak berubah.
                            </p>
                        </>
                    )}
                    {Object.values(bulk.errors)[0] && <p className="text-destructive text-xs">{Object.values(bulk.errors)[0]}</p>}
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
