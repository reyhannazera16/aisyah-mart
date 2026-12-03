import { useIdempotency } from '@/components/app/inventory';
import { EmptyState, Field, MoneyInput, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Building, Calculator, LoaderCircle, Plus } from 'lucide-react';
import { useState } from 'react';

interface Asset {
    id: number;
    code: string;
    name: string;
    category: string | null;
    location: string | null;
    acquisition_date: string;
    cost: string;
    residual_value: string;
    useful_life_months: number;
    accumulated: string;
    book_value: string;
    monthly: string;
    status: string;
    acquisition: string;
}
interface Props {
    assets: Asset[];
    totals: { cost: string; accumulated: string; book_value: string };
    last_period: string | null;
    filters: { status: string };
    options: { acquisitions: Option[]; cash_accounts: Option[]; categories: string[] };
    can: { manage: boolean };
}

export default function Assets({ assets, totals, last_period, filters, options, can }: Props) {
    const idem = useIdempotency();
    const [open, setOpen] = useState(false);
    const lastMonth = new Date(new Date().getFullYear(), new Date().getMonth(), 0);
    const period = `${lastMonth.getFullYear()}-${String(lastMonth.getMonth() + 1).padStart(2, '0')}`;
    const dep = useForm({ period });
    const form = useForm({
        name: '',
        category: '',
        location: '',
        acquisition: 'cash',
        acquisition_date: new Date().toISOString().slice(0, 10),
        depreciation_start: '',
        cost: '',
        residual_value: '',
        accumulated_depreciation: '',
        useful_life_months: '48',
        cash_account_id: options.cash_accounts[0]?.value ?? '',
        notes: '',
    });
    const d = form.data;
    const existing = d.acquisition === 'opening' || d.acquisition === 'existing';
    const monthly = (Number(d.cost || 0) - Number(d.residual_value || 0)) / Math.max(1, Number(d.useful_life_months || 1));

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Aset tetap', href: '/finance/assets' },
            ]}
        >
            <Head title="Aset tetap" />
            <PageHeader
                icon={Building}
                title="Aset tetap"
                description="Peralatan, kendaraan, bangunan, dll. Penyusutan garis lurus dihitung otomatis tiap awal bulan (atau tekan tombol hitung)."
                actions={
                    can.manage && (
                        <>
                            <div className="flex items-center gap-1">
                                <Input
                                    type="month"
                                    className="h-9 w-36"
                                    value={dep.data.period}
                                    max={period}
                                    onChange={(e) => dep.setData('period', e.target.value)}
                                />
                                <Button
                                    variant="outline"
                                    disabled={dep.processing}
                                    onClick={() => dep.post('/finance/assets/depreciate', { preserveScroll: true })}
                                >
                                    {dep.processing ? <LoaderCircle className="animate-spin" /> : <Calculator />} Hitung penyusutan
                                </Button>
                            </div>
                            <Button onClick={() => (form.reset(), setOpen(true))}>
                                <Plus /> Tambah aset
                            </Button>
                        </>
                    )
                }
            />
            <div className="grid gap-3 sm:grid-cols-3">
                {[
                    ['Harga perolehan', totals.cost],
                    ['Akumulasi penyusutan', totals.accumulated],
                    ['Nilai buku', totals.book_value],
                ].map(([k, v]) => (
                    <div key={k} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">{k}</div>
                        <div className="tabular mt-1 text-xl font-semibold">{rupiah(v)}</div>
                    </div>
                ))}
            </div>
            <Panel
                title="Daftar aset"
                description={last_period ? `Penyusutan terakhir dibukukan s/d ${last_period}.` : 'Penyusutan belum pernah dibukukan.'}
                actions={
                    <SelectInput
                        className="w-40"
                        value={filters.status}
                        onChange={(status) => router.get('/finance/assets', { status }, { preserveState: true })}
                        options={[
                            { value: 'active', label: 'Aktif' },
                            { value: 'disposed', label: 'Sudah dilepas' },
                        ]}
                        allowEmpty
                        emptyLabel="Semua"
                    />
                }
            >
                {assets.length === 0 ? (
                    <EmptyState
                        icon={Building}
                        title="Belum ada aset"
                        description="Aset dari saldo awal Beecloud tercatat sebagai satu nilai buku. Daftarkan rinciannya dengan pilihan “Sudah tercatat di saldo awal impor”."
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Aset</TableHead>
                                <TableHead>Perolehan</TableHead>
                                <TableHead className="text-right">Harga</TableHead>
                                <TableHead className="text-right">Penyusutan/bln</TableHead>
                                <TableHead className="text-right">Akumulasi</TableHead>
                                <TableHead className="text-right">Nilai buku</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {assets.map((a) => (
                                <TableRow key={a.id} className="cursor-pointer" onClick={() => router.visit(`/finance/assets/${a.id}`)}>
                                    <TableCell>
                                        <div className="font-medium">{a.name}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {a.code}
                                            {a.category ? ` · ${a.category}` : ''}
                                            {a.status === 'disposed' ? ' · dilepas' : ''}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {date(a.acquisition_date, 'short')}
                                        <div className="text-muted-foreground text-xs">{a.useful_life_months} bulan</div>
                                    </TableCell>
                                    <TableCell className="tabular text-right">{rupiah(a.cost)}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(a.monthly)}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(a.accumulated)}</TableCell>
                                    <TableCell className="tabular text-right font-medium">{rupiah(a.book_value)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Panel>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                    <SheetHeader className="border-b">
                        <SheetTitle>Tambah aset tetap</SheetTitle>
                        <SheetDescription>Penyusutan per bulan = (harga − nilai sisa) ÷ umur manfaat.</SheetDescription>
                    </SheetHeader>
                    <div className="grid grid-cols-1 gap-4 p-4">
                        <Field label="Nama aset" required error={form.errors.name}>
                            <Input
                                className="h-9"
                                value={d.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="Kulkas display 2 pintu"
                            />
                        </Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Kategori">
                                <Input
                                    className="h-9"
                                    list="asset-cats"
                                    value={d.category}
                                    onChange={(e) => form.setData('category', e.target.value)}
                                    placeholder="Peralatan"
                                />
                                <datalist id="asset-cats">
                                    {options.categories.map((c) => (
                                        <option key={c} value={c} />
                                    ))}
                                </datalist>
                            </Field>
                            <Field label="Lokasi">
                                <Input className="h-9" value={d.location} onChange={(e) => form.setData('location', e.target.value)} />
                            </Field>
                        </div>
                        <Field label="Cara perolehan" required>
                            <SelectInput value={d.acquisition} onChange={(v) => form.setData('acquisition', v)} options={options.acquisitions} />
                        </Field>
                        {d.acquisition === 'cash' && (
                            <Field label="Dibayar dari" required error={form.errors.cash_account_id}>
                                <SelectInput
                                    value={d.cash_account_id}
                                    onChange={(v) => form.setData('cash_account_id', v)}
                                    options={options.cash_accounts}
                                />
                            </Field>
                        )}
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Tanggal perolehan" required error={form.errors.acquisition_date}>
                                <Input
                                    type="date"
                                    className="h-9"
                                    value={d.acquisition_date}
                                    onChange={(e) => form.setData('acquisition_date', e.target.value)}
                                />
                            </Field>
                            <Field label="Mulai disusutkan" help="Kosong = bulan perolehan">
                                <Input
                                    type="date"
                                    className="h-9"
                                    value={d.depreciation_start}
                                    onChange={(e) => form.setData('depreciation_start', e.target.value)}
                                />
                            </Field>
                        </div>
                        <Field label="Harga perolehan" required error={form.errors.cost}>
                            <MoneyInput value={d.cost} onChange={(v) => form.setData('cost', v)} />
                        </Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Umur manfaat (bulan)" required error={form.errors.useful_life_months}>
                                <Input
                                    type="number"
                                    min={1}
                                    className="h-9"
                                    value={d.useful_life_months}
                                    onChange={(e) => form.setData('useful_life_months', e.target.value)}
                                />
                            </Field>
                            <Field label="Nilai sisa">
                                <MoneyInput value={d.residual_value} onChange={(v) => form.setData('residual_value', v)} />
                            </Field>
                        </div>
                        {existing && (
                            <Field
                                label="Akumulasi penyusutan s/d sekarang"
                                help="Untuk aset lama: penyusutan yang sudah terjadi sebelum memakai aplikasi."
                            >
                                <MoneyInput value={d.accumulated_depreciation} onChange={(v) => form.setData('accumulated_depreciation', v)} />
                            </Field>
                        )}
                        <p className="bg-muted rounded-md p-2 text-xs">
                            Penyusutan ≈ <b>{rupiah(Math.max(0, monthly))}</b> per bulan.
                        </p>
                        {Object.values(form.errors)[0] && <p className="text-destructive text-sm">{Object.values(form.errors)[0]}</p>}
                    </div>
                    <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                        <Button variant="outline" onClick={() => setOpen(false)}>
                            Batal
                        </Button>
                        <Button
                            disabled={form.processing}
                            onClick={() =>
                                form.post('/finance/assets', {
                                    preserveScroll: true,
                                    headers: idem.headers(),
                                    onSuccess: () => (idem.renew(), setOpen(false)),
                                })
                            }
                        >
                            {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
        </AppLayout>
    );
}
