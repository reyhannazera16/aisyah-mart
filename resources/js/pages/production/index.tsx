import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, EmptyState, Field, PageHeader, Pagination, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option, type Paginated } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { BookOpen, Factory, Plus } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    number: string;
    date: string;
    bom: string;
    product: string;
    output_qty: string;
    warehouse: string;
    total_cost: string | null;
    unit_cost: string | null;
    status: string;
    status_label: string;
}

export default function Productions({
    rows,
    filters,
    boms,
    warehouses,
    can,
}: {
    rows: Paginated<Row>;
    filters: { status: string };
    boms: Option[];
    warehouses: Option[];
    can: { manage: boolean };
}) {
    const idem = useIdempotency();
    const [open, setOpen] = useState(false);
    const form = useForm({
        bom_id: boms[0]?.value ?? '',
        warehouse_id: warehouses[0]?.value ?? '',
        date: new Date().toISOString().slice(0, 10),
        batches: '1',
        notes: '',
        post: true as boolean,
    });

    return (
        <AppLayout breadcrumbs={[{ title: 'Produksi', href: '/production' }]}>
            <Head title="Produksi" />
            <PageHeader
                icon={Factory}
                title="Produksi"
                description="Bahan keluar dari stok dan barang jadi masuk sekaligus, dengan HPP dihitung otomatis dari resep."
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href="/production/boms">
                                <BookOpen /> Resep
                            </Link>
                        </Button>
                        {can.manage && (
                            <Button disabled={!boms.length} onClick={() => setOpen(true)}>
                                <Plus /> Produksi baru
                            </Button>
                        )}
                    </>
                }
            />
            <Panel
                actions={
                    <SelectInput
                        className="w-40"
                        value={filters.status}
                        onChange={(status) => router.get('/production', { status }, { preserveState: true })}
                        options={[
                            { value: 'draft', label: 'Draft' },
                            { value: 'posted', label: 'Selesai' },
                            { value: 'void', label: 'Dibatalkan' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua status"
                    />
                }
                title="Riwayat produksi"
            >
                {rows.data.length === 0 ? (
                    <EmptyState icon={Factory} title="Belum ada produksi" description={boms.length ? undefined : 'Buat resep dulu di menu Resep.'} />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nomor</TableHead>
                                <TableHead>Barang jadi</TableHead>
                                <TableHead className="text-right">Hasil</TableHead>
                                <TableHead className="text-right">HPP/unit</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((r) => (
                                <TableRow key={r.id} className="cursor-pointer" onClick={() => router.visit(`/production/${r.id}`)}>
                                    <TableCell>
                                        <span className="font-mono text-xs font-medium">{r.number}</span>
                                        <div className="text-muted-foreground text-xs">{date(r.date, 'short')}</div>
                                    </TableCell>
                                    <TableCell>
                                        {r.product}
                                        <div className="text-muted-foreground text-xs">
                                            {r.bom} · {r.warehouse}
                                        </div>
                                    </TableCell>
                                    <TableCell className="tabular text-right">{qty(r.output_qty)}</TableCell>
                                    <TableCell className="tabular text-right">{r.unit_cost !== null ? rupiah(r.unit_cost) : '—'}</TableCell>
                                    <TableCell>
                                        <DocStatus status={r.status} label={r.status_label} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={rows} />
            </Panel>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Produksi baru"
                description="Jumlah resep × bahan per resep akan dikeluarkan dari stok."
                confirmLabel={form.data.post ? 'Produksi sekarang' : 'Simpan draft'}
                processing={form.processing}
                onConfirm={() => form.post('/production', { headers: idem.headers(), onSuccess: () => (idem.renew(), setOpen(false)) })}
            >
                <div className="grid gap-3">
                    <Field label="Resep" required error={form.errors.bom_id}>
                        <SelectInput value={form.data.bom_id} onChange={(v) => form.setData('bom_id', v)} options={boms} />
                    </Field>
                    <div className="grid grid-cols-2 gap-3">
                        <Field label="Jumlah resep" required error={form.errors.batches}>
                            <Input
                                type="number"
                                min={0}
                                step="any"
                                className="h-9"
                                value={form.data.batches}
                                onChange={(e) => form.setData('batches', e.target.value)}
                            />
                        </Field>
                        <Field label="Tanggal" required>
                            <Input type="date" className="h-9" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                        </Field>
                    </div>
                    <Field label="Gudang" required>
                        <SelectInput value={form.data.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={warehouses} />
                    </Field>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.post} onChange={(e) => form.setData('post', e.target.checked)} /> Langsung
                        selesaikan (stok diperbarui)
                    </label>
                    {Object.values(form.errors)[0] && <p className="text-destructive text-sm">{Object.values(form.errors)[0]}</p>}
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
