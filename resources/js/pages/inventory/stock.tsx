import { qty } from '@/components/app/inventory';
import { EmptyState, InfoTip, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, Boxes, ClipboardCheck, PackagePlus, PackageX, Wallet } from 'lucide-react';

interface Row {
    id: number;
    sku: string;
    name: string;
    category: string | null;
    unit: string | null;
    qty: string;
    min_stock: string;
    cost: string | null;
    value: string | null;
    warehouses: { name: string; qty: string }[];
}

interface Props {
    rows: Paginated<Row>;
    summary: { products: number; value: string | null; low: number; empty: number };
    filters: { q: string; warehouse_id: string; category_id: string; status: string };
    options: { warehouses: Option[]; categories: Option[] };
    can: { view_cost: boolean; stock_in: boolean; opname: boolean };
}

export default function Stock({ rows, summary, filters, options, can }: Props) {
    const [f, setF] = useFilters(filters);
    const whName = options.warehouses.find((w) => w.value === f.warehouse_id)?.label;

    const cards = [
        {
            label: 'Produk dilacak',
            value: summary.products.toLocaleString('id-ID'),
            icon: Boxes,
            status: '',
            tip: 'Jumlah produk aktif yang stoknya dihitung.',
        },
        ...(can.view_cost
            ? [
                  {
                      label: 'Nilai persediaan',
                      value: rupiah(summary.value),
                      icon: Wallet,
                      status: '',
                      tip: 'Total modal barang yang masih ada di gudang (qty × HPP). Belum terjual, jadi bukan HPP penjualan.',
                  },
              ]
            : []),
        {
            label: 'Stok menipis',
            value: summary.low.toLocaleString('id-ID'),
            icon: AlertTriangle,
            status: 'low',
            tip: 'Stok di bawah atau sama dengan stok minimum.',
            tone: 'text-warning',
        },
        {
            label: 'Stok habis',
            value: summary.empty.toLocaleString('id-ID'),
            icon: PackageX,
            status: 'empty',
            tip: 'Stok 0 atau kurang.',
            tone: 'text-destructive',
        },
    ];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Stok barang', href: '/inventory' },
            ]}
        >
            <Head title="Stok barang" />
            <PageHeader
                icon={Boxes}
                title="Stok barang"
                description={`Saldo stok ${whName ? `di ${whName}` : 'semua gudang'}, dihitung dari kartu stok. Klik produk untuk melihat histori keluar-masuknya.`}
                actions={
                    <>
                        {can.opname && (
                            <Button variant="outline" asChild>
                                <Link href="/inventory/opnames">
                                    <ClipboardCheck /> Stock opname
                                </Link>
                            </Button>
                        )}
                        {can.stock_in && (
                            <Button asChild>
                                <Link href="/inventory/in/create">
                                    <PackagePlus /> Barang masuk
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {cards.map((c) => (
                    <button
                        key={c.label}
                        type="button"
                        onClick={() => setF({ status: f.status === c.status ? '' : c.status })}
                        className={cn(
                            'bg-card rounded-xl border p-4 text-left transition-shadow hover:shadow-sm',
                            c.status && f.status === c.status && 'ring-primary ring-2',
                        )}
                    >
                        <div className="text-muted-foreground flex items-center justify-between text-sm">
                            <span className="flex items-center gap-1">
                                {c.label} <InfoTip text={c.tip} />
                            </span>
                            <c.icon className={cn('size-4', 'tone' in c && c.tone)} />
                        </div>
                        <div className={cn('tabular mt-1 text-xl font-semibold', 'tone' in c && Number(c.value) > 0 && c.tone)}>{c.value}</div>
                    </button>
                ))}
            </div>

            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Cari nama, SKU, atau scan barcode…" className="lg:w-80" />
                    <SelectInput
                        className="lg:w-48"
                        value={f.warehouse_id}
                        onChange={(warehouse_id) => setF({ warehouse_id })}
                        options={options.warehouses}
                        allowEmpty
                        emptyLabel="Semua gudang"
                        placeholder="Gudang"
                    />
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
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={[
                            { value: 'available', label: 'Ada stok' },
                            { value: 'low', label: 'Menipis' },
                            { value: 'empty', label: 'Habis' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua stok"
                        placeholder="Status"
                    />
                </div>
                {rows.data.length === 0 ? (
                    <EmptyState
                        icon={Boxes}
                        title="Tidak ada produk"
                        description="Produk yang dilacak stoknya akan muncul di sini. Catat stok awal lewat Barang Masuk."
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Produk</TableHead>
                                <TableHead className="hidden lg:table-cell">Sebaran gudang</TableHead>
                                <TableHead className="text-right">Stok</TableHead>
                                <TableHead className="hidden text-right md:table-cell">Minimum</TableHead>
                                {can.view_cost && <TableHead className="hidden text-right md:table-cell">HPP</TableHead>}
                                {can.view_cost && <TableHead className="text-right">Nilai</TableHead>}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => {
                                const n = Number(r.qty);
                                const low = n > 0 && Number(r.min_stock) > 0 && n <= Number(r.min_stock);
                                return (
                                    <TableRow
                                        key={r.id}
                                        className="cursor-pointer"
                                        onClick={() =>
                                            router.visit(`/inventory/card/${r.id}${f.warehouse_id ? `?warehouse_id=${f.warehouse_id}` : ''}`)
                                        }
                                    >
                                        <TableCell>
                                            <div className="font-medium">{r.name}</div>
                                            <div className="text-muted-foreground text-xs">
                                                {r.sku}
                                                {r.category ? ` · ${r.category}` : ''}
                                            </div>
                                        </TableCell>
                                        <TableCell className="hidden lg:table-cell">
                                            <div className="flex flex-wrap gap-1">
                                                {r.warehouses.map((w) => (
                                                    <span key={w.name} className="bg-muted rounded px-1.5 py-0.5 text-xs">
                                                        {w.name}: <b className="tabular">{qty(w.qty)}</b>
                                                    </span>
                                                ))}
                                            </div>
                                        </TableCell>
                                        <TableCell
                                            className={cn(
                                                'tabular text-right font-semibold whitespace-nowrap',
                                                n <= 0 && 'text-destructive',
                                                low && 'text-warning',
                                            )}
                                        >
                                            {(low || n <= 0) && <AlertTriangle className="mr-1 inline size-3.5" />}
                                            {qty(r.qty)} <span className="text-muted-foreground text-xs font-normal">{r.unit}</span>
                                        </TableCell>
                                        <TableCell className="tabular text-muted-foreground hidden text-right md:table-cell">
                                            {Number(r.min_stock) > 0 ? qty(r.min_stock) : '—'}
                                        </TableCell>
                                        {can.view_cost && <TableCell className="tabular hidden text-right md:table-cell">{rupiah(r.cost)}</TableCell>}
                                        {can.view_cost && <TableCell className="tabular text-right">{rupiah(r.value)}</TableCell>}
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>
        </AppLayout>
    );
}
