import { Button } from '@/components/ui/button';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { rupiah } from '@/lib/format';
import { Plus, ScanBarcode } from 'lucide-react';
import { useEffect, useState } from 'react';

export interface ProductHit {
    id: number;
    sku: string;
    name: string;
    unit: string | null;
    base_unit_id: number;
    selling_price: string;
    exact: boolean;
    available?: string;
    current_cost?: string | null;
    last_purchase_price?: string | null;
    matched_unit?: { unit_id: number; conversion: string } | null;
    use_serial?: boolean;
    matched_serial?: string | null;
    scale_qty?: string | null;
    container?: string | null;
    units: { unit_id: number; code: string | null; conversion: string; barcode: string | null; is_default_purchase?: boolean }[];
}

/**
 * Pencarian produk (nama/SKU/barcode). Mendukung scanner USB: barcode + Enter langsung memilih produk yang cocok persis.
 */
export function ProductPicker({
    onPick,
    types,
    exclude = [],
    label = 'Tambah barang',
    stock,
    warehouseId,
}: {
    onPick: (p: ProductHit) => void;
    types?: string;
    exclude?: string[];
    label?: string;
    stock?: boolean;
    warehouseId?: string;
}) {
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const [hits, setHits] = useState<ProductHit[]>([]);
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        if (q.trim().length < 1) {
            setHits([]);
            return;
        }
        const ctrl = new AbortController();
        setLoading(true);
        const t = setTimeout(() => {
            const params = new URLSearchParams({ q: q.trim() });
            if (types) params.set('type', types);
            if (stock) params.set('stock', '1');
            if (warehouseId) params.set('warehouse_id', warehouseId);
            fetch(`/products/lookup?${params}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal })
                .then((r) => (r.ok ? r.json() : []))
                .then((rows: ProductHit[]) => setHits(rows.filter((r) => !exclude.includes(String(r.id)))))
                .catch(() => {})
                .finally(() => setLoading(false));
        }, 150);
        return () => {
            clearTimeout(t);
            ctrl.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q, types, stock, warehouseId]);

    const pick = (p: ProductHit) => {
        onPick(p);
        setQ('');
        setHits([]);
        setOpen(false);
    };

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    <Plus /> {label}
                    <ScanBarcode className="text-muted-foreground" />
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-[min(460px,92vw)]">
                <Command shouldFilter={false}>
                    <CommandInput
                        placeholder="Ketik nama, SKU, atau scan barcode…"
                        value={q}
                        onValueChange={setQ}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                const exact = hits.find((h) => h.exact);
                                if (exact) {
                                    e.preventDefault();
                                    pick(exact);
                                }
                            }
                        }}
                    />
                    <CommandList>
                        <CommandEmpty>{loading ? 'Mencari…' : q ? 'Produk tidak ditemukan.' : 'Mulai ketik atau scan barcode.'}</CommandEmpty>
                        {hits.length > 0 && (
                            <CommandGroup>
                                {hits.map((h) => (
                                    <CommandItem key={h.id} value={String(h.id)} onSelect={() => pick(h)}>
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate">{h.name}</div>
                                            <div className="text-muted-foreground text-xs">{h.sku}</div>
                                        </div>
                                        {stock ? (
                                            <span className="tabular text-muted-foreground text-xs whitespace-nowrap">
                                                Stok {Number(h.available ?? 0).toLocaleString('id-ID')} {h.unit}
                                            </span>
                                        ) : (
                                            <span className="tabular text-xs">{rupiah(h.selling_price)}</span>
                                        )}
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        )}
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
