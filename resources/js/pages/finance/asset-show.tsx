import { ConfirmDialog, Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { Building, LogOut } from 'lucide-react';
import { useState } from 'react';

interface Props {
    asset: {
        id: number;
        code: string;
        name: string;
        category: string | null;
        location: string | null;
        acquisition_date: string;
        depreciation_start: string;
        cost: string;
        residual_value: string;
        useful_life_months: number;
        accumulated_depreciation: string;
        book_value: string;
        monthly: string;
        status: string;
        acquisition_label: string;
        disposed_at: string | null;
        disposal_proceeds: string | null;
        notes: string | null;
        cash_account: { name: string } | null;
        depreciations: { id: number; period: string; amount: string }[];
    };
    cash_accounts: Option[];
    can: { dispose: boolean };
}

export default function AssetShow({ asset: a, cash_accounts, can }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({ date: new Date().toISOString().slice(0, 10), proceeds: '', cash_account_id: cash_accounts[0]?.value ?? '', note: '' });
    const diff = Number(form.data.proceeds || 0) - Number(a.book_value);
    let running = Number(a.accumulated_depreciation) - a.depreciations.reduce((s, d) => s + Number(d.amount), 0);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Aset tetap', href: '/finance/assets' },
                { title: a.code, href: '#' },
            ]}
        >
            <Head title={a.name} />
            <PageHeader
                icon={Building}
                title={a.name}
                description={`${a.code} · ${a.acquisition_label}${a.status === 'disposed' ? ` · dilepas ${date(a.disposed_at as string)}` : ''}`}
                actions={
                    can.dispose && (
                        <Button variant="outline" onClick={() => setOpen(true)}>
                            <LogOut /> Jual / hapus aset
                        </Button>
                    )
                }
            />
            <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
                <Panel
                    title="Riwayat penyusutan"
                    description={`${rupiah(a.monthly)} per bulan selama ${a.useful_life_months} bulan, mulai ${date(a.depreciation_start)}.`}
                >
                    {a.depreciations.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-8 text-center text-sm">Belum ada penyusutan yang dibukukan.</p>
                    ) : (
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Bulan</th>
                                    <th className="px-4 py-2 text-right">Penyusutan</th>
                                    <th className="px-4 py-2 text-right">Akumulasi</th>
                                    <th className="px-4 py-2 text-right">Nilai buku</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {a.depreciations.map((d) => {
                                    running += Number(d.amount);
                                    return (
                                        <tr key={d.id}>
                                            <td className="px-4 py-1.5">{d.period}</td>
                                            <td className="tabular px-4 py-1.5 text-right">{rupiah(d.amount)}</td>
                                            <td className="tabular px-4 py-1.5 text-right">{rupiah(running)}</td>
                                            <td className="tabular px-4 py-1.5 text-right">{rupiah(Number(a.cost) - running)}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    )}
                </Panel>
                <Panel title="Detail">
                    <dl className="divide-y text-sm">
                        {[
                            ['Kategori', a.category ?? '—'],
                            ['Lokasi', a.location ?? '—'],
                            ['Tanggal perolehan', date(a.acquisition_date)],
                            ['Harga perolehan', rupiah(a.cost)],
                            ['Nilai sisa', rupiah(a.residual_value)],
                            ['Akumulasi penyusutan', rupiah(a.accumulated_depreciation)],
                            ['Nilai buku', rupiah(a.book_value)],
                            ['Dibayar dari', a.cash_account?.name ?? '—'],
                            ['Hasil pelepasan', a.disposal_proceeds !== null ? rupiah(a.disposal_proceeds) : '—'],
                        ].map(([k, v]) => (
                            <div key={k} className="flex justify-between gap-2 px-4 py-2">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd className="text-right">{v}</dd>
                            </div>
                        ))}
                    </dl>
                </Panel>
            </div>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Jual / hapus aset"
                description="Jalankan penyusutan sampai bulan ini dulu agar nilai buku akurat. Isi 0 bila aset dihapus (rusak/hilang)."
                confirmLabel="Lepas aset"
                destructive
                processing={form.processing}
                onConfirm={() => form.post(`/finance/assets/${a.id}/dispose`, { preserveScroll: true, onSuccess: () => setOpen(false) })}
            >
                <div className="grid gap-3">
                    <Field label="Tanggal">
                        <Input type="date" className="h-9" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} />
                    </Field>
                    <Field label="Hasil penjualan">
                        <MoneyInput value={form.data.proceeds} onChange={(v) => form.setData('proceeds', v)} />
                    </Field>
                    {Number(form.data.proceeds || 0) > 0 && (
                        <Field label="Diterima di">
                            <SelectInput
                                value={form.data.cash_account_id}
                                onChange={(v) => form.setData('cash_account_id', v)}
                                options={cash_accounts}
                            />
                        </Field>
                    )}
                    <Field label="Catatan">
                        <Input value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                    </Field>
                    <p className={diff < 0 ? 'text-destructive text-sm' : 'text-success text-sm'}>
                        Nilai buku {rupiah(a.book_value)} → {diff < 0 ? 'rugi' : 'laba'} {rupiah(Math.abs(diff))}
                    </p>
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
