import { DocStatus, useIdempotency } from '@/components/app/inventory';
import { EmptyState, Field, PageHeader, Pagination, Panel, SelectInput, SwitchField, useFilters } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { ClipboardCheck, LoaderCircle, Plus } from 'lucide-react';
import { useState } from 'react';

interface Row {
    id: number;
    number: string;
    date: string;
    warehouse: string | null;
    items_count: number;
    status: string;
    status_label: string;
    total_difference_value: string | null;
    creator: string | null;
    approver: string | null;
}

interface Props {
    opnames: Paginated<Row>;
    filters: { status: string };
    statuses: Option[];
    warehouses: Option[];
    categories: Option[];
    can: { create: boolean };
}

export default function OpnamesIndex({ opnames, filters, statuses, warehouses, categories, can }: Props) {
    const [f, setF] = useFilters(filters);
    const [open, setOpen] = useState(false);
    const idem = useIdempotency();
    const form = useForm({
        warehouse_id: warehouses[0]?.value ?? '',
        date: new Date().toISOString().slice(0, 10),
        category_id: '',
        only_with_stock: false as boolean,
        notes: '',
    });

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Inventory', href: '/inventory' },
                { title: 'Stock opname', href: '/inventory/opnames' },
            ]}
        >
            <Head title="Stock opname" />
            <PageHeader
                icon={ClipboardCheck}
                title="Stock opname"
                description="Hitung stok fisik, bandingkan dengan stok sistem, lalu ajukan penyesuaian. Selisih baru memengaruhi stok setelah disetujui, dan histori tidak dihapus."
                actions={
                    can.create && (
                        <Button onClick={() => setOpen(true)}>
                            <Plus /> Mulai opname
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="border-b p-3">
                    <SelectInput
                        className="sm:w-60"
                        value={f.status}
                        onChange={(status) => setF({ status })}
                        options={statuses}
                        allowEmpty
                        emptyLabel="Semua status"
                        placeholder="Status"
                    />
                </div>
                {opnames.data.length === 0 ? (
                    <EmptyState
                        icon={ClipboardCheck}
                        title="Belum ada stock opname"
                        description="Lakukan opname rutin (mis. tiap bulan) agar stok sistem selalu sama dengan stok fisik."
                        action={
                            can.create && (
                                <Button onClick={() => setOpen(true)}>
                                    <Plus /> Mulai opname
                                </Button>
                            )
                        }
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>No. opname</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Gudang</TableHead>
                                <TableHead className="text-right">Barang</TableHead>
                                <TableHead className="hidden text-right sm:table-cell">Nilai selisih</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {opnames.data.map((o) => (
                                <TableRow key={o.id} className="cursor-pointer" onClick={() => router.visit(`/inventory/opnames/${o.id}`)}>
                                    <TableCell className="font-mono text-xs font-medium">{o.number}</TableCell>
                                    <TableCell>{date(o.date, 'short')}</TableCell>
                                    <TableCell>{o.warehouse}</TableCell>
                                    <TableCell className="tabular text-right">{o.items_count}</TableCell>
                                    <TableCell
                                        className={cn(
                                            'tabular hidden text-right sm:table-cell',
                                            Number(o.total_difference_value) < 0 && 'text-destructive',
                                            Number(o.total_difference_value) > 0 && 'text-success',
                                        )}
                                    >
                                        {o.total_difference_value === null ? '—' : rupiah(o.total_difference_value)}
                                    </TableCell>
                                    <TableCell>
                                        <DocStatus status={o.status} label={o.status_label} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <Pagination data={opnames} />
            </Panel>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-md">
                    <form
                        className="grid gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/inventory/opnames', { headers: idem.headers(), onSuccess: () => idem.renew() });
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>Mulai stock opname</DialogTitle>
                            <DialogDescription>
                                Sistem mencatat stok saat ini sebagai pembanding, lalu Anda mengisi hasil hitung fisik.
                            </DialogDescription>
                        </DialogHeader>
                        <Field label="Gudang" required error={form.errors.warehouse_id}>
                            <SelectInput value={form.data.warehouse_id} onChange={(v) => form.setData('warehouse_id', v)} options={warehouses} />
                        </Field>
                        <Field label="Tanggal" required error={form.errors.date}>
                            <Input type="date" className="h-9" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                        </Field>
                        <Field label="Kategori" help="Kosongkan untuk menghitung semua produk">
                            <SelectInput
                                value={form.data.category_id}
                                onChange={(v) => form.setData('category_id', v)}
                                options={categories}
                                allowEmpty
                                emptyLabel="Semua kategori"
                            />
                        </Field>
                        <SwitchField
                            label="Hanya produk yang punya stok di sistem"
                            checked={form.data.only_with_stock}
                            onChange={(v) => form.setData('only_with_stock', v)}
                        />
                        <Field label="Catatan">
                            <Textarea value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                        <DialogFooter className="gap-2">
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                Batal
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && <LoaderCircle className="animate-spin" />} Mulai
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
