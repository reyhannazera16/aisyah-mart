import { MoneyInput, SelectInput } from '@/components/app/page';
import { ProductPicker, type ProductHit } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Trash2 } from 'lucide-react';

export type LineUnit = { unit_id: number; code: string | null; conversion: string };
export type Line = {
    product_id: number;
    name: string;
    sku: string;
    units: LineUnit[];
    unit_id: string;
    qty: string;
    unit_price?: string;
    discount?: string;
    tax_rate?: string;
    unit_cost?: string;
    supplier_id?: string;
    notes?: string;
};

export type LineColumns = {
    price?: boolean;
    discount?: boolean;
    tax?: boolean;
    cost?: boolean;
    supplier?: Option[];
    notes?: boolean;
    unit?: boolean;
};

/** Baris dari ProductHit (hasil pencarian produk). */
export function lineFromHit(p: ProductHit, opts: { price?: 'sale' | 'purchase' | 'cost'; unitPref?: 'sale' | 'purchase' } = {}): Line {
    const unit =
        (opts.unitPref === 'purchase' ? p.units.find((u) => u.is_default_purchase) : undefined) ??
        p.units.find((u) => u.unit_id === p.base_unit_id) ??
        p.units[0];
    const conv = Number(unit?.conversion ?? 1);
    const base = opts.price === 'sale' ? Number(p.selling_price) : Number(p.last_purchase_price ?? p.current_cost ?? 0);
    return {
        product_id: p.id,
        name: p.name,
        sku: p.sku,
        units: p.units.map((u) => ({ unit_id: u.unit_id, code: u.code, conversion: u.conversion })),
        unit_id: String(unit?.unit_id ?? p.base_unit_id),
        qty: '1',
        unit_price: opts.price ? String(Math.round(base * conv) || '') : undefined,
        unit_cost: opts.price === 'cost' ? String(Math.round(base) || '') : undefined,
        discount: '0',
        tax_rate: '0',
    };
}

export const lineNet = (l: Line) => Math.max(0, Number(l.qty || 0) * Number(l.unit_price || 0) - Number(l.discount || 0));

/**
 * Editor baris barang yang dipakai banyak dokumen (penawaran, SO, permintaan pembelian, resep, titipan).
 * Kolom yang tampil diatur lewat `columns`.
 */
export function LineItems({
    lines,
    onChange,
    columns = {},
    pickerLabel = 'Tambah / scan barang',
    pickerTypes,
    pickPrice,
    unitPref,
    emptyText = 'Belum ada barang.',
}: {
    lines: Line[];
    onChange: (lines: Line[]) => void;
    columns?: LineColumns;
    pickerLabel?: string;
    pickerTypes?: string;
    pickPrice?: 'sale' | 'purchase' | 'cost';
    unitPref?: 'sale' | 'purchase';
    emptyText?: string;
}) {
    const showUnit = columns.unit !== false;
    const upd = (i: number, patch: Partial<Line>) => onChange(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const add = (p: ProductHit) => {
        if (lines.some((l) => l.product_id === p.id)) return;
        onChange([...lines, lineFromHit(p, { price: pickPrice, unitPref })]);
    };
    return (
        <div>
            <div className="flex justify-end border-b p-3">
                <ProductPicker onPick={add} label={pickerLabel} types={pickerTypes} />
            </div>
            {lines.length === 0 ? (
                <p className="text-muted-foreground px-5 py-8 text-center text-sm">{emptyText}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[640px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-3 py-2 text-left">Barang</th>
                                {showUnit && <th className="w-28 px-3 py-2">Satuan</th>}
                                <th className="w-24 px-3 py-2 text-right">Qty</th>
                                {columns.price && <th className="w-36 px-3 py-2 text-right">Harga</th>}
                                {columns.cost && <th className="w-36 px-3 py-2 text-right">Harga titip</th>}
                                {columns.discount && <th className="w-32 px-3 py-2 text-right">Diskon</th>}
                                {columns.tax && <th className="w-20 px-3 py-2 text-right">PPN %</th>}
                                {columns.supplier && <th className="w-44 px-3 py-2">Supplier</th>}
                                {columns.notes && <th className="w-44 px-3 py-2">Catatan</th>}
                                {(columns.price || columns.cost) && <th className="px-3 py-2 text-right">Subtotal</th>}
                                <th className="w-10" />
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {lines.map((l, i) => (
                                <tr key={l.product_id}>
                                    <td className="px-3 py-2">
                                        <div className="font-medium">{l.name}</div>
                                        <div className="text-muted-foreground text-xs">{l.sku}</div>
                                    </td>
                                    {showUnit && (
                                        <td className="px-3 py-2">
                                            {l.units.length > 1 ? (
                                                <SelectInput
                                                    value={l.unit_id}
                                                    onChange={(v) => upd(i, { unit_id: v })}
                                                    options={l.units.map((u) => ({
                                                        value: String(u.unit_id),
                                                        label: `${u.code}${Number(u.conversion) !== 1 ? ` (${Number(u.conversion)})` : ''}`,
                                                    }))}
                                                />
                                            ) : (
                                                l.units[0]?.code
                                            )}
                                        </td>
                                    )}
                                    <td className="px-3 py-2">
                                        <Input
                                            type="number"
                                            min={0}
                                            step="any"
                                            className="tabular h-9 text-right"
                                            value={l.qty}
                                            onChange={(e) => upd(i, { qty: e.target.value })}
                                        />
                                    </td>
                                    {columns.price && (
                                        <td className="px-3 py-2">
                                            <MoneyInput value={l.unit_price ?? ''} onChange={(v) => upd(i, { unit_price: v })} />
                                        </td>
                                    )}
                                    {columns.cost && (
                                        <td className="px-3 py-2">
                                            <MoneyInput value={l.unit_cost ?? ''} onChange={(v) => upd(i, { unit_cost: v })} />
                                        </td>
                                    )}
                                    {columns.discount && (
                                        <td className="px-3 py-2">
                                            <MoneyInput value={l.discount ?? ''} onChange={(v) => upd(i, { discount: v })} />
                                        </td>
                                    )}
                                    {columns.tax && (
                                        <td className="px-3 py-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                max={100}
                                                className="h-9 text-right"
                                                value={l.tax_rate ?? '0'}
                                                onChange={(e) => upd(i, { tax_rate: e.target.value })}
                                            />
                                        </td>
                                    )}
                                    {columns.supplier && (
                                        <td className="px-3 py-2">
                                            <SelectInput
                                                value={l.supplier_id ?? ''}
                                                onChange={(v) => upd(i, { supplier_id: v })}
                                                options={columns.supplier}
                                                allowEmpty
                                                emptyLabel="Supplier utama"
                                            />
                                        </td>
                                    )}
                                    {columns.notes && (
                                        <td className="px-3 py-2">
                                            <Input className="h-9" value={l.notes ?? ''} onChange={(e) => upd(i, { notes: e.target.value })} />
                                        </td>
                                    )}
                                    {(columns.price || columns.cost) && (
                                        <td className="tabular px-3 py-2 text-right font-medium">
                                            {rupiah(columns.cost ? Number(l.qty || 0) * Number(l.unit_cost || 0) : lineNet(l))}
                                        </td>
                                    )}
                                    <td className="px-2">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="text-destructive size-8"
                                            onClick={() => onChange(lines.filter((_, j) => j !== i))}
                                            aria-label="Hapus baris"
                                        >
                                            <Trash2 />
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

/** Baris dari dokumen tersimpan (relasi product.units.unit). */
export function lineFromSaved(i: {
    product_id: number;
    unit_id: number;
    qty: string;
    unit_price?: string;
    discount?: string;
    tax_rate?: string;
    supplier_id?: number | null;
    notes?: string | null;
    product: { sku: string; name: string; units?: { unit_id: number; conversion: string; unit: { code: string } }[] };
}): Line {
    return {
        product_id: i.product_id,
        name: i.product.name,
        sku: i.product.sku,
        units: (i.product.units ?? []).map((u) => ({ unit_id: u.unit_id, code: u.unit.code, conversion: u.conversion })),
        unit_id: String(i.unit_id),
        qty: String(Number(i.qty)),
        unit_price: i.unit_price !== undefined ? String(Number(i.unit_price)) : undefined,
        discount: i.discount !== undefined ? String(Number(i.discount)) : '0',
        tax_rate: i.tax_rate !== undefined ? String(Number(i.tax_rate)) : '0',
        supplier_id: i.supplier_id ? String(i.supplier_id) : '',
        notes: i.notes ?? '',
    };
}
