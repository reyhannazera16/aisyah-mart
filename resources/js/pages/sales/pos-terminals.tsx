import { DocStatus, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, EmptyState, Field, MoneyInput, PageHeader, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { dateTime, rupiah } from '@/lib/format';
import { debounce, useRealtime } from '@/lib/realtime';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { MonitorSmartphone, Settings2 } from 'lucide-react';
import { useMemo, useState } from 'react';

interface OpenSession {
    id: number;
    number: string;
    shift: number | null;
    user: string;
    opened_at: string;
    expected_cash: string;
    warehouse?: string;
}
interface Terminal {
    id: number;
    code: string;
    name: string;
    branch: string | null;
    warehouse: string | null;
    cash_account: string | null;
    is_active: boolean;
    last_download_at: string | null;
    last_upload_at: string | null;
    session: OpenSession | null;
}

/** Status terminal kasir (seperti Beecloud › Terminal Kasir › Status) + Akhiri sesi yang tertinggal. */
export default function PosTerminals({ terminals, loose }: { terminals: Terminal[]; loose: OpenSession[] }) {
    const idem = useIdempotency();
    useRealtime(
        ['sale.*', 'session.*'],
        useMemo(() => debounce(() => router.reload(), 700), []),
    );
    const [ending, setEnding] = useState<(OpenSession & { terminal?: string }) | null>(null);
    const form = useForm({ counted_cash: '', note: '', stay: true });
    const end = (s: OpenSession, terminal?: string) => {
        form.setData({ counted_cash: String(Math.round(Number(s.expected_cash))), note: 'Diakhiri dari monitor terminal', stay: true });
        form.clearErrors();
        setEnding({ ...s, terminal });
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Penjualan', href: '/sales' },
                { title: 'Sesi kasir', href: '/pos/sessions' },
                { title: 'Status terminal', href: '/pos/terminals' },
            ]}
        >
            <Head title="Status terminal kasir" />
            <PageHeader
                icon={MonitorSmartphone}
                title="Status terminal kasir"
                description="Terminal yang sedang dipakai tidak bisa dipilih kasir lain. Bila kasir lupa menutup, akhiri sesinya di sini setelah menghitung uang di laci."
                actions={
                    <Button variant="outline" asChild>
                        <Link href="/master/pos-terminals">
                            <Settings2 /> Atur terminal
                        </Link>
                    </Button>
                }
            />
            <Panel>
                {terminals.length === 0 ? (
                    <EmptyState
                        icon={MonitorSmartphone}
                        title="Belum ada terminal kasir"
                        description="Tambahkan terminal di menu Penjualan › Terminal Kasir."
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Terminal kasir</TableHead>
                                <TableHead>Cabang</TableHead>
                                <TableHead>Terakhir download</TableHead>
                                <TableHead>Terakhir upload</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead className="text-right">Tunai di laci</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {terminals.map((t) => (
                                <TableRow key={t.id}>
                                    <TableCell>
                                        <div className="font-medium">
                                            {t.code} · {t.name}
                                        </div>
                                        <div className="text-muted-foreground text-xs">
                                            {t.warehouse} · laci {t.cash_account}
                                        </div>
                                    </TableCell>
                                    <TableCell>{t.branch ?? '—'}</TableCell>
                                    <TableCell className="text-xs">{t.last_download_at ? dateTime(t.last_download_at) : '—'}</TableCell>
                                    <TableCell className="text-xs">{t.last_upload_at ? dateTime(t.last_upload_at) : '—'}</TableCell>
                                    <TableCell>
                                        {!t.is_active ? (
                                            <DocStatus status="void" label="Nonaktif" />
                                        ) : t.session ? (
                                            <div>
                                                <DocStatus status="requested" label="Sedang digunakan" />
                                                <div className="text-muted-foreground mt-1 text-xs">
                                                    {t.session.user} · shift {t.session.shift ?? '—'} · sejak {dateTime(t.session.opened_at)}
                                                </div>
                                            </div>
                                        ) : (
                                            <DocStatus status="posted" label="Tersedia" />
                                        )}
                                    </TableCell>
                                    <TableCell className="tabular text-right">{t.session ? rupiah(t.session.expected_cash) : '—'}</TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        {t.session && (
                                            <>
                                                <Button size="sm" variant="ghost" className="h-7" asChild>
                                                    <Link href={`/pos/sessions/${t.session.id}`}>Detail</Link>
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7"
                                                    onClick={() => end(t.session!, `${t.code} · ${t.name}`)}
                                                >
                                                    Akhiri
                                                </Button>
                                            </>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Panel>

            {loose.length > 0 && (
                <Panel>
                    <div className="border-b px-4 py-3 text-sm font-medium">Sesi terbuka tanpa terminal</div>
                    <Table>
                        <TableBody>
                            {loose.map((s) => (
                                <TableRow key={s.id}>
                                    <TableCell className="font-mono text-xs">{s.number}</TableCell>
                                    <TableCell>
                                        {s.user}
                                        <div className="text-muted-foreground text-xs">{s.warehouse}</div>
                                    </TableCell>
                                    <TableCell className="text-xs">sejak {dateTime(s.opened_at)}</TableCell>
                                    <TableCell className="tabular text-right">{rupiah(s.expected_cash)}</TableCell>
                                    <TableCell className="text-right">
                                        <Button size="sm" variant="outline" className="h-7" onClick={() => end(s)}>
                                            Akhiri
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Panel>
            )}

            <ConfirmDialog
                open={!!ending}
                onOpenChange={(v) => !v && setEnding(null)}
                title={`Akhiri sesi ${ending?.number ?? ''}?`}
                description={
                    ending
                        ? `${ending.terminal ? ending.terminal + ' · ' : ''}${ending.user}. Hitung uang di laci lalu isi jumlahnya — selisih dicatat seperti tutup kasir biasa.`
                        : undefined
                }
                confirmLabel="Akhiri sesi"
                destructive
                processing={form.processing}
                onConfirm={() =>
                    ending &&
                    form.post(`/pos/sessions/${ending.id}/close`, {
                        preserveScroll: true,
                        headers: idem.headers(),
                        onSuccess: () => (idem.renew(), setEnding(null)),
                    })
                }
            >
                <div className="grid gap-3">
                    <div className="text-muted-foreground text-sm">
                        Tunai yang seharusnya ada: <b className="text-foreground tabular">{rupiah(ending?.expected_cash ?? 0)}</b>
                    </div>
                    <Field label="Uang tunai dihitung di laci" required error={form.errors.counted_cash}>
                        <MoneyInput value={form.data.counted_cash} onChange={(v) => form.setData('counted_cash', v)} />
                    </Field>
                    <Field label="Catatan" error={form.errors.note}>
                        <Input value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                    </Field>
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
