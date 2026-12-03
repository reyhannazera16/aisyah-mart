import { ConfirmDialog, PageHeader, Panel, StatusBadge } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { dateTime, number, percent, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { ImageOff, Package, Pencil, Printer, Trash2 } from 'lucide-react';
import { useState } from 'react';

interface Product {
    id: number;
    sku: string;
    name: string;
    type: string;
    description: string | null;
    image_url: string | null;
    category: { name: string } | null;
    brand: { name: string } | null;
    base_unit: { code: string; name: string };
    parent: { id: number; name: string } | null;
    selling_price: string;
    current_cost: string | null;
    last_purchase_price: string | null;
    margin_amount: string | null;
    margin_percent: number | null;
    cost_estimated: boolean;
    stock_value: string | null;
    warehouse_stocks: { id: number; name: string; is_transit: number | boolean; qty: string }[];
    recent_movements: {
        id: number;
        date: string;
        type_label: string;
        direction: 'in' | 'out';
        qty: string;
        warehouse: string | null;
        reference_number: string | null;
        after: string;
    }[];
    min_stock: string;
    max_stock: string;
    rack_location: string | null;
    stock: string | null;
    track_stock: boolean;
    is_sellable: boolean;
    is_purchasable: boolean;
    show_in_pos: boolean;
    use_serial: boolean;
    sales_tax_rate: string;
    purchase_tax_rate: string;
    is_active: boolean;
    created_at: string;
    updated_at: string;
    units: {
        id: number;
        unit: { code: string; name: string };
        conversion: string;
        barcode: string | null;
        selling_price: string;
        is_base: boolean;
        is_default_sale: boolean;
        is_default_purchase: boolean;
    }[];
    prices: {
        id: number;
        price_level: { name: string };
        product_unit: { unit: { code: string } };
        min_qty: string;
        price: string;
        discount: string;
    }[];
    suppliers: {
        id: number;
        supplier: { code: string; name: string };
        supplier_sku: string | null;
        last_price: string;
        lead_time_days: number;
        is_primary: boolean;
    }[];
    bundle_items: { id: number; qty: string; component: { id: number; sku: string; name: string } }[];
    variants: { id: number; sku: string; variant_name: string; selling_price: string; is_active: boolean; units: { barcode: string | null }[] }[];
    price_histories: {
        id: number;
        type: 'purchase' | 'selling';
        old_price: string | null;
        new_price: string;
        source: string | null;
        changed_by: { name: string } | null;
        created_at: string;
    }[];
}

const typeLabel: Record<string, string> = { goods: 'Barang', service: 'Jasa', bundle: 'Paket / bundle', raw_material: 'Bahan baku' };

export default function ProductShow({ product: p, can }: { product: Product; can: { update: boolean; delete: boolean; view_cost: boolean } }) {
    const [confirm, setConfirm] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const barcodeUnits = p.units.filter((u) => u.barcode);

    const printLabel = () => {
        const code = barcodeUnits[0]?.barcode ?? p.sku;
        const w = window.open('', '_blank', 'width=420,height=320');
        if (!w) return;
        w.document.write(`<!doctype html><html><head><title>Label ${p.sku}</title><style>
            body{font-family:system-ui,sans-serif;margin:0;padding:12px;display:flex;flex-wrap:wrap;gap:8px}
            .l{width:50mm;border:1px dashed #ccc;padding:4px;text-align:center}
            .n{font-size:10px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
            .p{font-size:12px;font-weight:700}
            img{width:100%;height:28px}
            .c{font-size:9px;font-family:monospace}
            @media print{.l{border:none}}
        </style></head><body>
        <div class="l"><div class="n"></div><img src="/products/${p.id}/barcode?code=${encodeURIComponent(code)}"/><div class="c"></div><div class="p"></div></div>
        </body></html>`);
        w.document.close();
        // Isi teks lewat textContent (bukan HTML) agar nama produk tidak bisa menyisipkan markup
        w.document.querySelector('.n')!.textContent = p.name;
        w.document.querySelector('.c')!.textContent = code;
        w.document.querySelector('.p')!.textContent = rupiah(p.selling_price);
        const img = w.document.querySelector('img')!;
        const doPrint = () => w.print();
        if (img.complete) doPrint();
        else img.addEventListener('load', doPrint, { once: true });
    };

    const stockLow = p.stock !== null && Number(p.min_stock) > 0 && Number(p.stock) <= Number(p.min_stock);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Produk', href: '/products' },
                { title: p.name, href: `/products/${p.id}` },
            ]}
        >
            <Head title={p.name} />
            <PageHeader
                icon={Package}
                title={p.name}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        <span className="font-mono">{p.sku}</span>· {typeLabel[p.type]} <StatusBadge active={p.is_active} />
                        {p.parent && (
                            <>
                                · varian dari{' '}
                                <Link className="text-primary" href={`/products/${p.parent.id}`}>
                                    {p.parent.name}
                                </Link>
                            </>
                        )}
                    </span>
                }
                actions={
                    <>
                        <Button variant="outline" onClick={printLabel}>
                            <Printer /> Cetak label
                        </Button>
                        {can.update && (
                            <Button asChild variant="outline">
                                <Link href={`/products/${p.id}/edit`}>
                                    <Pencil /> Ubah
                                </Link>
                            </Button>
                        )}
                        {can.delete && (
                            <Button variant="outline" className="text-destructive" onClick={() => setConfirm(true)}>
                                <Trash2 /> Hapus
                            </Button>
                        )}
                    </>
                }
            />

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Stat label="Harga jual" value={rupiah(p.selling_price)} hint={`per ${p.base_unit.code}`} />
                {can.view_cost && (
                    <Stat
                        label="HPP saat ini"
                        value={p.cost_estimated ? 'Belum ada' : rupiah(p.current_cost, true)}
                        hint={
                            p.cost_estimated
                                ? 'HPP terbentuk otomatis setelah barang masuk / pembelian pertama'
                                : 'Modal per unit, dihitung otomatis dari pembelian'
                        }
                    />
                )}
                {can.view_cost && (
                    <Stat
                        label={p.cost_estimated ? 'Perkiraan laba per unit' : 'Laba per unit'}
                        value={p.margin_percent === null ? '—' : rupiah(p.margin_amount)}
                        hint={
                            p.margin_percent === null
                                ? 'Isi harga beli untuk melihat perkiraan laba'
                                : `Margin ${percent(p.margin_percent)}${p.cost_estimated ? ' · dari harga beli terakhir' : ''}`
                        }
                        tone={p.margin_percent === null ? undefined : Number(p.margin_amount) < 0 ? 'bad' : 'good'}
                    />
                )}
                <Stat
                    label="Stok tersedia"
                    value={p.stock === null ? 'Tidak dilacak' : `${number(p.stock)} ${p.base_unit.code}`}
                    hint={Number(p.min_stock) > 0 ? `Minimum ${number(p.min_stock)} ${p.base_unit.code}` : 'Stok minimum belum diatur'}
                    tone={stockLow ? 'warn' : undefined}
                />
            </div>

            <div className="grid gap-4 lg:grid-cols-[1fr_340px]">
                <div className="flex flex-col gap-4">
                    {p.stock !== null && (
                        <Panel
                            title="Stok per gudang"
                            description={can.view_cost && p.stock_value !== null ? `Nilai persediaan ${rupiah(p.stock_value)}` : undefined}
                            actions={
                                <Link href={`/inventory/card/${p.id}`} className="text-primary text-xs font-medium hover:underline">
                                    Buka kartu stok
                                </Link>
                            }
                        >
                            {p.warehouse_stocks.length === 0 ? (
                                <p className="text-muted-foreground px-5 py-4 text-sm">
                                    Belum ada stok.{' '}
                                    <Link href="/inventory/in/create?source=opening" className="text-primary">
                                        Catat stok awal
                                    </Link>
                                </p>
                            ) : (
                                <div className="grid gap-px sm:grid-cols-3">
                                    {p.warehouse_stocks.map((w) => (
                                        <Link
                                            key={w.id}
                                            href={`/inventory/card/${p.id}?warehouse_id=${w.is_transit ? '' : w.id}`}
                                            className="hover:bg-muted/50 px-4 py-3 md:px-5"
                                        >
                                            <div className="text-muted-foreground text-xs">{w.is_transit ? 'Dalam perjalanan' : w.name}</div>
                                            <div className="tabular text-lg font-semibold">
                                                {number(w.qty)} <span className="text-muted-foreground text-xs font-normal">{p.base_unit.code}</span>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            )}
                            {p.recent_movements.length > 0 && (
                                <ul className="divide-y border-t text-sm">
                                    {p.recent_movements.map((m) => (
                                        <li key={m.id} className="flex items-center gap-3 px-4 py-2 md:px-5">
                                            <span className="text-muted-foreground w-32 shrink-0 text-xs">{dateTime(m.date)}</span>
                                            <span className="flex-1 truncate">
                                                {m.type_label}{' '}
                                                <span className="text-muted-foreground text-xs">
                                                    · {m.warehouse} · {m.reference_number}
                                                </span>
                                            </span>
                                            <span className={cn('tabular font-medium', m.direction === 'in' ? 'text-success' : 'text-destructive')}>
                                                {m.direction === 'in' ? '+' : '−'}
                                                {number(m.qty)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    )}
                    <Panel title="Satuan & barcode">
                        <div className="divide-y">
                            {p.units.map((u) => (
                                <div key={u.id} className="flex flex-wrap items-center gap-4 px-4 py-3 md:px-5">
                                    <div className="w-32">
                                        <div className="font-medium">{u.unit.code}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {u.is_base ? 'Satuan dasar' : `= ${number(u.conversion)} ${p.base_unit.code}`}
                                        </div>
                                    </div>
                                    <div className="flex-1">
                                        {u.barcode ? (
                                            <div className="inline-flex flex-col items-center rounded border bg-white px-2 py-1">
                                                <img
                                                    src={`/products/${p.id}/barcode?code=${encodeURIComponent(u.barcode)}`}
                                                    alt={`Barcode ${u.barcode}`}
                                                    className="h-10"
                                                />
                                                <span className="font-mono text-[10px] text-black">{u.barcode}</span>
                                            </div>
                                        ) : (
                                            <span className="text-muted-foreground text-xs">Belum ada barcode</span>
                                        )}
                                    </div>
                                    <div className="tabular text-right">
                                        <div className="font-medium">{rupiah(u.is_base ? p.selling_price : u.selling_price)}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {[u.is_default_sale && 'default jual', u.is_default_purchase && 'default beli']
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </Panel>

                    {p.prices.length > 0 && (
                        <Panel title="Harga per level">
                            <Rows
                                head={['Level', 'Satuan', 'Min. qty', 'Harga', 'Diskon']}
                                rows={p.prices.map((x) => [
                                    x.price_level.name,
                                    x.product_unit.unit.code,
                                    number(x.min_qty),
                                    rupiah(x.price),
                                    rupiah(x.discount),
                                ])}
                                right={[2, 3, 4]}
                            />
                        </Panel>
                    )}

                    {p.variants.length > 0 && (
                        <Panel title={`Varian (${p.variants.length})`}>
                            <div className="divide-y">
                                {p.variants.map((v) => (
                                    <Link
                                        key={v.id}
                                        href={`/products/${v.id}`}
                                        className="hover:bg-muted/50 flex items-center gap-3 px-4 py-2.5 md:px-5"
                                    >
                                        <div className="flex-1">
                                            <div className="text-sm font-medium">{v.variant_name}</div>
                                            <div className="text-muted-foreground font-mono text-xs">
                                                {v.sku}
                                                {v.units[0]?.barcode ? ` · ${v.units[0].barcode}` : ''}
                                            </div>
                                        </div>
                                        <span className="tabular text-sm">{rupiah(v.selling_price)}</span>
                                        <StatusBadge active={v.is_active} />
                                    </Link>
                                ))}
                            </div>
                        </Panel>
                    )}

                    {p.bundle_items.length > 0 && (
                        <Panel title="Isi paket">
                            <Rows
                                head={['Barang', 'SKU', 'Qty']}
                                rows={p.bundle_items.map((b) => [b.component.name, b.component.sku, number(b.qty)])}
                                right={[2]}
                            />
                        </Panel>
                    )}

                    <Panel title="Riwayat perubahan harga" description="Setiap perubahan harga dicatat lengkap dengan waktu dan petugas.">
                        {p.price_histories.length === 0 ? (
                            <p className="text-muted-foreground px-5 py-4 text-sm">Belum ada riwayat.</p>
                        ) : (
                            <Rows
                                head={['Waktu', 'Jenis', 'Sebelum', 'Sesudah', 'Oleh']}
                                rows={p.price_histories.map((h) => [
                                    dateTime(h.created_at),
                                    h.type === 'selling' ? 'Harga jual' : 'Harga beli',
                                    rupiah(h.old_price),
                                    rupiah(h.new_price),
                                    h.changed_by?.name ?? '—',
                                ])}
                                right={[2, 3]}
                            />
                        )}
                    </Panel>
                </div>

                <div className="flex flex-col gap-4">
                    <Panel className="overflow-hidden">
                        <div className="bg-muted flex aspect-square items-center justify-center">
                            {p.image_url ? (
                                <img src={p.image_url} alt={p.name} className="size-full object-cover" />
                            ) : (
                                <ImageOff className="text-muted-foreground size-10" />
                            )}
                        </div>
                    </Panel>
                    <Panel title="QR Code produk" description="Bisa dipindai dari kamera HP untuk membuka/menambah produk.">
                        <div className="flex justify-center bg-white p-4">
                            <img src={`/products/${p.id}/qrcode`} alt="QR code" className="size-40" />
                        </div>
                    </Panel>
                    <Panel title="Detail">
                        <dl className="divide-y text-sm">
                            {[
                                ['Kategori', p.category?.name ?? '—'],
                                ['Merek', p.brand?.name ?? '—'],
                                ['Satuan dasar', `${p.base_unit.code} — ${p.base_unit.name}`],
                                ['Lokasi rak', p.rack_location ?? '—'],
                                ['Pajak jual / beli', `${number(p.sales_tax_rate)}% / ${number(p.purchase_tax_rate)}%`],
                                ...(can.view_cost ? [['Harga beli terakhir', rupiah(p.last_purchase_price)]] : []),
                                ['Dijual / dibeli', `${p.is_sellable ? 'Ya' : 'Tidak'} / ${p.is_purchasable ? 'Ya' : 'Tidak'}`],
                                ['Tampil di POS', p.show_in_pos ? 'Ya' : 'Tidak'],
                                ['Nomor seri', p.use_serial ? 'Ya' : 'Tidak'],
                                ['Dibuat', dateTime(p.created_at)],
                                ['Diperbarui', dateTime(p.updated_at)],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-3 px-4 py-2">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right">{v}</dd>
                                </div>
                            ))}
                        </dl>
                    </Panel>
                    {p.suppliers.length > 0 && (
                        <Panel title="Supplier">
                            <ul className="divide-y text-sm">
                                {p.suppliers.map((x) => (
                                    <li key={x.id} className="flex justify-between gap-2 px-4 py-2">
                                        <span>
                                            {x.supplier.name} {x.is_primary && <span className="text-primary text-xs">(utama)</span>}
                                        </span>
                                        <span className="text-muted-foreground text-xs">{x.lead_time_days} hari</span>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                    {p.description && (
                        <Panel title="Deskripsi">
                            <p className="px-4 py-3 text-sm whitespace-pre-line">{p.description}</p>
                        </Panel>
                    )}
                </div>
            </div>

            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title="Hapus produk ini?"
                description="Jika produk sudah memiliki histori transaksi, produk hanya dinonaktifkan agar laporan & kartu stok tetap utuh."
                confirmLabel="Hapus"
                destructive
                processing={deleting}
                onConfirm={() => router.delete(`/products/${p.id}`, { onStart: () => setDeleting(true), onFinish: () => setDeleting(false) })}
            />
        </AppLayout>
    );
}

function Stat({ label, value, hint, tone }: { label: string; value: string; hint?: string; tone?: 'good' | 'bad' | 'warn' }) {
    return (
        <div className="bg-card rounded-xl border p-4">
            <div className="text-muted-foreground text-sm">{label}</div>
            <div
                className={cn(
                    'tabular mt-1 text-xl font-semibold',
                    tone === 'good' && 'text-success',
                    tone === 'bad' && 'text-destructive',
                    tone === 'warn' && 'text-warning',
                )}
            >
                {value}
            </div>
            {hint && <div className="text-muted-foreground mt-1 text-xs">{hint}</div>}
        </div>
    );
}

function Rows({ head, rows, right = [] }: { head: string[]; rows: (string | number)[][]; right?: number[] }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                    <tr>
                        {head.map((h, i) => (
                            <th key={h} className={cn('px-4 py-2 text-left font-semibold', right.includes(i) && 'text-right')}>
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {rows.map((r, i) => (
                        <tr key={i}>
                            {r.map((c, j) => (
                                <td key={j} className={cn('px-4 py-2', right.includes(j) && 'tabular text-right')}>
                                    {c}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
