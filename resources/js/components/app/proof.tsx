import { Field, MoneyInput, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { date as fmtDate, rupiah } from '@/lib/format';
import { getJson, HttpError, postForm, postJson } from '@/lib/http';
import { isImage, prepareImage, PROOF_ACCEPT } from '@/lib/image-convert';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Link } from '@inertiajs/react';
import {
    AlertTriangle,
    Camera,
    CheckCircle2,
    ExternalLink,
    ImagePlus,
    Info,
    Link2,
    LoaderCircle,
    RefreshCw,
    ScanText,
    X,
    XCircle,
} from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

export type ProofIssue = { code: string; level: 'error' | 'warning' | 'info'; message: string; field?: string | null };
export type ProofLinked = { type: string; id: number; kind: string; label: string; date: string; amount: string | null; url: string | null };
export interface ProofRow {
    id: number;
    number: string;
    status: 'pending' | 'processing' | 'needs_review' | 'detected' | 'confirmed' | 'manual' | 'failed' | 'rejected';
    status_label: string;
    doc_type: string | null;
    doc_type_label: string | null;
    merchant: string | null;
    doc_date: string | null;
    doc_time: string | null;
    reference: string | null;
    total: string | null;
    direction: 'in' | 'out' | null;
    confidence: number | null;
    issues: ProofIssue[];
    error: string | null;
    proof_date: string | null;
    original_name: string;
    created_at: string;
    image_url: string;
    usable: boolean;
    linked: ProofLinked | null;
}
export interface ProofDetail extends ProofRow {
    subtotal: string | null;
    discount: string | null;
    tax: string | null;
    payment_method: string | null;
    items: { name: string; qty: string | null; unit_price: string | null; amount: string | null }[];
    notes: string | null;
    original_url: string;
    uploader: string | null;
    confirmer: string | null;
    confirmed_at: string | null;
    model: string | null;
    suggestions: (ProofLinked & { score: number })[];
}

export const PROOF_TYPES: Option[] = [
    { value: 'struk_belanja', label: 'Struk belanja / nota kasir' },
    { value: 'nota_pembelian', label: 'Nota / faktur pembelian supplier' },
    { value: 'faktur_pajak', label: 'Faktur pajak' },
    { value: 'invoice_penjualan', label: 'Invoice / nota penjualan' },
    { value: 'kuitansi', label: 'Kuitansi' },
    { value: 'bukti_transfer', label: 'Bukti transfer bank' },
    { value: 'bukti_qris_edc', label: 'Bukti QRIS / EDC / e-wallet' },
    { value: 'bukti_setoran', label: 'Bukti setoran / tarik tunai' },
    { value: 'tagihan', label: 'Tagihan (listrik, air, internet, pulsa, sewa)' },
    { value: 'slip_gaji', label: 'Slip gaji / bukti bayar upah' },
    { value: 'surat_jalan', label: 'Surat jalan / tanda terima barang' },
    { value: 'lainnya', label: 'Dokumen transaksi lain' },
];

const busy = (s: ProofRow['status']) => s === 'pending' || s === 'processing';

export function ProofStatus({ proof, className }: { proof: Pick<ProofRow, 'status' | 'status_label'>; className?: string }) {
    const tone: Record<ProofRow['status'], string> = {
        pending: 'bg-muted text-muted-foreground',
        processing: 'bg-muted text-muted-foreground',
        needs_review: 'bg-warning/15 text-warning',
        detected: 'bg-success/15 text-success',
        confirmed: 'bg-success/15 text-success',
        manual: 'bg-warning/15 text-warning',
        failed: 'bg-destructive/10 text-destructive',
        rejected: 'bg-muted text-muted-foreground line-through',
    };
    const Icon = busy(proof.status)
        ? LoaderCircle
        : proof.status === 'confirmed' || proof.status === 'detected'
          ? CheckCircle2
          : proof.status === 'failed'
            ? XCircle
            : AlertTriangle;
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium whitespace-nowrap',
                tone[proof.status],
                className,
            )}
        >
            <Icon className={cn('size-3', busy(proof.status) && 'animate-spin')} />
            {proof.status_label}
        </span>
    );
}

/** Pantau status bukti yang sedang dibaca (polling ringan tiap 2,5 detik). */
export function useProofPolling(rows: ProofRow[], onUpdate: (rows: ProofRow[]) => void) {
    const pending = rows.filter((r) => busy(r.status)).map((r) => r.id);
    const key = pending.join(',');
    const cb = useRef(onUpdate);
    cb.current = onUpdate;
    useEffect(() => {
        if (!key) return;
        const t = setInterval(() => {
            getJson<ProofRow[]>(`/proofs/status?ids=${key}`)
                .then((r) => cb.current(r))
                .catch(() => undefined);
        }, 2500);
        return () => clearInterval(t);
    }, [key]);
}

/** Tombol/area unggah: semua jenis gambar (HEIC/TIFF dikonversi di browser), bisa banyak sekaligus atau dari kamera. */
export function ProofUploader({ onUploaded, date, compact }: { onUploaded: (rows: ProofRow[]) => void; date?: string; compact?: boolean }) {
    const [uploading, setUploading] = useState<string | null>(null);
    const [drag, setDrag] = useState(false);
    const fileRef = useRef<HTMLInputElement>(null);
    const camRef = useRef<HTMLInputElement>(null);

    const handle = useCallback(
        async (list: FileList | File[] | null) => {
            const files = Array.from(list ?? []);
            if (!files.length) return;
            const bad = files.filter((f) => !isImage(f));
            if (bad.length) toast.error(`${bad.map((f) => f.name).join(', ')} bukan gambar.`);
            const imgs = files.filter(isImage).slice(0, 20);
            if (!imgs.length) return;
            try {
                setUploading('Menyiapkan gambar…');
                const prepared = [];
                for (const f of imgs) prepared.push(await prepareImage(f));
                setUploading(`Mengunggah ${prepared.length} gambar…`);
                const fd = new FormData();
                prepared.forEach((p, i) => {
                    fd.append(`files[${i}]`, p.original);
                    if (p.converted) fd.append(`converted[${i}]`, p.converted);
                });
                if (date) fd.append('date', date);
                const res = await postForm<{ proofs: ProofRow[] }>('/proofs', fd);
                prepared.forEach((p) => URL.revokeObjectURL(p.preview));
                onUploaded(res.proofs);
                const dup = res.proofs.filter((p) => p.issues.some((i) => i.code === 'duplicate_file'));
                if (dup.length) toast.warning(`${dup.map((p) => p.number).join(', ')}: file ini sudah pernah diunggah.`);
            } catch (e) {
                toast.error(e instanceof Error ? e.message : 'Gagal mengunggah.');
            } finally {
                setUploading(null);
                if (fileRef.current) fileRef.current.value = '';
                if (camRef.current) camRef.current.value = '';
            }
        },
        [date, onUploaded],
    );

    return (
        <div
            onDragOver={(e) => {
                e.preventDefault();
                setDrag(true);
            }}
            onDragLeave={() => setDrag(false)}
            onDrop={(e) => {
                e.preventDefault();
                setDrag(false);
                handle(e.dataTransfer.files);
            }}
            className={cn(
                'flex flex-wrap items-center gap-2 rounded-lg border border-dashed transition-colors',
                compact ? 'p-2' : 'flex-col justify-center p-6 text-center',
                drag && 'border-primary bg-primary/5',
            )}
        >
            {uploading ? (
                <span className="text-muted-foreground flex items-center gap-2 text-sm">
                    <LoaderCircle className="size-4 animate-spin" /> {uploading}
                </span>
            ) : (
                <>
                    {!compact && (
                        <>
                            <ImagePlus className="text-muted-foreground size-8" />
                            <p className="text-sm font-medium">Tarik gambar ke sini atau pilih dari perangkat</p>
                            <p className="text-muted-foreground text-xs">
                                JPG, PNG, HEIC (iPhone), WEBP, AVIF, GIF, BMP, TIFF · maks. 25 MB · bisa banyak sekaligus
                            </p>
                        </>
                    )}
                    <div className="flex flex-wrap justify-center gap-2">
                        <Button type="button" size="sm" variant="outline" onClick={() => fileRef.current?.click()}>
                            <ImagePlus /> {compact ? 'Unggah bukti' : 'Pilih gambar'}
                        </Button>
                        <Button type="button" size="sm" variant="outline" onClick={() => camRef.current?.click()}>
                            <Camera /> Foto
                        </Button>
                    </div>
                </>
            )}
            <input ref={fileRef} type="file" multiple accept={PROOF_ACCEPT} className="hidden" onChange={(e) => handle(e.target.files)} />
            <input ref={camRef} type="file" accept="image/*" capture="environment" className="hidden" onChange={(e) => handle(e.target.files)} />
        </div>
    );
}

function IssueList({ issues }: { issues: ProofIssue[] }) {
    if (!issues.length) return null;
    return (
        <ul className="space-y-1">
            {issues.map((i, k) => (
                <li
                    key={k}
                    className={cn(
                        'flex gap-1.5 rounded-md px-2 py-1 text-xs',
                        i.level === 'error'
                            ? 'bg-destructive/10 text-destructive'
                            : i.level === 'warning'
                              ? 'bg-warning/10 text-warning'
                              : 'bg-muted text-muted-foreground',
                    )}
                >
                    {i.level === 'info' ? <Info className="mt-0.5 size-3 shrink-0" /> : <AlertTriangle className="mt-0.5 size-3 shrink-0" />}
                    <span>{i.message}</span>
                </li>
            ))}
        </ul>
    );
}

/**
 * Periksa & verifikasi satu bukti: gambar di kiri, data hasil baca di kanan (bisa dikoreksi).
 * Kolom yang dicurigai pemeriksaan otomatis diberi tanda; bukti baru bisa dipakai setelah diverifikasi.
 */
export function ProofReviewDialog({
    proofId,
    onClose,
    onChanged,
    onLink,
    canVerify = true,
    extra,
}: {
    proofId: number | null;
    onClose: () => void;
    onChanged?: (row: ProofRow) => void;
    onLink?: (proof: ProofDetail, target: ProofLinked) => void;
    canVerify?: boolean;
    extra?: (proof: ProofDetail) => ReactNode;
}) {
    const [p, setP] = useState<ProofDetail | null>(null);
    const [f, setF] = useState<Record<string, string>>({});
    const [allowDup, setAllowDup] = useState(false);
    const [saving, setSaving] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [rejecting, setRejecting] = useState<string | null>(null);

    const load = useCallback(() => {
        if (!proofId) return;
        getJson<ProofDetail>(`/proofs/${proofId}`).then((d) => {
            setP(d);
            setF({
                doc_type: d.doc_type && d.doc_type !== 'bukan_bukti' ? d.doc_type : '',
                merchant: d.merchant ?? '',
                doc_date: d.doc_date ?? '',
                doc_time: d.doc_time ?? '',
                reference: d.reference ?? '',
                subtotal: d.subtotal ? String(Math.round(Number(d.subtotal))) : '',
                discount: d.discount ? String(Math.round(Number(d.discount))) : '',
                tax: d.tax ? String(Math.round(Number(d.tax))) : '',
                total: d.total ? String(Math.round(Number(d.total))) : '',
                direction: d.direction ?? '',
                notes: d.notes ?? '',
            });
            setErrors({});
            setAllowDup(false);
            setRejecting(null);
        });
    }, [proofId]);
    useEffect(() => {
        setP(null);
        load();
    }, [load]);
    useEffect(() => {
        if (!p || !busy(p.status)) return;
        const t = setTimeout(load, 2500);
        return () => clearTimeout(t);
    }, [p, load]);

    const flagged = new Set((p?.issues ?? []).filter((i) => i.level !== 'info').map((i) => i.field));
    const ring = (field: string) => flagged.has(field) && 'ring-warning ring-2';
    const set = (k: string) => (v: string) => setF((x) => ({ ...x, [k]: v }));
    const final = p?.status === 'confirmed' || p?.status === 'rejected';
    const hasDup = p?.issues.some((i) => i.code === 'duplicate_document' || i.code === 'duplicate_file');

    const confirm = async () => {
        if (!p) return;
        setSaving('confirm');
        setErrors({});
        try {
            const row = await postJson<ProofRow>(`/proofs/${p.id}/confirm`, {
                ...f,
                subtotal: f.subtotal || null,
                discount: f.discount || null,
                tax: f.tax || null,
                direction: f.direction || null,
                allow_duplicate: allowDup,
            });
            toast.success(`${p.number} terverifikasi.`);
            onChanged?.(row);
            onClose();
        } catch (e) {
            if (e instanceof HttpError) setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])));
            toast.error(e instanceof Error ? e.message : 'Gagal menyimpan.');
        } finally {
            setSaving(null);
        }
    };
    const action = async (name: 'reject' | 'reprocess', body: Record<string, unknown> = {}) => {
        if (!p) return;
        setSaving(name);
        try {
            const row = await postJson<ProofRow>(`/proofs/${p.id}/${name}`, body);
            onChanged?.(row);
            if (name === 'reject') {
                toast.success(`${p.number} ditolak.`);
                onClose();
            } else load();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Gagal.');
        } finally {
            setSaving(null);
        }
    };

    return (
        <Dialog open={!!proofId} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-5xl">
                <DialogHeader>
                    <DialogTitle className="flex flex-wrap items-center gap-2">
                        {p ? p.number : 'Memuat…'} {p && <ProofStatus proof={p} />}
                    </DialogTitle>
                    <DialogDescription>
                        Cocokkan data dengan gambar. Bagian bertanda kuning dicurigai pemeriksaan otomatis — pastikan sama persis dengan yang
                        tertulis.
                    </DialogDescription>
                </DialogHeader>
                {!p ? (
                    <div className="flex justify-center py-16">
                        <LoaderCircle className="text-muted-foreground size-6 animate-spin" />
                    </div>
                ) : (
                    <div className="grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                        <div className="space-y-2">
                            <a
                                href={p.image_url}
                                target="_blank"
                                rel="noreferrer"
                                className="bg-muted block overflow-hidden rounded-lg border"
                                title="Buka ukuran penuh"
                            >
                                <img src={p.image_url} alt={`Bukti ${p.number}`} className="mx-auto max-h-[70vh] w-auto object-contain" />
                            </a>
                            <div className="text-muted-foreground flex flex-wrap justify-between gap-2 text-xs">
                                <span className="truncate">
                                    {p.original_name} · diunggah {p.uploader ?? '-'}
                                </span>
                                <a href={p.original_url} className="hover:text-foreground inline-flex items-center gap-1">
                                    <ExternalLink className="size-3" /> File asli
                                </a>
                            </div>
                        </div>
                        <div className="space-y-3">
                            {busy(p.status) && (
                                <p className="bg-muted flex items-center gap-2 rounded-md p-2 text-sm">
                                    <ScanText className="size-4" /> Sedang dibaca otomatis (dua kali untuk dicocokkan)…
                                </p>
                            )}
                            {p.status === 'manual' && (
                                <p className="bg-warning/10 text-warning rounded-md p-2 text-xs">
                                    Pembaca otomatis belum aktif. Isi data sesuai gambar lalu verifikasi.
                                </p>
                            )}
                            {p.error && <p className="bg-destructive/10 text-destructive rounded-md p-2 text-xs">{p.error}</p>}
                            <IssueList issues={p.issues} />
                            {p.confidence !== null && <p className="text-muted-foreground text-xs">Keyakinan baca otomatis: {p.confidence}%</p>}

                            <fieldset disabled={final || !canVerify} className="grid gap-3 sm:grid-cols-2">
                                <Field label="Jenis bukti" required error={errors.doc_type} className="sm:col-span-2">
                                    <SelectInput
                                        value={f.doc_type ?? ''}
                                        onChange={set('doc_type')}
                                        options={PROOF_TYPES}
                                        placeholder="Pilih jenis"
                                    />
                                </Field>
                                <Field label="Toko / supplier / pihak" error={errors.merchant} className="sm:col-span-2">
                                    <Input
                                        className={cn('h-9', ring('merchant'))}
                                        value={f.merchant ?? ''}
                                        onChange={(e) => set('merchant')(e.target.value)}
                                    />
                                </Field>
                                <Field label="Tanggal" required error={errors.doc_date}>
                                    <Input
                                        type="date"
                                        className={cn('h-9', ring('doc_date'))}
                                        value={f.doc_date ?? ''}
                                        onChange={(e) => set('doc_date')(e.target.value)}
                                    />
                                </Field>
                                <Field label="Jam">
                                    <Input type="time" className="h-9" value={f.doc_time ?? ''} onChange={(e) => set('doc_time')(e.target.value)} />
                                </Field>
                                <Field label="No. nota / referensi" error={errors.reference} className="sm:col-span-2">
                                    <Input
                                        className={cn('h-9', ring('reference'))}
                                        value={f.reference ?? ''}
                                        onChange={(e) => set('reference')(e.target.value)}
                                    />
                                </Field>
                                <Field label="Subtotal">
                                    <MoneyInput value={f.subtotal ?? ''} onChange={set('subtotal')} />
                                </Field>
                                <Field label="Diskon">
                                    <MoneyInput value={f.discount ?? ''} onChange={set('discount')} />
                                </Field>
                                <Field label="Pajak (PPN)">
                                    <MoneyInput value={f.tax ?? ''} onChange={set('tax')} />
                                </Field>
                                <Field label="Total" required error={errors.total}>
                                    <div className={cn('rounded-md', ring('total'))}>
                                        <MoneyInput value={f.total ?? ''} onChange={set('total')} />
                                    </div>
                                </Field>
                                <Field label="Arah uang" className="sm:col-span-2">
                                    <SelectInput
                                        value={f.direction ?? ''}
                                        onChange={set('direction')}
                                        allowEmpty
                                        emptyLabel="Tidak diketahui"
                                        options={[
                                            { value: 'out', label: 'Uang keluar (pembelian / biaya)' },
                                            { value: 'in', label: 'Uang masuk (penjualan / penerimaan)' },
                                        ]}
                                    />
                                </Field>
                            </fieldset>

                            {p.items.length > 0 && (
                                <details className="rounded-md border text-xs">
                                    <summary className="cursor-pointer px-3 py-2 font-medium">Rincian barang terbaca ({p.items.length})</summary>
                                    <table className={cn('w-full', flagged.has('items') && 'bg-warning/5')}>
                                        <tbody className="divide-y">
                                            {p.items.map((i, k) => (
                                                <tr key={k}>
                                                    <td className="px-3 py-1">{i.name}</td>
                                                    <td className="tabular px-2 py-1 text-right">{i.qty ?? '–'}</td>
                                                    <td className="tabular px-2 py-1 text-right">{i.unit_price ? rupiah(i.unit_price) : '–'}</td>
                                                    <td className="tabular px-3 py-1 text-right">{i.amount ? rupiah(i.amount) : '–'}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </details>
                            )}

                            {hasDup && !final && (
                                <label className="flex items-center gap-2 text-xs">
                                    <Checkbox checked={allowDup} onCheckedChange={(v) => setAllowDup(v === true)} /> Bukan duplikat — memang dokumen
                                    berbeda
                                </label>
                            )}

                            {p.linked && (
                                <p className="bg-muted flex items-center gap-2 rounded-md p-2 text-xs">
                                    <Link2 className="size-3.5" /> Bukti untuk{' '}
                                    {p.linked.url ? (
                                        <Link href={p.linked.url} className="text-primary font-medium hover:underline">
                                            {p.linked.label}
                                        </Link>
                                    ) : (
                                        <b>{p.linked.label}</b>
                                    )}
                                </p>
                            )}

                            {onLink && !p.linked && p.usable && p.suggestions.length > 0 && (
                                <div className="space-y-1">
                                    <p className="text-xs font-medium">Transaksi yang cocok (nominal sama, tanggal ±3 hari)</p>
                                    {p.suggestions.map((s) => (
                                        <div
                                            key={`${s.type}${s.id}`}
                                            className="flex items-center justify-between gap-2 rounded-md border px-2 py-1.5 text-xs"
                                        >
                                            <span>
                                                {s.label} · {fmtDate(s.date, 'short')} · {rupiah(s.amount)}
                                            </span>
                                            <Button size="sm" variant="outline" className="h-7" onClick={() => onLink(p, s)}>
                                                <Link2 /> Tautkan
                                            </Button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {canVerify && !final && (
                                <div className="flex flex-wrap justify-end gap-2 border-t pt-3">
                                    {rejecting === null ? (
                                        <Button variant="ghost" size="sm" onClick={() => setRejecting('')} disabled={!!saving || !!p.linked}>
                                            <X /> Tolak
                                        </Button>
                                    ) : (
                                        <div className="flex w-full gap-2">
                                            <Input
                                                className="h-8"
                                                autoFocus
                                                placeholder="Alasan (mis. bukan nota, foto buram)"
                                                value={rejecting}
                                                onChange={(e) => setRejecting(e.target.value)}
                                            />
                                            <Button
                                                size="sm"
                                                variant="destructive"
                                                disabled={rejecting.length < 3 || !!saving}
                                                onClick={() => action('reject', { reason: rejecting })}
                                            >
                                                Tolak
                                            </Button>
                                        </div>
                                    )}
                                    {(p.status === 'failed' || p.status === 'needs_review' || p.status === 'manual') && (
                                        <Button variant="outline" size="sm" disabled={!!saving} onClick={() => action('reprocess')}>
                                            {saving === 'reprocess' ? <LoaderCircle className="animate-spin" /> : <RefreshCw />} Baca ulang
                                        </Button>
                                    )}
                                    <Button size="sm" disabled={!!saving || busy(p.status)} onClick={confirm}>
                                        {saving === 'confirm' ? <LoaderCircle className="animate-spin" /> : <CheckCircle2 />} Data sesuai gambar —
                                        verifikasi
                                    </Button>
                                </div>
                            )}
                            {extra && p.usable && <div className="flex justify-end">{extra(p)}</div>}
                            {p.status === 'confirmed' && (
                                <p className="text-muted-foreground text-xs">
                                    Diverifikasi {p.confirmer ?? '-'} · {p.confirmed_at ? fmtDate(p.confirmed_at, 'short') : ''}
                                </p>
                            )}
                        </div>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * Lampiran bukti untuk formulir transaksi. Mengelola daftar id bukti terpilih;
 * `onUse` dipanggil untuk mengisi formulir dari data bukti (nominal, tanggal, nomor).
 */
export function ProofPicker({
    value,
    onChange,
    required,
    error,
    onUse,
    label = 'Bukti transaksi',
    initial = [],
}: {
    value: number[];
    onChange: (ids: number[]) => void;
    required?: boolean;
    error?: string;
    onUse?: (p: ProofRow) => void;
    label?: string;
    initial?: ProofRow[];
}) {
    const [rows, setRows] = useState<ProofRow[]>(initial);
    const [review, setReview] = useState<number | null>(null);
    const used = useRef(new Set<number>());

    const merge = useCallback((incoming: ProofRow[]) => {
        setRows((prev) => {
            const map = new Map(prev.map((r) => [r.id, r]));
            incoming.forEach((r) => map.set(r.id, r));
            return Array.from(map.values());
        });
    }, []);
    useProofPolling(rows, merge);

    // isi otomatis formulir sekali saat bukti pertama selesai terbaca & lolos pemeriksaan
    useEffect(() => {
        rows.forEach((r) => {
            if (onUse && r.usable && !used.current.has(r.id)) {
                used.current.add(r.id);
                onUse(r);
            }
        });
    }, [rows, onUse]);

    const usableCount = rows.filter((r) => value.includes(r.id) && r.usable).length;

    return (
        <div className="min-w-0 space-y-2">
            <div className="flex items-center justify-between gap-2">
                <span className="text-sm font-medium">
                    {label} {required && <span className="text-destructive">*</span>}
                </span>
                {value.length > 0 && (
                    <span className={cn('text-xs', usableCount === value.length ? 'text-success' : 'text-warning')}>
                        {usableCount}/{value.length} terverifikasi
                    </span>
                )}
            </div>
            <ProofUploader
                compact
                onUploaded={(r) => {
                    merge(r);
                    onChange([...value, ...r.map((x) => x.id)]);
                }}
            />
            {rows
                .filter((r) => value.includes(r.id))
                .map((r) => (
                    <div key={r.id} className="flex items-center gap-2 rounded-md border p-1.5">
                        <button type="button" onClick={() => setReview(r.id)} className="shrink-0">
                            <img src={r.image_url} alt="" className="size-12 rounded object-cover" />
                        </button>
                        <button type="button" onClick={() => setReview(r.id)} className="min-w-0 flex-1 text-left">
                            <div className="flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                                <span className="text-xs font-medium">{r.number}</span>
                                <ProofStatus proof={r} />
                            </div>
                            <div className="text-muted-foreground truncate text-xs">
                                {r.doc_type_label ?? r.original_name}
                                {r.total ? ` · ${rupiah(r.total)}` : ''}
                                {r.doc_date ? ` · ${fmtDate(r.doc_date, 'short')}` : ''}
                            </div>
                            {!r.usable && !busy(r.status) && <div className="text-warning text-xs">Klik untuk periksa & verifikasi</div>}
                        </button>
                        {onUse && r.usable && (
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                className="h-7 shrink-0 text-xs"
                                onClick={() => onUse(r)}
                                title="Isi formulir dari data bukti"
                            >
                                Pakai data
                            </Button>
                        )}
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            className="size-7"
                            onClick={() => onChange(value.filter((id) => id !== r.id))}
                            title="Lepas"
                        >
                            <X />
                        </Button>
                    </div>
                ))}
            {error && <p className="text-destructive text-xs">{error}</p>}
            <ProofReviewDialog proofId={review} onClose={() => setReview(null)} onChanged={(r) => merge([r])} />
        </div>
    );
}
