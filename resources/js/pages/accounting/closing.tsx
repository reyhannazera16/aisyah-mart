import { Field, PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date } from '@/lib/format';
import { Head, useForm } from '@inertiajs/react';
import { Lock, LockOpen } from 'lucide-react';

export default function Closing({ locked_until, can }: { locked_until: string | null; can: { close: boolean; reopen: boolean } }) {
    const lastMonthEnd = new Date(new Date().getFullYear(), new Date().getMonth(), 0);
    const iso = new Date(lastMonthEnd.getTime() - lastMonthEnd.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    const form = useForm({ locked_until: locked_until && locked_until > iso ? locked_until : iso, password: '', reason: '' });
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Tutup buku', href: '#' },
            ]}
        >
            <Head title="Tutup buku" />
            <PageHeader
                icon={Lock}
                title="Tutup buku"
                description="Mengunci periode yang laporannya sudah final. Setelah dikunci, transaksi (penjualan, pembelian, stok, kas, jurnal) tidak bisa diberi tanggal di periode tersebut — mencegah angka laporan berubah diam-diam."
            />
            <Panel className="p-5">
                <div className="flex items-center gap-3">
                    {locked_until ? <Lock className="text-primary size-8" /> : <LockOpen className="text-muted-foreground size-8" />}
                    <div>
                        <div className="text-muted-foreground text-sm">Periode terkunci sampai</div>
                        <div className="text-xl font-semibold">{locked_until ? date(locked_until) : 'Belum ada periode yang ditutup'}</div>
                    </div>
                </div>
            </Panel>
            {can.close && (
                <Panel
                    title="Tutup periode"
                    description={
                        can.reopen
                            ? 'Sebagai Super Administrator, Anda juga dapat memundurkan tanggal untuk membuka kembali periode.'
                            : 'Hanya Super Administrator yang dapat membuka kembali periode.'
                    }
                >
                    <form
                        className="grid max-w-md gap-4 p-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/accounting/closing', { onSuccess: () => form.reset('password') });
                        }}
                    >
                        <Field
                            label="Kunci sampai tanggal"
                            required
                            error={form.errors.locked_until}
                            help="Biasanya akhir bulan yang sudah selesai direkonsiliasi."
                        >
                            <Input
                                type="date"
                                className="h-9"
                                value={form.data.locked_until}
                                onChange={(e) => form.setData('locked_until', e.target.value)}
                            />
                        </Field>
                        <Field label="Catatan">
                            <Textarea
                                value={form.data.reason}
                                onChange={(e) => form.setData('reason', e.target.value)}
                                placeholder="Contoh: Laporan Oktober sudah final"
                            />
                        </Field>
                        <Field label="Password Anda" required error={form.errors.password}>
                            <Input
                                type="password"
                                className="h-9"
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                            />
                        </Field>
                        <Button disabled={form.processing} className="w-fit">
                            <Lock /> Kunci periode
                        </Button>
                    </form>
                </Panel>
            )}
        </AppLayout>
    );
}
