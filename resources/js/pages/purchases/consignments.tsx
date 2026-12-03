import { qty, useIdempotency } from '@/components/app/inventory';
import { LineItems, type Line } from '@/components/app/line-items';
import { ConfirmDialog, EmptyState, Field, PageHeader, Pagination, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { HandHelping, LoaderCircle, PackageMinus, PackagePlus, Receipt } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    number: string;
    type: 'receipt' | 'return' | 'settlement';
    type_label: string;
    date: string;
    supplier: string;
    warehouse: string | null;
    total: string;
    period_from: string | null;
    period_to: string | null;
    invoice: { id: number; number: string; balance_due: string } | null;
}
interface Props {
    rows: Paginated<Row>;
    stock: { id: number; sku: string; name: string; supplier: string; qty: string; value: string }[];
    sold: { product_id: number; name: string; sku: string; qty: string; unit_cost: string; total: string }[];
    filters: { type: string; supplier_id: string; from: string; to: string };
    options: { suppliers: Option[]; warehouses: Option[]; types: Option[] };
    can: { manage: boolean };
}

export default function Consignments({ rows, stock, sold, filters, options, can }: Props) {
    const idem = useIdempotency();
    const [sheet, setSheet] = useState<null | 'receipt' | 'return'>(null);
    const [settling, setSettling] = useState(false);
    const form = useForm({
        supplier_id: filters.supplier_id,
        warehouse_id: options.warehouses[0]?.value ?? '',
        date: new Date().toISOString().slice(0, 10),
        notes: '',
        items: [] as Line[],
    });
    const settle = useForm({ date: new Date().toISOString().slice(0, 10) });
    const go = (patch: Partial<Props['filters']>) =>
        router.get('/purchases/consignments', { ...filters, ...patch }, { preserveState: true, preserveScroll: true });
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setSheet(null), setSettling(false)) };
    const submit = () => {
        form.transform((data) => ({ ...data, items: data.items.map((l) => ({ product_id: l.product_id, qty: l.qty, unit_cost: l.unit_cost })) }));
        form.post(`/purchases/consignments/${sheet}`, opts);
    };
    const soldTotal = sold.reduce((s, r) => s + Number(r.total), 0);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pembelian', href: '/purchases/orders' },
                { title: 'Konsinyasi', href: '/purchases/consignments' },
            ]}
        >
            <Head title="Konsinyasi" />
            <PageHeader
                icon={HandHelping}
                title="Barang titipan (konsinyasi)"
                description="Barang milik supplier yang dijual di toko. Hutang ke supplier baru timbul untuk barang yang terjual, lewat setoran berkala."
                actions={
                    can.manage && (
                        <>
                            <Button variant="outline" onClick={() => (form.reset(), setSheet('return'))}>
                                <PackageMinus /> Retur titipan
                            </Button>
                            <Button onClick={() => (form.reset(), setSheet('receipt'))}>
                                <PackagePlus /> Terima titipan
                            </Button>
                        </>
                    )
                }
            />
            <Panel title="Setoran penjualan titipan" description="Pilih supplier & periode untuk melihat barang titipannya yang terjual.">
                <div className="grid gap-2 p-3 sm:grid-cols-4">
                    <SelectInput
                        value={filters.supplier_id}
                        onChange={(v) => go({ supplier_id: v })}
                        options={options.suppliers}
                        placeholder="Pilih supplier"
                    />
                    <Input type="date" className="h-9" value={filters.from} onChange={(e) => go({ from: e.target.value })} />
                    <Input type="date" className="h-9" value={filters.to} onChange={(e) => go({ to: e.target.value })} />
                    {can.manage && (
                        <Button disabled={!filters.supplier_id || sold.length === 0} onClick={() => setSettling(true)}>
                            <Receipt /> Buat setoran ({rupiah(soldTotal)})
                        </Button>
                    )}
                </div>
                {filters.supplier_id &&
                    (sold.length === 0 ? (
                        <p className="text-muted-foreground border-t px-4 py-6 text-center text-sm">
                            Tidak ada barang titipan supplier ini yang terjual pada periode tersebut.
                        </p>
                    ) : (
                        <table className="w-full border-t text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Barang terjual</th>
                                    <th className="px-4 py-2 text-right">Qty</th>
                                    <th className="px-4 py-2 text-right">Harga titip</th>
                                    <th className="px-4 py-2 text-right">Jumlah</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {sold.map((s) => (
                                    <tr key={s.product_id}>
                                        <td className="px-4 py-1.5">
                                            {s.name} <span className="text-muted-foreground text-xs">{s.sku}</span>
                                        </td>
                                        <td className="tabular px-4 py-1.5 text-right">{qty(s.qty)}</td>
                                        <td className="tabular px-4 py-1.5 text-right">{rupiah(s.unit_cost)}</td>
                                        <td className="tabular px-4 py-1.5 text-right">{rupiah(s.total)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    ))}
            </Panel>
            <div className="grid gap-4 xl:grid-cols-[1fr_380px]">
                <Panel
                    title="Riwayat"
                    actions={
                        <SelectInput
                            className="w-48"
                            value={filters.type}
                            onChange={(v) => go({ type: v })}
                            options={options.types}
                            allowEmpty
                            emptyLabel="Semua jenis"
                        />
                    }
                >
                    {rows.data.length === 0 ? (
                        <EmptyState icon={HandHelping} title="Belum ada transaksi titipan" />
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Nomor</TableHead>
                                    <TableHead>Jenis</TableHead>
                                    <TableHead>Supplier</TableHead>
                                    <TableHead className="text-right">Nilai</TableHead>
                                    <TableHead>Faktur</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.data.map((r) => (
                                    <TableRow key={r.id}>
                                        <TableCell>
                                            <span className="font-mono text-xs font-medium">{r.number}</span>
                                            <div className="text-muted-foreground text-xs">{date(r.date, 'short')}</div>
                                        </TableCell>
                                        <TableCell>
                                            {r.type_label}
                                            {r.period_from && (
                                                <div className="text-muted-foreground text-xs">
                                                    {date(r.period_from, 'short')} – {date(r.period_to as string, 'short')}
                                                </div>
                                            )}
                                        </TableCell>
                                        <TableCell>{r.supplier}</TableCell>
                                        <TableCell className="tabular text-right">{rupiah(r.total)}</TableCell>
                                        <TableCell>
                                            {r.invoice ? (
                                                <Link href={`/purchases/invoices/${r.invoice.id}`} className="text-primary text-xs hover:underline">
                                                    {r.invoice.number}
                                                    {Number(r.invoice.balance_due) > 0 ? ` · sisa ${rupiah(r.invoice.balance_due)}` : ' · lunas'}
                                                </Link>
                                            ) : (
                                                '—'
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                    <Pagination data={rows} />
                </Panel>
                <Panel title="Stok titipan di toko">
                    {stock.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-6 text-center text-sm">Tidak ada stok titipan.</p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {stock.map((s) => (
                                <li key={s.id} className="flex justify-between gap-2 px-4 py-2">
                                    <span className="min-w-0">
                                        <span className="block truncate">{s.name}</span>
                                        <span className="text-muted-foreground text-xs">{s.supplier}</span>
                                    </span>
                                    <span className="tabular text-right">{qty(s.qty)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>

            <Sheet open={!!sheet} onOpenChange={(v) => !v && setSheet(null)}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-3xl">
                    <SheetHeader className="border-b">
                        <SheetTitle>{sheet === 'receipt' ? 'Terima barang titipan' : 'Retur barang titipan'}</SheetTitle>
                        <SheetDescription>
                            {sheet === 'receipt'
                                ? 'Stok bertambah dengan harga titip; dicatat sebagai hutang konsinyasi (belum ditagih).'
                                : 'Sisa barang titipan dikembalikan ke supplier; stok & hutang konsinyasi berkurang.'}
                        </SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-3 p-4 sm:grid-cols-3">
                        <Field label="Supplier" required error={form.errors.supplier_id}>
                            <SelectInput
                                value={form.data.supplier_id}
                                onChange={(v) => form.setData('supplier_id', v)}
                                options={options.suppliers}
                                placeholder="Pilih supplier"
                            />
                        </Field>
                        <Field label="Gudang" required>
                            <SelectInput
                                value={form.data.warehouse_id}
                                onChange={(v) => form.setData('warehouse_id', v)}
                                options={options.warehouses}
                            />
                        </Field>
                        <Field label="Tanggal" required>
                            <Input type="date" className="h-9" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                        </Field>
                    </div>
                    <LineItems
                        lines={form.data.items}
                        onChange={(items) => form.setData('items', items)}
                        columns={{ cost: sheet === 'receipt', unit: false }}
                        pickPrice="cost"
                        pickerTypes="goods"
                    />
                    {Object.values(form.errors)[0] && <p className="text-destructive px-4 text-sm">{Object.values(form.errors)[0]}</p>}
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setSheet(null)}>
                            Batal
                        </Button>
                        <Button disabled={form.processing || !form.data.items.length} onClick={submit}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
            <ConfirmDialog
                open={settling}
                onOpenChange={setSettling}
                title="Buat setoran titipan?"
                description={`Faktur hutang ${rupiah(soldTotal)} ke supplier dibuat untuk barang titipan yang terjual ${date(filters.from, 'short')} – ${date(filters.to, 'short')}.`}
                confirmLabel="Buat faktur setoran"
                processing={settle.processing}
                onConfirm={() => {
                    settle.transform((d) => ({ ...d, supplier_id: filters.supplier_id, from: filters.from, to: filters.to }));
                    settle.post('/purchases/consignments/settlement', opts);
                }}
            >
                <Field label="Tanggal faktur">
                    <Input type="date" className="h-9" value={settle.data.date} onChange={(e) => settle.setData('date', e.target.value)} />
                </Field>
                {Object.values(settle.errors)[0] && <p className="text-destructive text-sm">{Object.values(settle.errors)[0]}</p>}
            </ConfirmDialog>
        </AppLayout>
    );
}
