import { qty } from '@/components/app/inventory';
import { LineItems, type Line } from '@/components/app/line-items';
import { EmptyState, Field, MoneyInput, PageHeader, Panel, StatusBadge, SwitchField } from '@/components/app/page';
import { ProductPicker } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { Head, useForm } from '@inertiajs/react';
import { BookOpen, LoaderCircle, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';

interface Bom {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    output_qty: string;
    overhead_cost: string;
    notes: string | null;
    product: { id: number; name: string; sku: string; unit: string | null };
    items: { product_id: number; name: string; sku: string; unit: string | null; qty: string }[];
    estimated_unit_cost: string | null;
}

export default function Boms({ boms, can }: { boms: Bom[]; can: { manage: boolean } }) {
    const [edit, setEdit] = useState<Bom | 'new' | null>(null);
    const [product, setProduct] = useState<{ id: number; name: string } | null>(null);
    const form = useForm({
        name: '',
        product_id: '',
        output_qty: '1',
        overhead_cost: '',
        notes: '',
        is_active: true as boolean,
        items: [] as Line[],
    });
    const open = (b: Bom | 'new') => {
        setEdit(b);
        form.clearErrors();
        if (b === 'new') {
            form.reset();
            setProduct(null);
        } else {
            setProduct({ id: b.product.id, name: b.product.name });
            form.setData({
                name: b.name,
                product_id: String(b.product.id),
                output_qty: String(Number(b.output_qty)),
                overhead_cost: String(Number(b.overhead_cost)),
                notes: b.notes ?? '',
                is_active: b.is_active,
                items: b.items.map((i) => ({
                    product_id: i.product_id,
                    name: i.name,
                    sku: i.sku,
                    units: [],
                    unit_id: '',
                    qty: String(Number(i.qty)),
                })),
            });
        }
    };
    const save = () => {
        form.transform((d) => ({ ...d, items: d.items.map((l) => ({ product_id: l.product_id, qty: l.qty })) }));
        const opts = { preserveScroll: true, onSuccess: () => setEdit(null) };
        if (edit === 'new') form.post('/production/boms', opts);
        else if (edit) form.put(`/production/boms/${edit.id}`, opts);
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Produksi', href: '/production' },
                { title: 'Resep (BOM)', href: '/production/boms' },
            ]}
        >
            <Head title="Resep produksi" />
            <PageHeader
                icon={BookOpen}
                title="Resep produksi (BOM)"
                description="Bahan & jumlahnya untuk membuat barang jadi. Qty bahan dalam satuan dasar, per satu resep."
                actions={
                    can.manage && (
                        <Button onClick={() => open('new')}>
                            <Plus /> Buat resep
                        </Button>
                    )
                }
            />
            {boms.length === 0 ? (
                <Panel>
                    <EmptyState icon={BookOpen} title="Belum ada resep" description="Contoh: 1 resep kue = 2 kg tepung + 1 kg gula, hasil 10 kue." />
                </Panel>
            ) : (
                <div className="grid gap-4 lg:grid-cols-2">
                    {boms.map((b) => (
                        <Panel
                            key={b.id}
                            title={
                                <span className="flex items-center gap-2">
                                    {b.name} <StatusBadge active={b.is_active} />
                                </span>
                            }
                            description={`${b.code} · hasil ${qty(b.output_qty)} ${b.product.unit ?? ''} ${b.product.name}`}
                            actions={
                                can.manage && (
                                    <Button size="icon" variant="ghost" className="size-8" onClick={() => open(b)} aria-label="Ubah resep">
                                        <Pencil />
                                    </Button>
                                )
                            }
                        >
                            <ul className="divide-y text-sm">
                                {b.items.map((i) => (
                                    <li key={i.product_id} className="flex justify-between px-4 py-1.5">
                                        <span>{i.name}</span>
                                        <span className="tabular">
                                            {qty(i.qty)} {i.unit}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                            <div className="text-muted-foreground flex justify-between border-t px-4 py-2 text-xs">
                                <span>Biaya overhead/resep {rupiah(b.overhead_cost)}</span>
                                {b.estimated_unit_cost !== null && <span>Perkiraan HPP/unit {rupiah(b.estimated_unit_cost)}</span>}
                            </div>
                        </Panel>
                    ))}
                </div>
            )}

            <Sheet open={!!edit} onOpenChange={(v) => !v && setEdit(null)}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-2xl">
                    <SheetHeader className="border-b">
                        <SheetTitle>{edit === 'new' ? 'Buat resep' : 'Ubah resep'}</SheetTitle>
                        <SheetDescription>
                            HPP barang jadi = nilai bahan (HPP rata-rata saat produksi) + biaya overhead, dibagi jumlah hasil.
                        </SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-3 p-4 sm:grid-cols-2">
                        <Field label="Nama resep" required error={form.errors.name}>
                            <Input
                                className="h-9"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="Kue bolu loyang 20 cm"
                            />
                        </Field>
                        <Field label="Barang jadi" required error={form.errors.product_id}>
                            {product ? (
                                <div className="flex items-center justify-between rounded-md border px-3 py-1.5 text-sm">
                                    {product.name}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="h-6"
                                        onClick={() => (setProduct(null), form.setData('product_id', ''))}
                                    >
                                        Ganti
                                    </Button>
                                </div>
                            ) : (
                                <ProductPicker
                                    label="Pilih barang jadi"
                                    stock
                                    onPick={(p) => {
                                        setProduct({ id: p.id, name: p.name });
                                        form.setData('product_id', String(p.id));
                                    }}
                                />
                            )}
                        </Field>
                        <Field label="Hasil per resep (satuan dasar)" required error={form.errors.output_qty}>
                            <Input
                                type="number"
                                min={0}
                                step="any"
                                className="h-9"
                                value={form.data.output_qty}
                                onChange={(e) => form.setData('output_qty', e.target.value)}
                            />
                        </Field>
                        <Field label="Biaya overhead per resep" help="Tenaga kerja, gas, listrik produksi, kemasan non-stok.">
                            <MoneyInput value={form.data.overhead_cost} onChange={(v) => form.setData('overhead_cost', v)} />
                        </Field>
                        <Field label="Catatan" className="sm:col-span-2">
                            <Textarea value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                        <SwitchField label="Aktif" checked={form.data.is_active} onChange={(v) => form.setData('is_active', v)} />
                    </div>
                    <div className="border-t">
                        <p className="px-4 pt-3 text-sm font-medium">Bahan per resep</p>
                        <LineItems
                            lines={form.data.items}
                            onChange={(items) => form.setData('items', items)}
                            columns={{ unit: false }}
                            pickerLabel="Tambah bahan"
                            pickerTypes="raw_material,goods"
                        />
                    </div>
                    {Object.values(form.errors)[0] && <p className="text-destructive px-4 text-sm">{Object.values(form.errors)[0]}</p>}
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setEdit(null)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing} onClick={save}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan resep
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
        </AppLayout>
    );
}
