import { Field, InfoTip, MoneyInput, PageHeader, Panel, SelectInput, SwitchField } from '@/components/app/page';
import { ProductPicker } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { percent, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, ImagePlus, Layers, LoaderCircle, Package, Plus, Trash2, Wand2 } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';

type UnitRow = {
    unit_id: string;
    conversion: string;
    barcode: string;
    selling_price: string;
    is_default_sale: boolean;
    is_default_purchase: boolean;
};
type PriceRow = { unit_id: string; price_level_id: string; min_qty: string; price: string; discount: string };
type SupplierRow = { supplier_id: string; supplier_sku: string; last_price: string; lead_time_days: string; is_primary: boolean };
type BundleRow = { component_id: string; label: string; qty: string };
type VariantRow = { id?: number; variant_name: string; sku: string; barcode: string; selling_price: string; purchase_price: string };

interface ProductData {
    id: number;
    sku: string;
    name: string;
    type: string;
    category_id: number | null;
    brand_id: number | null;
    base_unit_id: number;
    description: string | null;
    image_url: string | null;
    last_purchase_price: string;
    current_cost: string;
    selling_price: string;
    min_stock: string;
    max_stock: string;
    rack_location: string | null;
    track_stock: boolean;
    container_product_id?: number | null;
    container_label?: string | null;
    is_purchasable: boolean;
    is_sellable: boolean;
    show_in_pos: boolean;
    use_serial: boolean;
    purchase_tax_rate: string;
    sales_tax_rate: string;
    is_active: boolean;
    units: {
        unit_id: number;
        conversion: string;
        barcode: string | null;
        selling_price: string;
        is_base: boolean;
        is_default_sale: boolean;
        is_default_purchase: boolean;
    }[];
    prices: { unit_id: number; price_level_id: number; min_qty: string; price: string; discount: string }[];
    suppliers: { supplier_id: number; supplier_sku: string | null; last_price: string; lead_time_days: number; is_primary: boolean }[];
    bundle_items: { component_id: number; qty: string; component: { sku: string; name: string } }[];
    variants: VariantRow[];
}

interface Props {
    product: ProductData | null;
    options: {
        categories: Option[];
        brands: Option[];
        types: Option[];
        units: Option[];
        price_levels: Option[];
        suppliers: Option[];
        default_tax_rate: number;
    };
    can: { update_price: boolean; view_cost: boolean; serial: boolean };
}

const s = (v: unknown) => (v === null || v === undefined ? '' : String(v));

export default function ProductForm({ product, options, can }: Props) {
    const isEdit = !!product;
    const [preview, setPreview] = useState<string | null>(product?.image_url ?? null);
    const [tab, setTab] = useState('info');
    const [containerLabel, setContainerLabel] = useState(product?.container_label ?? '');

    const form = useForm({
        sku: s(product?.sku),
        name: s(product?.name),
        type: product?.type ?? 'goods',
        category_id: s(product?.category_id),
        brand_id: s(product?.brand_id),
        base_unit_id: s(product?.base_unit_id ?? options.units.find((u) => u.label.startsWith('PCS'))?.value ?? options.units[0]?.value),
        description: s(product?.description),
        image: null as File | null,
        last_purchase_price: s(product?.last_purchase_price),
        selling_price: s(product?.selling_price),
        min_stock: s(product?.min_stock ?? 0),
        max_stock: s(product?.max_stock ?? 0),
        rack_location: s(product?.rack_location),
        track_stock: product?.track_stock ?? true,
        container_product_id: s(product?.container_product_id),
        is_purchasable: product?.is_purchasable ?? true,
        is_sellable: product?.is_sellable ?? true,
        show_in_pos: product?.show_in_pos ?? true,
        use_serial: product?.use_serial ?? false,
        purchase_tax_rate: s(product?.purchase_tax_rate ?? 0),
        sales_tax_rate: s(product?.sales_tax_rate ?? 0),
        is_active: product?.is_active ?? true,
        units: (product?.units ?? []).map((u) => ({
            unit_id: s(u.unit_id),
            conversion: s(u.conversion),
            barcode: s(u.barcode),
            selling_price: s(u.selling_price),
            is_default_sale: u.is_default_sale,
            is_default_purchase: u.is_default_purchase,
        })) as UnitRow[],
        prices: (product?.prices ?? []).map((p) => ({
            unit_id: s(p.unit_id),
            price_level_id: s(p.price_level_id),
            min_qty: s(p.min_qty),
            price: s(p.price),
            discount: s(p.discount),
        })) as PriceRow[],
        suppliers: (product?.suppliers ?? []).map((x) => ({
            supplier_id: s(x.supplier_id),
            supplier_sku: s(x.supplier_sku),
            last_price: s(x.last_price),
            lead_time_days: s(x.lead_time_days),
            is_primary: x.is_primary,
        })) as SupplierRow[],
        bundle_items: (product?.bundle_items ?? []).map((b) => ({
            component_id: s(b.component_id),
            label: `${b.component.name} (${b.component.sku})`,
            qty: s(b.qty),
        })) as BundleRow[],
        variants: (product?.variants ?? []).map((v) => ({
            ...v,
            barcode: s(v.barcode),
            selling_price: s(v.selling_price),
            purchase_price: s(v.purchase_price),
        })) as VariantRow[],
    });
    const d = form.data;

    // Satuan dasar selalu ada di daftar satuan, tidak dapat dihapus
    const unitRows: UnitRow[] = useMemo(() => {
        const rest = d.units.filter((u) => u.unit_id !== d.base_unit_id);
        const base = d.units.find((u) => u.unit_id === d.base_unit_id) ?? {
            unit_id: d.base_unit_id,
            conversion: '1',
            barcode: '',
            selling_price: '',
            is_default_sale: false,
            is_default_purchase: false,
        };
        return [{ ...base, conversion: '1' }, ...rest];
    }, [d.units, d.base_unit_id]);
    const setUnits = (rows: UnitRow[]) => form.setData('units', rows);
    const unitLabel = (id: string) => options.units.find((u) => u.value === id)?.label.split(' — ')[0] ?? '';

    const margin = Number(d.selling_price || 0) - Number(product?.current_cost ?? d.last_purchase_price ?? 0);
    const marginPct = Number(d.selling_price) > 0 ? (margin / Number(d.selling_price)) * 100 : null;
    const isService = d.type === 'service';
    const isBundle = d.type === 'bundle';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => {
            const out: Record<string, unknown> = {};
            Object.entries(data).forEach(([k, v]) => {
                if (Array.isArray(v)) out[k] = JSON.stringify(k === 'units' ? unitRows : v);
                else if (typeof v === 'boolean') out[k] = v ? '1' : '0';
                else if (v === null) return;
                else out[k] = v;
            });
            return out as typeof data;
        });
        const opts = {
            forceFormData: true,
            preserveScroll: true,
            onError: (errs: Record<string, string>) => {
                const keys = Object.keys(errs);
                if (keys.some((k) => k.startsWith('units'))) setTab('units');
                else if (keys.some((k) => k.startsWith('prices'))) setTab('prices');
                else if (keys.some((k) => k.startsWith('variants'))) setTab('variants');
                else if (keys.some((k) => k.startsWith('bundle'))) setTab('bundle');
                else if (keys.some((k) => k.startsWith('suppliers'))) setTab('suppliers');
                else if (keys.some((k) => ['min_stock', 'max_stock', 'purchase_tax_rate', 'sales_tax_rate'].includes(k))) setTab('stock');
                else setTab('info');
            },
        };
        if (isEdit) form.post(`/products/${product!.id}`, opts);
        else form.post('/products', opts);
    };

    const generateSku = () => {
        const prefix =
            (options.categories.find((c) => c.value === d.category_id)?.label ?? d.name ?? 'PRD')
                .replace(/[^A-Za-z]/g, '')
                .slice(0, 3)
                .toUpperCase() || 'PRD';
        form.setData('sku', `${prefix}-${Date.now().toString().slice(-6)}`);
    };

    const arrayErrors = (prefix: string) =>
        Object.entries(form.errors)
            .filter(([k]) => k.startsWith(prefix))
            .map(([, v]) => v);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Produk', href: '/products' },
                { title: isEdit ? 'Ubah produk' : 'Tambah produk', href: '#' },
            ]}
        >
            <Head title={isEdit ? `Ubah ${product!.name}` : 'Tambah produk'} />
            <form onSubmit={submit} className="flex flex-col gap-6">
                <PageHeader
                    icon={Package}
                    title={isEdit ? 'Ubah produk' : 'Tambah produk'}
                    description="Isi informasi utama lebih dulu. Tab lain bersifat opsional dan bisa dilengkapi nanti."
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <Link href={isEdit ? `/products/${product!.id}` : '/products'}>Batal</Link>
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && <LoaderCircle className="animate-spin" />} Simpan produk
                            </Button>
                        </>
                    }
                />

                {Object.keys(form.errors).length > 0 && (
                    <div className="border-destructive/30 bg-destructive/5 text-destructive flex items-start gap-2 rounded-lg border p-3 text-sm">
                        <AlertCircle className="mt-0.5 size-4 shrink-0" />
                        <div>
                            Ada {Object.keys(form.errors).length} isian yang perlu diperbaiki:
                            <ul className="mt-1 list-disc pl-4 text-xs">
                                {Object.values(form.errors)
                                    .slice(0, 6)
                                    .map((e, i) => (
                                        <li key={i}>{e}</li>
                                    ))}
                            </ul>
                        </div>
                    </div>
                )}

                <Tabs value={tab} onValueChange={setTab}>
                    <TabsList className="w-full sm:w-auto">
                        <TabsTrigger value="info">Informasi</TabsTrigger>
                        <TabsTrigger value="units">Satuan & Barcode</TabsTrigger>
                        <TabsTrigger value="prices">Level Harga</TabsTrigger>
                        {!isBundle && !isService && <TabsTrigger value="variants">Varian</TabsTrigger>}
                        {isBundle && <TabsTrigger value="bundle">Isi Paket</TabsTrigger>}
                        <TabsTrigger value="suppliers">Supplier</TabsTrigger>
                        <TabsTrigger value="stock">Stok & Pajak</TabsTrigger>
                    </TabsList>

                    <TabsContent value="info">
                        <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
                            <Panel className="grid gap-4 p-4 md:grid-cols-2 md:p-5">
                                <Field label="Nama produk" htmlFor="name" required error={form.errors.name} className="md:col-span-2">
                                    <Input
                                        id="name"
                                        className="h-9"
                                        value={d.name}
                                        onChange={(e) => form.setData('name', e.target.value)}
                                        placeholder="Contoh: Teh Botol Sosro 350ml"
                                        autoFocus={!isEdit}
                                    />
                                </Field>
                                <Field
                                    label="SKU / Kode produk"
                                    htmlFor="sku"
                                    required
                                    error={form.errors.sku}
                                    tip="Kode unik untuk produk ini. Bisa diisi barcode pabrik atau kode buatan sendiri."
                                >
                                    <div className="flex gap-2">
                                        <Input
                                            id="sku"
                                            className="h-9 font-mono"
                                            value={d.sku}
                                            onChange={(e) => form.setData('sku', e.target.value.toUpperCase().replace(/\s/g, ''))}
                                            placeholder="MNM-001"
                                        />
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            className="size-9 shrink-0"
                                            onClick={generateSku}
                                            title="Buat SKU otomatis"
                                        >
                                            <Wand2 />
                                        </Button>
                                    </div>
                                </Field>
                                <Field
                                    label="Tipe produk"
                                    required
                                    error={form.errors.type}
                                    tip="Barang = punya stok. Jasa = tanpa stok. Paket = gabungan beberapa barang. Bahan baku = untuk produksi."
                                >
                                    <SelectInput value={d.type} onChange={(v) => form.setData('type', v)} options={options.types} />
                                </Field>
                                <Field
                                    label="Kategori"
                                    error={form.errors.category_id}
                                    help={
                                        options.categories.length === 0 ? (
                                            <Link href="/master/categories" className="text-primary">
                                                Buat kategori dulu
                                            </Link>
                                        ) : undefined
                                    }
                                >
                                    <SelectInput
                                        value={d.category_id}
                                        onChange={(v) => form.setData('category_id', v)}
                                        options={options.categories}
                                        allowEmpty
                                        placeholder="Pilih kategori"
                                    />
                                </Field>
                                <Field label="Merek" error={form.errors.brand_id}>
                                    <SelectInput
                                        value={d.brand_id}
                                        onChange={(v) => form.setData('brand_id', v)}
                                        options={options.brands}
                                        allowEmpty
                                        placeholder="Pilih merek"
                                    />
                                </Field>
                                <Field
                                    label="Satuan dasar (terkecil)"
                                    required
                                    error={form.errors.base_unit_id}
                                    tip="Stok & HPP dihitung dalam satuan ini. Satuan lebih besar (BOX, DUS) diatur di tab Satuan & Barcode."
                                >
                                    <SelectInput value={d.base_unit_id} onChange={(v) => form.setData('base_unit_id', v)} options={options.units} />
                                </Field>
                                <Field
                                    label="Barcode satuan dasar"
                                    error={form.errors['units']}
                                    help="Scan barcode dengan scanner USB langsung ke kolom ini."
                                >
                                    <Input
                                        className="h-9 font-mono"
                                        value={unitRows[0]?.barcode ?? ''}
                                        onChange={(e) => setUnits(unitRows.map((u, i) => (i === 0 ? { ...u, barcode: e.target.value.trim() } : u)))}
                                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                        placeholder="8991234567890"
                                    />
                                </Field>
                                <Field
                                    label="Harga beli terakhir"
                                    error={form.errors.last_purchase_price}
                                    tip="Referensi harga beli. HPP sebenarnya dihitung otomatis dari transaksi pembelian."
                                >
                                    <MoneyInput
                                        value={d.last_purchase_price}
                                        onChange={(v) => form.setData('last_purchase_price', v)}
                                        disabled={!can.view_cost}
                                    />
                                </Field>
                                <Field
                                    label="Harga jual"
                                    required
                                    error={form.errors.selling_price}
                                    help={!can.update_price ? 'Anda tidak berwenang mengubah harga jual.' : undefined}
                                >
                                    <MoneyInput
                                        value={d.selling_price}
                                        onChange={(v) => form.setData('selling_price', v)}
                                        disabled={!can.update_price}
                                    />
                                </Field>
                                <Field label="Deskripsi" htmlFor="description" error={form.errors.description} className="md:col-span-2">
                                    <Textarea
                                        id="description"
                                        value={d.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                        placeholder="Keterangan tambahan, ukuran, warna, dll."
                                    />
                                </Field>
                            </Panel>
                            <div className="flex flex-col gap-4">
                                <Panel className="p-4">
                                    <p className="mb-2 text-sm font-medium">Foto produk</p>
                                    <label className="bg-muted/40 hover:bg-muted flex aspect-square cursor-pointer flex-col items-center justify-center overflow-hidden rounded-lg border border-dashed">
                                        {preview ? (
                                            <img src={preview} alt="Foto produk" className="size-full object-cover" />
                                        ) : (
                                            <>
                                                <ImagePlus className="text-muted-foreground size-8" />
                                                <span className="text-muted-foreground mt-2 text-xs">
                                                    Klik untuk unggah (JPG/PNG/WEBP, maks 2 MB)
                                                </span>
                                            </>
                                        )}
                                        <input
                                            type="file"
                                            accept="image/jpeg,image/png,image/webp"
                                            className="hidden"
                                            onChange={(e) => {
                                                const file = e.target.files?.[0] ?? null;
                                                form.setData('image', file);
                                                setPreview(file ? URL.createObjectURL(file) : (product?.image_url ?? null));
                                            }}
                                        />
                                    </label>
                                    {form.errors.image && <p className="text-destructive mt-1 text-xs">{form.errors.image}</p>}
                                </Panel>
                                {can.view_cost && (
                                    <Panel className="p-4 text-sm">
                                        <div className="mb-2 font-medium">Perkiraan keuntungan per {unitLabel(d.base_unit_id) || 'unit'}</div>
                                        <div className="text-muted-foreground flex justify-between">
                                            <span>{isEdit ? 'HPP saat ini' : 'Harga beli'}</span>
                                            <span className="tabular">{rupiah(product?.current_cost ?? d.last_purchase_price)}</span>
                                        </div>
                                        <div className="text-muted-foreground flex justify-between">
                                            <span>Harga jual</span>
                                            <span className="tabular">{rupiah(d.selling_price)}</span>
                                        </div>
                                        <div
                                            className={`mt-2 flex justify-between border-t pt-2 font-semibold ${margin < 0 ? 'text-destructive' : 'text-success'}`}
                                        >
                                            <span>Laba / unit</span>
                                            <span className="tabular">
                                                {rupiah(margin)} ({percent(marginPct)})
                                            </span>
                                        </div>
                                    </Panel>
                                )}
                                <Panel className="grid gap-2 p-4">
                                    <SwitchField label="Aktif" checked={d.is_active} onChange={(v) => form.setData('is_active', v)} />
                                    <SwitchField label="Bisa dijual" checked={d.is_sellable} onChange={(v) => form.setData('is_sellable', v)} />
                                    <SwitchField
                                        label="Tampil di kasir (POS)"
                                        checked={d.show_in_pos}
                                        onChange={(v) => form.setData('show_in_pos', v)}
                                        disabled={!d.is_sellable}
                                    />
                                    <SwitchField label="Bisa dibeli" checked={d.is_purchasable} onChange={(v) => form.setData('is_purchasable', v)} />
                                </Panel>
                            </div>
                        </div>
                    </TabsContent>

                    <TabsContent value="units">
                        <Panel
                            title="Satuan & konversi"
                            description="Contoh: 1 DUS = 24 PCS. Setiap satuan boleh punya barcode dan harga jual sendiri."
                        >
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[720px] text-sm">
                                    <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                        <tr>
                                            <th className="px-3 py-2 text-left">Satuan</th>
                                            <th className="px-3 py-2 text-left">Isi (dalam {unitLabel(d.base_unit_id)})</th>
                                            <th className="px-3 py-2 text-left">Barcode</th>
                                            <th className="px-3 py-2 text-right">Harga jual</th>
                                            <th className="px-3 py-2 text-center">Default jual</th>
                                            <th className="px-3 py-2 text-center">Default beli</th>
                                            <th className="w-10" />
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {unitRows.map((u, i) => (
                                            <tr key={i}>
                                                <td className="px-3 py-2">
                                                    {i === 0 ? (
                                                        <span className="font-medium">
                                                            {unitLabel(u.unit_id)} <span className="text-muted-foreground text-xs">(dasar)</span>
                                                        </span>
                                                    ) : (
                                                        <SelectInput
                                                            value={u.unit_id}
                                                            onChange={(v) => setUnits(unitRows.map((x, j) => (j === i ? { ...x, unit_id: v } : x)))}
                                                            options={options.units.filter(
                                                                (o) => o.value === u.unit_id || !unitRows.some((r) => r.unit_id === o.value),
                                                            )}
                                                            placeholder="Pilih satuan"
                                                        />
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    <Input
                                                        className="h-9 w-28"
                                                        type="number"
                                                        min={0}
                                                        step="any"
                                                        disabled={i === 0}
                                                        value={i === 0 ? '1' : u.conversion}
                                                        onChange={(e) =>
                                                            setUnits(unitRows.map((x, j) => (j === i ? { ...x, conversion: e.target.value } : x)))
                                                        }
                                                    />
                                                </td>
                                                <td className="px-3 py-2">
                                                    <Input
                                                        className="h-9 font-mono"
                                                        value={u.barcode}
                                                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                                        onChange={(e) =>
                                                            setUnits(unitRows.map((x, j) => (j === i ? { ...x, barcode: e.target.value.trim() } : x)))
                                                        }
                                                        placeholder="Scan / ketik"
                                                    />
                                                </td>
                                                <td className="px-3 py-2">
                                                    {i === 0 ? (
                                                        <div className="tabular text-right">{rupiah(d.selling_price)}</div>
                                                    ) : (
                                                        <MoneyInput
                                                            value={u.selling_price}
                                                            onChange={(v) =>
                                                                setUnits(unitRows.map((x, j) => (j === i ? { ...x, selling_price: v } : x)))
                                                            }
                                                            disabled={!can.update_price}
                                                        />
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 text-center">
                                                    <input
                                                        type="radio"
                                                        name="default_sale"
                                                        checked={u.is_default_sale || (i === 0 && !unitRows.some((r) => r.is_default_sale))}
                                                        onChange={() => setUnits(unitRows.map((x, j) => ({ ...x, is_default_sale: j === i })))}
                                                    />
                                                </td>
                                                <td className="px-3 py-2 text-center">
                                                    <input
                                                        type="radio"
                                                        name="default_purchase"
                                                        checked={u.is_default_purchase || (i === 0 && !unitRows.some((r) => r.is_default_purchase))}
                                                        onChange={() => setUnits(unitRows.map((x, j) => ({ ...x, is_default_purchase: j === i })))}
                                                    />
                                                </td>
                                                <td className="px-2">
                                                    {i > 0 && (
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="text-destructive size-8"
                                                            onClick={() => setUnits(unitRows.filter((_, j) => j !== i))}
                                                        >
                                                            <Trash2 />
                                                        </Button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <ErrorList errors={arrayErrors('units')} />
                            <div className="border-t p-3">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={unitRows.length >= 5}
                                    onClick={() =>
                                        setUnits([
                                            ...unitRows,
                                            {
                                                unit_id: '',
                                                conversion: '',
                                                barcode: '',
                                                selling_price: '',
                                                is_default_sale: false,
                                                is_default_purchase: false,
                                            },
                                        ])
                                    }
                                >
                                    <Plus /> Tambah satuan
                                </Button>
                            </div>
                        </Panel>
                    </TabsContent>

                    <TabsContent value="prices">
                        <Panel
                            title="Harga per level & grosir"
                            description="Opsional. Atur harga khusus untuk level pelanggan (Retail, Grosir, Member) atau harga bertingkat berdasarkan jumlah beli."
                        >
                            {d.prices.length === 0 ? (
                                <p className="text-muted-foreground px-4 py-6 text-sm">
                                    Belum ada harga khusus — semua pelanggan memakai harga jual utama ({rupiah(d.selling_price)}).
                                </p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[680px] text-sm">
                                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                            <tr>
                                                <th className="px-3 py-2 text-left">Level harga</th>
                                                <th className="px-3 py-2 text-left">Satuan</th>
                                                <th className="px-3 py-2 text-left">
                                                    Min. qty{' '}
                                                    <InfoTip text="Harga berlaku jika jumlah beli minimal sebanyak ini (untuk harga grosir bertingkat)." />
                                                </th>
                                                <th className="px-3 py-2 text-right">Harga</th>
                                                <th className="px-3 py-2 text-right">Diskon</th>
                                                <th className="w-10" />
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {d.prices.map((p, i) => {
                                                const upd = (patch: Partial<PriceRow>) =>
                                                    form.setData(
                                                        'prices',
                                                        d.prices.map((x, j) => (j === i ? { ...x, ...patch } : x)),
                                                    );
                                                return (
                                                    <tr key={i}>
                                                        <td className="px-3 py-2">
                                                            <SelectInput
                                                                value={p.price_level_id}
                                                                onChange={(v) => upd({ price_level_id: v })}
                                                                options={options.price_levels}
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <SelectInput
                                                                value={p.unit_id}
                                                                onChange={(v) => upd({ unit_id: v })}
                                                                options={unitRows
                                                                    .filter((u) => u.unit_id)
                                                                    .map((u) => ({ value: u.unit_id, label: unitLabel(u.unit_id) }))}
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <Input
                                                                className="h-9 w-24"
                                                                type="number"
                                                                min={1}
                                                                step="any"
                                                                value={p.min_qty}
                                                                onChange={(e) => upd({ min_qty: e.target.value })}
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <MoneyInput
                                                                value={p.price}
                                                                onChange={(v) => upd({ price: v })}
                                                                disabled={!can.update_price}
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <MoneyInput
                                                                value={p.discount}
                                                                onChange={(v) => upd({ discount: v })}
                                                                disabled={!can.update_price}
                                                            />
                                                        </td>
                                                        <td className="px-2">
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                className="text-destructive size-8"
                                                                onClick={() =>
                                                                    form.setData(
                                                                        'prices',
                                                                        d.prices.filter((_, j) => j !== i),
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 />
                                                            </Button>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            <ErrorList errors={arrayErrors('prices')} />
                            <div className="border-t p-3">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={!can.update_price || options.price_levels.length === 0}
                                    onClick={() =>
                                        form.setData('prices', [
                                            ...d.prices,
                                            {
                                                unit_id: d.base_unit_id,
                                                price_level_id: options.price_levels[0]?.value ?? '',
                                                min_qty: '1',
                                                price: d.selling_price,
                                                discount: '0',
                                            },
                                        ])
                                    }
                                >
                                    <Plus /> Tambah harga
                                </Button>
                            </div>
                        </Panel>
                    </TabsContent>

                    <TabsContent value="variants">
                        <Panel
                            title="Varian produk"
                            description="Gunakan bila produk punya pilihan ukuran/warna/rasa. Setiap varian punya SKU, barcode, harga, dan stok sendiri."
                        >
                            {d.variants.length === 0 ? (
                                <div className="flex flex-col items-center px-4 py-8 text-center">
                                    <Layers className="text-muted-foreground mb-2 size-8" />
                                    <p className="text-muted-foreground max-w-md text-sm">
                                        Produk ini belum punya varian. Contoh varian: “Merah - L”, “Coklat”, “500 gram”.
                                    </p>
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[760px] text-sm">
                                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                            <tr>
                                                <th className="px-3 py-2 text-left">Nama varian</th>
                                                <th className="px-3 py-2 text-left">SKU</th>
                                                <th className="px-3 py-2 text-left">Barcode</th>
                                                {can.view_cost && <th className="px-3 py-2 text-right">Harga beli</th>}
                                                <th className="px-3 py-2 text-right">Harga jual</th>
                                                <th className="w-10" />
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {d.variants.map((v, i) => {
                                                const upd = (patch: Partial<VariantRow>) =>
                                                    form.setData(
                                                        'variants',
                                                        d.variants.map((x, j) => (j === i ? { ...x, ...patch } : x)),
                                                    );
                                                return (
                                                    <tr key={i}>
                                                        <td className="px-3 py-2">
                                                            <Input
                                                                className="h-9"
                                                                value={v.variant_name}
                                                                onChange={(e) => upd({ variant_name: e.target.value })}
                                                                placeholder="Merah - L"
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <Input
                                                                className="h-9 font-mono"
                                                                value={v.sku}
                                                                onChange={(e) => upd({ sku: e.target.value.toUpperCase().replace(/\s/g, '') })}
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <Input
                                                                className="h-9 font-mono"
                                                                value={v.barcode}
                                                                onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                                                onChange={(e) => upd({ barcode: e.target.value.trim() })}
                                                            />
                                                        </td>
                                                        {can.view_cost && (
                                                            <td className="px-3 py-2">
                                                                <MoneyInput
                                                                    value={v.purchase_price}
                                                                    onChange={(val) => upd({ purchase_price: val })}
                                                                />
                                                            </td>
                                                        )}
                                                        <td className="px-3 py-2">
                                                            <MoneyInput
                                                                value={v.selling_price}
                                                                onChange={(val) => upd({ selling_price: val })}
                                                                disabled={!can.update_price}
                                                            />
                                                        </td>
                                                        <td className="px-2">
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                className="text-destructive size-8"
                                                                onClick={() =>
                                                                    form.setData(
                                                                        'variants',
                                                                        d.variants.filter((_, j) => j !== i),
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 />
                                                            </Button>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            <ErrorList errors={arrayErrors('variants')} />
                            <div className="border-t p-3">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        form.setData('variants', [
                                            ...d.variants,
                                            {
                                                variant_name: '',
                                                sku: `${d.sku}-${d.variants.length + 1}`,
                                                barcode: '',
                                                selling_price: d.selling_price,
                                                purchase_price: d.last_purchase_price,
                                            },
                                        ])
                                    }
                                >
                                    <Plus /> Tambah varian
                                </Button>
                            </div>
                        </Panel>
                    </TabsContent>

                    <TabsContent value="bundle">
                        <Panel title="Isi paket" description="Saat paket terjual, stok setiap barang isi akan berkurang sesuai jumlah di bawah.">
                            <div className="divide-y">
                                {d.bundle_items.map((b, i) => (
                                    <div key={i} className="flex items-center gap-3 px-4 py-2">
                                        <div className="flex-1 text-sm">{b.label}</div>
                                        <Input
                                            className="h-9 w-24"
                                            type="number"
                                            min={0}
                                            step="any"
                                            value={b.qty}
                                            onChange={(e) =>
                                                form.setData(
                                                    'bundle_items',
                                                    d.bundle_items.map((x, j) => (j === i ? { ...x, qty: e.target.value } : x)),
                                                )
                                            }
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="text-destructive size-8"
                                            onClick={() =>
                                                form.setData(
                                                    'bundle_items',
                                                    d.bundle_items.filter((_, j) => j !== i),
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </Button>
                                    </div>
                                ))}
                            </div>
                            <ErrorList errors={arrayErrors('bundle')} />
                            <div className="border-t p-3">
                                <ProductPicker
                                    types="goods,raw_material"
                                    exclude={d.bundle_items.map((b) => b.component_id).concat(product ? [String(product.id)] : [])}
                                    onPick={(p) =>
                                        form.setData('bundle_items', [
                                            ...d.bundle_items,
                                            { component_id: String(p.id), label: `${p.name} (${p.sku})`, qty: '1' },
                                        ])
                                    }
                                />
                            </div>
                        </Panel>
                    </TabsContent>

                    <TabsContent value="suppliers">
                        <Panel
                            title="Supplier produk"
                            description="Opsional. Dipakai sebagai saran supplier & estimasi lama pengiriman saat membuat Purchase Order."
                        >
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[680px] text-sm">
                                    <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                        <tr>
                                            <th className="px-3 py-2 text-left">Supplier</th>
                                            <th className="px-3 py-2 text-left">Kode di supplier</th>
                                            {can.view_cost && <th className="px-3 py-2 text-right">Harga terakhir</th>}
                                            <th className="px-3 py-2 text-left">Lama kirim (hari)</th>
                                            <th className="px-3 py-2 text-center">Utama</th>
                                            <th className="w-10" />
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {d.suppliers.map((x, i) => {
                                            const upd = (patch: Partial<SupplierRow>) =>
                                                form.setData(
                                                    'suppliers',
                                                    d.suppliers.map((y, j) =>
                                                        j === i ? { ...y, ...patch } : patch.is_primary ? { ...y, is_primary: false } : y,
                                                    ),
                                                );
                                            return (
                                                <tr key={i}>
                                                    <td className="px-3 py-2">
                                                        <SelectInput
                                                            value={x.supplier_id}
                                                            onChange={(v) => upd({ supplier_id: v })}
                                                            options={options.suppliers}
                                                            placeholder="Pilih supplier"
                                                        />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <Input
                                                            className="h-9"
                                                            value={x.supplier_sku}
                                                            onChange={(e) => upd({ supplier_sku: e.target.value })}
                                                        />
                                                    </td>
                                                    {can.view_cost && (
                                                        <td className="px-3 py-2">
                                                            <MoneyInput value={x.last_price} onChange={(v) => upd({ last_price: v })} />
                                                        </td>
                                                    )}
                                                    <td className="px-3 py-2">
                                                        <Input
                                                            className="h-9 w-24"
                                                            type="number"
                                                            min={0}
                                                            value={x.lead_time_days}
                                                            onChange={(e) => upd({ lead_time_days: e.target.value })}
                                                        />
                                                    </td>
                                                    <td className="px-3 py-2 text-center">
                                                        <input type="radio" checked={x.is_primary} onChange={() => upd({ is_primary: true })} />
                                                    </td>
                                                    <td className="px-2">
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="text-destructive size-8"
                                                            onClick={() =>
                                                                form.setData(
                                                                    'suppliers',
                                                                    d.suppliers.filter((_, j) => j !== i),
                                                                )
                                                            }
                                                        >
                                                            <Trash2 />
                                                        </Button>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                            {options.suppliers.length === 0 && (
                                <p className="text-muted-foreground px-4 py-3 text-sm">
                                    Belum ada supplier.{' '}
                                    <Link className="text-primary" href="/partners/suppliers?new=1">
                                        Tambah supplier
                                    </Link>
                                </p>
                            )}
                            <ErrorList errors={arrayErrors('suppliers')} />
                            <div className="border-t p-3">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={options.suppliers.length === 0}
                                    onClick={() =>
                                        form.setData('suppliers', [
                                            ...d.suppliers,
                                            {
                                                supplier_id: '',
                                                supplier_sku: '',
                                                last_price: d.last_purchase_price,
                                                lead_time_days: '0',
                                                is_primary: d.suppliers.length === 0,
                                            },
                                        ])
                                    }
                                >
                                    <Plus /> Tambah supplier
                                </Button>
                            </div>
                        </Panel>
                    </TabsContent>

                    <TabsContent value="stock">
                        <div className="grid gap-4 lg:grid-cols-2">
                            <Panel title="Pengaturan stok" className="grid gap-4">
                                <div className="grid gap-4 p-4 sm:grid-cols-2">
                                    <SwitchField
                                        label="Lacak stok"
                                        help="Matikan untuk produk yang tidak perlu dihitung stoknya."
                                        checked={d.track_stock && !isService && !isBundle}
                                        onChange={(v) => form.setData('track_stock', v)}
                                        disabled={isService || isBundle}
                                    />
                                    {(can.serial || d.use_serial) && (
                                        <SwitchField
                                            label="Pakai nomor seri"
                                            help="Setiap unit dilacak (IMEI, nomor mesin, SN): diisi saat barang masuk, dipilih saat dijual. Qty harus bilangan bulat."
                                            checked={d.use_serial}
                                            onChange={(v) => form.setData('use_serial', v)}
                                            disabled={isService || isBundle}
                                        />
                                    )}
                                    <Field
                                        label={`Stok minimum (${unitLabel(d.base_unit_id)})`}
                                        error={form.errors.min_stock}
                                        tip="Muncul peringatan stok menipis bila stok di bawah angka ini."
                                    >
                                        <Input
                                            className="h-9"
                                            type="number"
                                            min={0}
                                            step="any"
                                            value={d.min_stock}
                                            onChange={(e) => form.setData('min_stock', e.target.value)}
                                        />
                                    </Field>
                                    <Field
                                        label={`Stok maksimum (${unitLabel(d.base_unit_id)})`}
                                        error={form.errors.max_stock}
                                        help="0 = tidak dibatasi"
                                    >
                                        <Input
                                            className="h-9"
                                            type="number"
                                            min={0}
                                            step="any"
                                            value={d.max_stock}
                                            onChange={(e) => form.setData('max_stock', e.target.value)}
                                        />
                                    </Field>
                                    {d.type === 'goods' && d.track_stock && (
                                        <Field
                                            label="Tukar wadah (tabung gas, galon)"
                                            error={form.errors.container_product_id}
                                            className="sm:col-span-2"
                                            help="Pilih produk wadah kosongnya, mis. “Tabung LPG 3kg kosong”. Saat barang ini terjual, stok wadah kosong otomatis bertambah (pembeli menukar wadah); saat diterima dari agen, wadah kosong berkurang."
                                        >
                                            {d.container_product_id ? (
                                                <div className="flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm">
                                                    <span className="min-w-0 flex-1 truncate">{containerLabel || 'Produk wadah dipilih'}</span>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => {
                                                            form.setData('container_product_id', '');
                                                            setContainerLabel('');
                                                        }}
                                                    >
                                                        Lepas
                                                    </Button>
                                                </div>
                                            ) : (
                                                <ProductPicker
                                                    types="goods"
                                                    label="Pilih produk wadah kosong"
                                                    exclude={product ? [String(product.id)] : []}
                                                    onPick={(p) => {
                                                        form.setData('container_product_id', String(p.id));
                                                        setContainerLabel(`${p.name} (${p.sku})`);
                                                    }}
                                                />
                                            )}
                                        </Field>
                                    )}
                                    <Field label="Lokasi rak" error={form.errors.rack_location} className="sm:col-span-2">
                                        <Input
                                            className="h-9"
                                            value={d.rack_location}
                                            onChange={(e) => form.setData('rack_location', e.target.value)}
                                            placeholder="Contoh: Rak A-03"
                                        />
                                    </Field>
                                </div>
                                <p className="text-muted-foreground border-t px-4 py-3 text-xs">
                                    Stok awal tidak diisi di sini. Catat lewat menu <b>Inventory → Barang Masuk → Stok Awal</b> agar tercatat di kartu
                                    stok dan HPP dihitung dengan benar.
                                </p>
                            </Panel>
                            <Panel title="Pajak" description={`Tarif PPN default bisnis: ${options.default_tax_rate}%`}>
                                <div className="grid gap-4 p-4 sm:grid-cols-2">
                                    <Field label="Pajak pembelian (%)" error={form.errors.purchase_tax_rate}>
                                        <Input
                                            className="h-9"
                                            type="number"
                                            min={0}
                                            max={100}
                                            step="any"
                                            value={d.purchase_tax_rate}
                                            onChange={(e) => form.setData('purchase_tax_rate', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="Pajak penjualan (%)" error={form.errors.sales_tax_rate}>
                                        <Input
                                            className="h-9"
                                            type="number"
                                            min={0}
                                            max={100}
                                            step="any"
                                            value={d.sales_tax_rate}
                                            onChange={(e) => form.setData('sales_tax_rate', e.target.value)}
                                        />
                                    </Field>
                                    <div className="flex gap-2 sm:col-span-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                form.setData('sales_tax_rate', String(options.default_tax_rate));
                                            }}
                                        >
                                            Pakai PPN {options.default_tax_rate}% untuk penjualan
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => {
                                                form.setData('sales_tax_rate', '0');
                                                form.setData('purchase_tax_rate', '0');
                                            }}
                                        >
                                            Tanpa pajak
                                        </Button>
                                    </div>
                                </div>
                            </Panel>
                        </div>
                    </TabsContent>
                </Tabs>
            </form>
        </AppLayout>
    );
}

function ErrorList({ errors }: { errors: string[] }) {
    if (errors.length === 0) return null;
    return (
        <ul className="text-destructive border-t px-4 py-2 text-xs">
            {[...new Set(errors)].map((e) => (
                <li key={e}>• {e}</li>
            ))}
        </ul>
    );
}
