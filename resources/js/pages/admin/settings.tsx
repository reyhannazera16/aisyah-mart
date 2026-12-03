import { ConfirmDialog, Field, MoneyInput, PageHeader, Panel, SelectInput, SwitchField } from '@/components/app/page';
import { QrisSettings, type QrisInfo } from '@/components/app/qris-settings';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { Head, router, useForm } from '@inertiajs/react';
import { Calculator, ImagePlus, LoaderCircle, Lock, Settings } from 'lucide-react';
import { FormEvent, useState } from 'react';

type Settings = Record<string, boolean | number | string | number[]>;

interface Props {
    qris: QrisInfo;
    business: {
        name: string;
        legal_name: string | null;
        address: string | null;
        city: string | null;
        phone: string | null;
        email: string | null;
        tax_number: string | null;
        costing_method: 'moving_average' | 'fifo';
        logo_url: string | null;
        costing_locked: boolean;
    };
    settings: Settings;
    can: { manage: boolean; costing: boolean; negative_stock: boolean };
}

type Def = {
    key: string;
    label: string;
    help?: string;
    type: 'bool' | 'number' | 'money' | 'text' | 'textarea' | 'select';
    options?: { value: string; label: string }[];
    perm?: 'negative_stock';
};

const groups: { id: string; title: string; items: Def[] }[] = [
    {
        id: 'umum',
        title: 'Umum',
        items: [
            { key: 'auto_number', label: 'Penomoran dokumen otomatis', help: 'Nomor transaksi dibuat otomatis, mis. PJ/2611/00001.', type: 'bool' },
            { key: 'price_includes_tax', label: 'Harga sudah termasuk pajak', help: 'Harga jual yang diinput sudah termasuk PPN.', type: 'bool' },
            { key: 'default_tax_rate', label: 'Tarif PPN default (%)', type: 'number' },
            {
                key: 'use_channel',
                label: 'Gunakan channel penjualan',
                help: 'Untuk analisa omzet per channel (toko, marketplace, dll.).',
                type: 'bool',
            },
            { key: 'require_channel', label: 'Wajib isi channel di setiap transaksi', type: 'bool' },
            { key: 'require_salesman', label: 'Wajib isi salesman di setiap transaksi', type: 'bool' },
            {
                key: 'use_serial_number',
                label: 'Gunakan nomor seri produk',
                help: 'Menampilkan pilihan "Pakai nomor seri" di form produk. Unit dilacak di Persediaan → Nomor Seri.',
                type: 'bool',
            },
            { key: 'rounding_enabled', label: 'Pembulatan total transaksi', help: 'Total belanja dibulatkan agar mudah dibayar.', type: 'bool' },
            {
                key: 'rounding_unit',
                label: 'Pembulatan ke kelipatan',
                type: 'select',
                options: [
                    { value: '100', label: 'Rp100' },
                    { value: '500', label: 'Rp500' },
                    { value: '1000', label: 'Rp1.000' },
                ],
            },
            { key: 'default_period_days_list', label: 'Periode default daftar transaksi (hari)', type: 'number' },
            { key: 'default_period_days_report', label: 'Periode default laporan (hari)', type: 'number' },
            { key: 'default_period_days_dashboard', label: 'Periode default dashboard (hari)', type: 'number' },
        ],
    },
    {
        id: 'persediaan',
        title: 'Persediaan',
        items: [
            {
                key: 'allow_negative_stock',
                label: 'Izinkan stok negatif',
                help: 'Tidak disarankan. Penjualan tetap boleh walau stok di sistem habis. Hanya administrator.',
                type: 'bool',
                perm: 'negative_stock',
            },
            {
                key: 'inventory_approval',
                label: 'Persetujuan untuk transfer & opname',
                help: 'Transfer gudang dan penyesuaian stok perlu disetujui atasan.',
                type: 'bool',
            },
            { key: 'show_warehouse_per_line', label: 'Pilih gudang per baris barang', type: 'bool' },
            { key: 'low_stock_alert', label: 'Notifikasi stok menipis', type: 'bool' },
        ],
    },
    {
        id: 'pembelian',
        title: 'Pembelian',
        items: [
            { key: 'purchase_approval', label: 'Persetujuan Purchase Order', help: 'PO harus disetujui sebelum barang bisa diterima.', type: 'bool' },
            { key: 'purchase_allow_zero_price', label: 'Izinkan harga beli Rp0', type: 'bool' },
            {
                key: 'supplier_default_term_type',
                label: 'Termin default supplier baru',
                type: 'select',
                options: [
                    { value: 'cash', label: 'Tunai' },
                    { value: 'credit', label: 'Tempo' },
                ],
            },
            { key: 'supplier_default_term_days', label: 'Lama tempo default supplier (hari)', type: 'number' },
        ],
    },
    {
        id: 'penjualan',
        title: 'Penjualan',
        items: [
            { key: 'sale_allow_zero_price', label: 'Izinkan harga jual Rp0', type: 'bool' },
            {
                key: 'sales_order_approval',
                label: 'Persetujuan Sales Order',
                help: 'SO di atas batas nilai, atau yang membuat piutang pelanggan melewati limit kredit, harus disetujui (izin "Setujui Sales Order") sebelum dikirim.',
                type: 'bool',
            },
            { key: 'sales_order_approval_threshold', label: 'Batas nilai SO yang perlu disetujui (Rp, 0 = semua SO)', type: 'number' },
            { key: 'confirm_manual_price_change', label: 'Konfirmasi saat harga jual diubah manual', type: 'bool' },
            {
                key: 'customer_default_term_type',
                label: 'Termin default pelanggan baru',
                type: 'select',
                options: [
                    { value: 'cash', label: 'Tunai' },
                    { value: 'credit', label: 'Tempo' },
                ],
            },
            { key: 'customer_default_term_days', label: 'Lama tempo default pelanggan (hari)', type: 'number' },
            { key: 'allow_negative_cash', label: 'Izinkan saldo kas minus', type: 'bool' },
            {
                key: 'proof_required',
                label: 'Wajib lampirkan bukti transaksi (biaya, penerimaan barang, pembayaran, barang masuk/keluar, pelunasan piutang)',
                type: 'bool',
            },
        ],
    },
    {
        id: 'pos',
        title: 'Kasir (POS)',
        items: [
            { key: 'pos_merge_same_item', label: 'Gabungkan qty jika barang sama di-scan ulang', type: 'bool' },
            { key: 'pos_require_opening_cash', label: 'Wajib isi modal awal saat buka kasir', type: 'bool' },
            { key: 'pos_default_opening_cash', label: 'Modal awal default', type: 'money' },
            {
                key: 'pos_blind_closing',
                label: 'Setor buta saat tutup kasir',
                help: 'Kasir menghitung uang fisik tanpa melihat angka sistem.',
                type: 'bool',
            },
            { key: 'pos_require_reference_non_cash', label: 'Wajib isi no. referensi untuk non-tunai', type: 'bool' },
            { key: 'pos_auto_print', label: 'Cetak struk otomatis setelah bayar', type: 'bool' },
            {
                key: 'pos_offline_enabled',
                label: 'Mode semi-offline',
                help: 'Saat internet putus, kasir tetap bisa jualan tunai/non-tunai dengan katalog tersimpan; transaksi dikirim otomatis saat online.',
                type: 'bool',
            },
            {
                key: 'loyalty_enabled',
                label: 'Poin member',
                help: 'Pelanggan terdaftar mendapat poin dari belanja dan bisa memakainya sebagai potongan di kasir.',
                type: 'bool',
            },
            { key: 'loyalty_earn_per', label: 'Belanja per 1 poin (Rp)', type: 'money' },
            { key: 'loyalty_point_value', label: 'Nilai 1 poin saat dipakai (Rp)', type: 'money' },
            { key: 'loyalty_min_redeem', label: 'Minimal poin sekali pakai', type: 'number' },
            {
                key: 'scale_barcode_enabled',
                label: 'Barcode timbangan digital',
                help: 'Label timbangan EAN-13: 2 digit awalan + kode PLU (SKU/barcode produk) + berat gram atau harga.',
                type: 'bool',
            },
            { key: 'scale_barcode_prefix', label: 'Awalan barcode timbangan (pisahkan koma)', type: 'text' },
            {
                key: 'scale_barcode_plu_length',
                label: 'Panjang kode PLU',
                type: 'select',
                options: [
                    { value: '4', label: '4 digit' },
                    { value: '5', label: '5 digit' },
                    { value: '6', label: '6 digit' },
                ],
            },
            {
                key: 'scale_barcode_mode',
                label: 'Isi barcode timbangan',
                type: 'select',
                options: [
                    { value: 'weight', label: 'Berat (gram)' },
                    { value: 'price', label: 'Harga (Rp)' },
                ],
            },
        ],
    },
    {
        id: 'struk',
        title: 'Struk & Invoice',
        items: [
            {
                key: 'receipt_paper',
                label: 'Ukuran kertas default',
                type: 'select',
                options: [
                    { value: '58mm', label: 'Thermal 58mm' },
                    { value: '80mm', label: 'Thermal 80mm' },
                    { value: 'A4', label: 'A4' },
                ],
            },
            { key: 'receipt_header', label: 'Teks tambahan di atas struk', type: 'textarea' },
            { key: 'receipt_footer', label: 'Teks di bawah struk', type: 'textarea' },
            { key: 'receipt_show_logo', label: 'Tampilkan logo', type: 'bool' },
            { key: 'receipt_show_qr', label: 'Tampilkan QR code nomor resi', type: 'bool' },
        ],
    },
];

export default function SettingsPage({ business, settings, can, qris }: Props) {
    const [preview, setPreview] = useState(business.logo_url);
    const biz = useForm({
        name: business.name ?? '',
        legal_name: business.legal_name ?? '',
        address: business.address ?? '',
        city: business.city ?? '',
        phone: business.phone ?? '',
        email: business.email ?? '',
        tax_number: business.tax_number ?? '',
        logo: null as File | null,
    });
    const [values, setValues] = useState<Settings>(settings);
    const [saving, setSaving] = useState(false);
    const [costOpen, setCostOpen] = useState(false);
    const cost = useForm({ costing_method: business.costing_method === 'fifo' ? 'moving_average' : 'fifo', reason: '', password: '' });

    const saveBusiness = (e: FormEvent) => {
        e.preventDefault();
        biz.post('/admin/settings/business', { forceFormData: true, preserveScroll: true });
    };
    const saveSettings = () =>
        router.put(
            '/admin/settings',
            { settings: values },
            { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) },
        );
    const dirty = JSON.stringify(values) !== JSON.stringify(settings);

    const renderItem = (d: Def) => {
        const v = values[d.key];
        const disabled = !can.manage || (d.perm === 'negative_stock' && !can.negative_stock);
        const set = (val: Settings[string]) => setValues((s) => ({ ...s, [d.key]: val }));
        if (d.type === 'bool')
            return <SwitchField key={d.key} label={d.label} help={d.help} checked={Boolean(v)} onChange={set} disabled={disabled} />;
        return (
            <Field key={d.key} label={d.label} help={d.help} className="rounded-lg border p-3">
                {d.type === 'select' ? (
                    <SelectInput value={String(v)} onChange={(x) => set(/^\d+$/.test(x) ? Number(x) : x)} options={d.options!} disabled={disabled} />
                ) : d.type === 'textarea' ? (
                    <Textarea value={String(v ?? '')} onChange={(e) => set(e.target.value)} disabled={disabled} />
                ) : d.type === 'money' ? (
                    <MoneyInput value={String(v ?? 0)} onChange={(x) => set(Number(x || 0))} disabled={disabled} />
                ) : (
                    <Input
                        className="h-9"
                        type="number"
                        min={0}
                        value={String(v ?? '')}
                        onChange={(e) => set(Number(e.target.value))}
                        disabled={disabled}
                    />
                )}
            </Field>
        );
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Pengaturan', href: '/admin/settings' }]}>
            <Head title="Pengaturan" />
            <PageHeader
                icon={Settings}
                title="Pengaturan"
                description="Profil bisnis, metode HPP, dan aturan operasional. Setiap perubahan tercatat di audit log."
            />

            <Tabs defaultValue="profil">
                <TabsList>
                    <TabsTrigger value="profil">Profil bisnis</TabsTrigger>
                    <TabsTrigger value="hpp">Metode HPP</TabsTrigger>
                    <TabsTrigger value="qris">QRIS</TabsTrigger>
                    {groups.map((g) => (
                        <TabsTrigger key={g.id} value={g.id}>
                            {g.title}
                        </TabsTrigger>
                    ))}
                </TabsList>

                <TabsContent value="profil">
                    <form onSubmit={saveBusiness}>
                        <Panel
                            title="Profil bisnis"
                            description="Ditampilkan di struk, invoice, dan laporan."
                            actions={
                                can.manage && (
                                    <Button size="sm" type="submit" disabled={biz.processing}>
                                        {biz.processing && <LoaderCircle className="animate-spin" />} Simpan
                                    </Button>
                                )
                            }
                        >
                            <div className="grid gap-4 p-4 md:grid-cols-[180px_1fr] md:p-5">
                                <label className="bg-muted/40 flex aspect-square cursor-pointer flex-col items-center justify-center overflow-hidden rounded-xl border border-dashed">
                                    {preview ? (
                                        <img src={preview} alt="Logo" className="size-full object-contain p-2" />
                                    ) : (
                                        <>
                                            <ImagePlus className="text-muted-foreground size-7" />
                                            <span className="text-muted-foreground mt-1 text-xs">Unggah logo</span>
                                        </>
                                    )}
                                    <input
                                        type="file"
                                        accept="image/png,image/jpeg,image/webp"
                                        className="hidden"
                                        disabled={!can.manage}
                                        onChange={(e) => {
                                            const f = e.target.files?.[0] ?? null;
                                            biz.setData('logo', f);
                                            if (f) setPreview(URL.createObjectURL(f));
                                        }}
                                    />
                                </label>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field label="Nama bisnis" required error={biz.errors.name}>
                                        <Input
                                            className="h-9"
                                            disabled={!can.manage}
                                            value={biz.data.name}
                                            onChange={(e) => biz.setData('name', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="Nama badan usaha" error={biz.errors.legal_name}>
                                        <Input
                                            className="h-9"
                                            disabled={!can.manage}
                                            value={biz.data.legal_name}
                                            onChange={(e) => biz.setData('legal_name', e.target.value)}
                                            placeholder="PT / CV …"
                                        />
                                    </Field>
                                    <Field label="Alamat" error={biz.errors.address} className="sm:col-span-2">
                                        <Textarea
                                            disabled={!can.manage}
                                            value={biz.data.address}
                                            onChange={(e) => biz.setData('address', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="Kota" error={biz.errors.city}>
                                        <Input
                                            className="h-9"
                                            disabled={!can.manage}
                                            value={biz.data.city}
                                            onChange={(e) => biz.setData('city', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="Telepon" error={biz.errors.phone}>
                                        <Input
                                            className="h-9"
                                            disabled={!can.manage}
                                            value={biz.data.phone}
                                            onChange={(e) => biz.setData('phone', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="Email" error={biz.errors.email}>
                                        <Input
                                            className="h-9"
                                            type="email"
                                            disabled={!can.manage}
                                            value={biz.data.email}
                                            onChange={(e) => biz.setData('email', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="NPWP" error={biz.errors.tax_number}>
                                        <Input
                                            className="h-9"
                                            disabled={!can.manage}
                                            value={biz.data.tax_number}
                                            onChange={(e) => biz.setData('tax_number', e.target.value)}
                                        />
                                    </Field>
                                    {biz.errors.logo && <p className="text-destructive text-xs sm:col-span-2">{biz.errors.logo}</p>}
                                </div>
                            </div>
                        </Panel>
                    </form>
                </TabsContent>

                <TabsContent value="hpp">
                    <Panel title="Metode perhitungan HPP" description="Menentukan bagaimana modal (HPP) barang terjual dihitung.">
                        <div className="grid gap-3 p-4 md:grid-cols-2 md:p-5">
                            {[
                                {
                                    v: 'moving_average',
                                    t: 'Rata-rata tertimbang bergerak (disarankan)',
                                    d: 'HPP = (nilai stok lama + nilai pembelian baru) ÷ (qty lama + qty baru). Stabil dan mudah dipahami.',
                                },
                                {
                                    v: 'fifo',
                                    t: 'FIFO — masuk pertama, keluar pertama',
                                    d: 'Barang yang dibeli lebih dulu dianggap terjual lebih dulu. Cocok untuk barang dengan harga beli sering berubah.',
                                },
                            ].map((m) => (
                                <div
                                    key={m.v}
                                    className={`rounded-xl border p-4 ${business.costing_method === m.v ? 'border-primary bg-accent/50' : ''}`}
                                >
                                    <div className="flex items-center gap-2 font-medium">
                                        <Calculator className="text-primary size-4" /> {m.t}
                                    </div>
                                    <p className="text-muted-foreground mt-1 text-sm">{m.d}</p>
                                    {business.costing_method === m.v && <p className="text-primary mt-2 text-xs font-medium">Sedang digunakan</p>}
                                </div>
                            ))}
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 md:px-5">
                            <p className="text-muted-foreground flex items-center gap-2 text-xs">
                                {business.costing_locked && <Lock className="size-3.5" />}
                                {business.costing_locked
                                    ? 'Metode terkunci karena sudah ada transaksi stok — perubahan di tengah jalan membuat HPP tidak konsisten.'
                                    : 'Metode hanya dapat diubah sebelum transaksi stok pertama.'}
                            </p>
                            {can.costing && !business.costing_locked && (
                                <Button size="sm" variant="outline" onClick={() => setCostOpen(true)}>
                                    Ubah metode
                                </Button>
                            )}
                        </div>
                    </Panel>
                </TabsContent>

                <TabsContent value="qris">
                    <QrisSettings qris={qris} canManage={can.manage} />
                </TabsContent>

                {groups.map((g) => (
                    <TabsContent key={g.id} value={g.id}>
                        <Panel
                            title={g.title}
                            actions={
                                can.manage && (
                                    <Button size="sm" disabled={!dirty || saving} onClick={saveSettings}>
                                        {saving && <LoaderCircle className="animate-spin" />} Simpan
                                    </Button>
                                )
                            }
                        >
                            <div className="grid gap-3 p-4 md:grid-cols-2 md:p-5">{g.items.map(renderItem)}</div>
                        </Panel>
                    </TabsContent>
                ))}
            </Tabs>

            <ConfirmDialog
                open={costOpen}
                onOpenChange={setCostOpen}
                title={`Ubah metode HPP ke ${cost.data.costing_method === 'fifo' ? 'FIFO' : 'Rata-rata tertimbang'}?`}
                description="Tindakan ini dicatat di audit log. Masukkan alasan dan password Anda untuk konfirmasi."
                processing={cost.processing}
                onConfirm={() => cost.put('/admin/settings/costing', { preserveScroll: true, onSuccess: () => setCostOpen(false) })}
            >
                <div className="grid gap-3">
                    <Field label="Alasan perubahan" required error={cost.errors.reason}>
                        <Textarea
                            value={cost.data.reason}
                            onChange={(e) => cost.setData('reason', e.target.value)}
                            placeholder="Contoh: Kebijakan akuntansi perusahaan memakai FIFO"
                        />
                    </Field>
                    <Field label="Password Anda" required error={cost.errors.password}>
                        <Input
                            type="password"
                            className="h-9"
                            value={cost.data.password}
                            onChange={(e) => cost.setData('password', e.target.value)}
                        />
                    </Field>
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
