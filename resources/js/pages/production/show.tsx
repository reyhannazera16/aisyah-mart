import { DocStatus, qty, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { Head, router, useForm } from '@inertiajs/react';
import { CheckCircle2, Factory, X } from 'lucide-react';
import { useState } from 'react';

interface Props {
    production: {
        id: number;
        number: string;
        date: string;
        status: string;
        status_label: string;
        batches: string;
        output_qty: string;
        material_cost: string | null;
        overhead_cost: string | null;
        total_cost: string | null;
        unit_cost: string | null;
        notes: string | null;
        void_reason: string | null;
        product: { sku: string; name: string };
        warehouse: { name: string };
        bom: { name: string; code: string };
        creator: { name: string } | null;
        items: { id: number; qty: string; cost: string | null; product: { sku: string; name: string; base_unit: { code: string } | null } }[];
    };
    can: { post: boolean; void: boolean };
}

export default function ProductionShow({ production: p, can }: Props) {
    const idem = useIdempotency();
    const [voiding, setVoiding] = useState(false);
    const voidForm = useForm({ reason: '' });
    const opts = { preserveScroll: true, headers: idem.headers(), onSuccess: () => (idem.renew(), setVoiding(false)) };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Produksi', href: '/production' },
                { title: p.number, href: '#' },
            ]}
        >
            <Head title={p.number} />
            <PageHeader
                icon={Factory}
                title={`Produksi ${p.number}`}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        {p.bom.name} × {qty(p.batches)} · {date(p.date)} · <DocStatus status={p.status} label={p.status_label} />
                    </span>
                }
                actions={
                    <>
                        {can.void && (
                            <Button variant="outline" size="sm" onClick={() => setVoiding(true)}>
                                <X /> Batalkan
                            </Button>
                        )}
                        {can.post && (
                            <Button size="sm" onClick={() => router.post(`/production/${p.id}/post`, {}, opts)}>
                                <CheckCircle2 /> Selesaikan produksi
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-[1fr_300px]">
                <Panel title="Bahan dipakai">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-4 py-2 text-left">Bahan</th>
                                <th className="px-4 py-2 text-right">Qty</th>
                                <th className="px-4 py-2 text-right">Nilai</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {p.items.map((i) => (
                                <tr key={i.id}>
                                    <td className="px-4 py-2">
                                        {i.product.name} <span className="text-muted-foreground text-xs">{i.product.sku}</span>
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">
                                        {qty(i.qty)} {i.product.base_unit?.code}
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">{i.cost !== null && p.status !== 'draft' ? rupiah(i.cost) : '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </Panel>
                <Panel title="Hasil">
                    <dl className="divide-y text-sm">
                        {[
                            ['Barang jadi', p.product.name],
                            ['Jumlah hasil', qty(p.output_qty)],
                            ['Gudang', p.warehouse.name],
                            ['Nilai bahan', p.material_cost !== null ? rupiah(p.material_cost) : '—'],
                            ['Biaya overhead', p.overhead_cost !== null ? rupiah(p.overhead_cost) : '—'],
                            ['Total biaya', p.total_cost !== null ? rupiah(p.total_cost) : '—'],
                            ['HPP per unit', p.unit_cost !== null && p.status !== 'draft' ? rupiah(p.unit_cost) : '—'],
                            ['Dibuat oleh', p.creator?.name ?? '—'],
                        ].map(([k, v]) => (
                            <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd className="text-right">{v}</dd>
                            </div>
                        ))}
                    </dl>
                    {p.void_reason && <p className="text-muted-foreground border-t px-4 py-2 text-xs">Alasan batal: {p.void_reason}</p>}
                </Panel>
            </div>
            <ConfirmDialog
                open={voiding}
                onOpenChange={setVoiding}
                title="Batalkan produksi?"
                description="Barang jadi dikeluarkan lagi (stoknya harus masih ada) dan bahan dikembalikan ke stok."
                confirmLabel="Batalkan"
                destructive
                processing={voidForm.processing}
                onConfirm={() => voidForm.post(`/production/${p.id}/void`, opts)}
            >
                <Field label="Alasan" required error={voidForm.errors.reason}>
                    <Input value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
