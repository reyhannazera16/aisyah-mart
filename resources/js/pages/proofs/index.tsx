import { PageHeader, Panel } from '@/components/app/page';
import { ProofReviewDialog, ProofStatus, ProofUploader, useProofPolling, type ProofLinked, type ProofRow } from '@/components/app/proof';
import { VoucherSheet, type VoucherOptions } from '@/components/app/voucher-form';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { date as fmtDate, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, ChevronLeft, ChevronRight, FileWarning, Link2, ReceiptText, ScanText } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

interface Props {
    date: string;
    proofs: ProofRow[];
    by_type: { type: string; label: string; count: number; total: string; in: string; out: string }[];
    totals: { count: number; verified: number; review: number; processing: number; linked: number; in: string; out: string };
    missing: ProofLinked[];
    backlog: { date: string; count: number }[];
    reader: boolean;
    required: boolean;
    voucher_options: VoucherOptions | null;
    can: { upload: boolean; verify: boolean; voucher: boolean };
}

const shift = (d: string, days: number) => {
    const x = new Date(d + 'T00:00:00');
    x.setDate(x.getDate() + days);
    return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`;
};

export default function ProofsIndex({ date, proofs, by_type, totals, missing, backlog, reader, required, voucher_options, can }: Props) {
    const [rows, setRows] = useState(proofs);
    const [review, setReview] = useState<number | null>(null);
    const [voucherFrom, setVoucherFrom] = useState<ProofRow | null>(null);
    useEffect(() => setRows(proofs), [proofs]);
    const merge = useCallback((incoming: ProofRow[]) => {
        setRows((prev) => {
            const map = new Map(prev.map((r) => [r.id, r]));
            let finished = false;
            incoming.forEach((r) => {
                const old = map.get(r.id);
                if (old && (old.status === 'pending' || old.status === 'processing') && r.status !== old.status) finished = true;
                map.set(r.id, r);
            });
            // tanggal dokumen bisa berbeda dari tanggal upload → muat ulang rekap saat ada yang selesai dibaca
            if (finished) router.reload({ only: ['proofs', 'by_type', 'totals', 'missing', 'backlog'] });
            return Array.from(map.values());
        });
    }, []);
    useProofPolling(rows, merge);
    const go = (d: string) => router.get('/proofs', { date: d }, { preserveScroll: true });
    const today = new Date().toISOString().slice(0, 10);
    const kpis = [
        { label: 'Bukti', value: String(totals.count), note: `${totals.linked} sudah ditautkan` },
        { label: 'Terverifikasi', value: String(totals.verified), note: 'Siap dipakai', tone: 'text-success' },
        {
            label: 'Perlu dicek',
            value: String(totals.review),
            note: totals.processing ? `${totals.processing} sedang dibaca` : 'Cocokkan dengan gambar',
            tone: totals.review ? 'text-warning' : '',
        },
        { label: 'Uang keluar', value: rupiah(totals.out), note: 'Menurut bukti' },
        { label: 'Uang masuk', value: rupiah(totals.in), note: 'Menurut bukti' },
    ];

    return (
        <AppLayout breadcrumbs={[{ title: 'Bukti transaksi', href: '/proofs' }]}>
            <Head title="Bukti transaksi" />
            <PageHeader
                icon={ReceiptText}
                title="Bukti transaksi"
                description="Foto nota, struk, bukti transfer, dan dokumen lain. Isinya dibaca otomatis, diperiksa, lalu diverifikasi sebelum dipakai sebagai bukti transaksi."
                actions={
                    <div className="flex items-center gap-1">
                        <Button size="icon" variant="outline" className="size-9" onClick={() => go(shift(date, -1))} aria-label="Hari sebelumnya">
                            <ChevronLeft />
                        </Button>
                        <Input type="date" className="h-9 w-40" value={date} max={today} onChange={(e) => e.target.value && go(e.target.value)} />
                        <Button
                            size="icon"
                            variant="outline"
                            className="size-9"
                            disabled={date >= today}
                            onClick={() => go(shift(date, 1))}
                            aria-label="Hari berikutnya"
                        >
                            <ChevronRight />
                        </Button>
                        {date !== today && (
                            <Button size="sm" variant="ghost" onClick={() => go(today)}>
                                Hari ini
                            </Button>
                        )}
                    </div>
                }
            />

            {!reader && (
                <div className="bg-warning/10 text-warning flex gap-2 rounded-lg border p-3 text-sm">
                    <ScanText className="mt-0.5 size-4 shrink-0" />
                    <p>
                        Pembaca otomatis belum aktif — bukti tetap bisa diunggah dan datanya diisi manual. Untuk mengaktifkan, isi{' '}
                        <code>GROQ_API_KEY</code> atau <code>ANTHROPIC_API_KEY</code> di server (lihat panduan deploy).
                    </p>
                </div>
            )}

            <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
                {kpis.map((k) => (
                    <div key={k.label} className="bg-card rounded-xl border p-3">
                        <div className="text-muted-foreground text-xs">{k.label}</div>
                        <div className={cn('tabular mt-1 text-xl font-semibold', k.tone)}>{k.value}</div>
                        <div className="text-muted-foreground text-xs">{k.note}</div>
                    </div>
                ))}
            </div>

            {can.upload && (
                <ProofUploader date={date} onUploaded={(r) => (merge(r), router.reload({ only: ['proofs', 'by_type', 'totals', 'missing'] }))} />
            )}

            <div className="grid gap-4 lg:grid-cols-2">
                <Panel title={`Jenis bukti · ${fmtDate(date)}`} description="Terdeteksi otomatis dari isi gambar.">
                    {by_type.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-8 text-center text-sm">Belum ada bukti pada tanggal ini.</p>
                    ) : (
                        <table className="w-full text-sm">
                            <tbody className="divide-y">
                                {by_type.map((t) => (
                                    <tr key={t.type}>
                                        <td className="px-4 py-2">{t.label}</td>
                                        <td className="tabular text-muted-foreground px-2 py-2 text-right">{t.count}×</td>
                                        <td className="tabular px-4 py-2 text-right font-medium">{rupiah(t.total)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </Panel>
                <Panel
                    title={
                        <span className="flex items-center gap-2">
                            <FileWarning className={cn('size-4', missing.length ? 'text-warning' : 'text-success')} /> Transaksi tanpa bukti
                        </span>
                    }
                    description={required ? 'Transaksi yang wajib berbukti tetapi belum punya.' : 'Kewajiban bukti sedang dimatikan di pengaturan.'}
                >
                    {missing.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-8 text-center text-sm">Semua transaksi pada tanggal ini sudah berbukti.</p>
                    ) : (
                        <ul className="divide-y">
                            {missing.map((m) => (
                                <li key={`${m.type}${m.id}`} className="flex items-center justify-between gap-2 px-4 py-2 text-sm">
                                    {m.url ? (
                                        <Link href={m.url} className="hover:text-primary">
                                            {m.label}
                                        </Link>
                                    ) : (
                                        <span>{m.label}</span>
                                    )}
                                    <span className="tabular text-muted-foreground">{m.amount ? rupiah(m.amount) : ''}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>

            <Panel title="Daftar bukti" description="Klik untuk melihat gambar, memeriksa, dan memverifikasi.">
                {rows.length === 0 ? (
                    <p className="text-muted-foreground px-4 py-10 text-center text-sm">Belum ada bukti pada tanggal ini.</p>
                ) : (
                    <div className="grid gap-3 p-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {rows.map((r) => (
                            <button
                                key={r.id}
                                type="button"
                                onClick={() => setReview(r.id)}
                                className="hover:border-primary bg-card flex gap-3 rounded-lg border p-2 text-left transition-colors"
                            >
                                <img src={r.image_url} alt="" loading="lazy" className="bg-muted size-20 shrink-0 rounded object-cover" />
                                <div className="min-w-0 flex-1 space-y-1">
                                    <div className="flex items-center justify-between gap-1">
                                        <span className="text-xs font-semibold">{r.number}</span>
                                        <ProofStatus proof={r} />
                                    </div>
                                    <p className="truncate text-xs">{r.doc_type_label ?? r.original_name}</p>
                                    <p className="text-muted-foreground truncate text-xs">{r.merchant ?? '–'}</p>
                                    <p className="tabular text-sm font-semibold">
                                        {r.total ? rupiah(r.total) : '–'}
                                        {r.direction && (
                                            <span className="text-muted-foreground ml-1 text-xs font-normal">
                                                {r.direction === 'out' ? 'keluar' : 'masuk'}
                                            </span>
                                        )}
                                    </p>
                                    {r.linked ? (
                                        <p className="text-success flex items-center gap-1 truncate text-xs">
                                            <Link2 className="size-3" /> {r.linked.label}
                                        </p>
                                    ) : (
                                        r.issues.some((i) => i.level !== 'info') && (
                                            <p className="text-warning flex items-center gap-1 truncate text-xs">
                                                <AlertTriangle className="size-3" /> {r.issues.find((i) => i.level !== 'info')?.message}
                                            </p>
                                        )
                                    )}
                                </div>
                            </button>
                        ))}
                    </div>
                )}
            </Panel>

            {backlog.length > 0 && (
                <div className="text-muted-foreground flex flex-wrap items-center gap-2 text-sm">
                    <AlertTriangle className="text-warning size-4" /> Masih perlu dicek di hari lain:
                    {backlog.map((b) => (
                        <Button key={b.date} size="sm" variant="outline" className="h-7" onClick={() => go(b.date)}>
                            {fmtDate(b.date, 'short')} ({b.count})
                        </Button>
                    ))}
                </div>
            )}

            <ProofReviewDialog
                proofId={review}
                canVerify={can.verify}
                onClose={() => setReview(null)}
                onChanged={(r) => (merge([r]), router.reload({ only: ['proofs', 'by_type', 'totals', 'missing', 'backlog'] }))}
                onLink={(p, t) =>
                    router.post(
                        `/proofs/${p.id}/link`,
                        { kind: t.kind, id: t.id },
                        {
                            preserveScroll: true,
                            onSuccess: () => setReview(null),
                        },
                    )
                }
                extra={(p) =>
                    can.voucher && voucher_options && !p.linked && p.usable && p.direction !== 'in' ? (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => {
                                setReview(null);
                                setVoucherFrom(p);
                            }}
                        >
                            Catat sebagai biaya
                        </Button>
                    ) : null
                }
            />
            {voucher_options && (
                <VoucherSheet
                    type={voucherFrom ? 'expense' : null}
                    onClose={() => setVoucherFrom(null)}
                    options={voucher_options}
                    initial={
                        voucherFrom
                            ? {
                                  amount: voucherFrom.total ? String(Math.round(Number(voucherFrom.total))) : '',
                                  date: voucherFrom.doc_date ?? date,
                                  description: [voucherFrom.doc_type_label, voucherFrom.merchant].filter(Boolean).join(' — '),
                                  reference: voucherFrom.reference ?? '',
                                  proof: voucherFrom,
                              }
                            : undefined
                    }
                />
            )}
        </AppLayout>
    );
}
