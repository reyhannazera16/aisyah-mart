import { ConfirmDialog, PageHeader, Panel } from '@/components/app/page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime, number } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Head, router } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    CheckCircle2,
    DatabaseBackup,
    Download,
    LoaderCircle,
    RefreshCw,
    ShieldCheck,
    Terminal,
    Trash2,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';

type Status = 'ok' | 'warning' | 'critical';
type Check = { key: string; group: string; label: string; status: Status; value: string; hint: string | null };
type BackupRow = {
    id: number;
    filename: string;
    created_at: string;
    size: string;
    status: 'running' | 'success' | 'failed' | 'pruned';
    trigger: 'manual' | 'scheduled' | 'pre_restore' | 'imported';
    tables: number;
    rows: number;
    duration_ms: number;
    error: string | null;
    creator: string | null;
    verify_status: 'passed' | 'failed' | null;
    verify_message: string | null;
    verified_at: string | null;
};
interface Props {
    checks: Check[];
    overall: Status;
    backups: BackupRow[];
    policy: { schedule_at: string; keep_daily: number; keep_weekly: number; keep_monthly: number; copy_disk: string | null };
    can: { backup: boolean };
}

const statusMeta: Record<Status, { icon: React.ElementType; className: string; label: string }> = {
    ok: { icon: CheckCircle2, className: 'text-success', label: 'Baik' },
    warning: { icon: AlertTriangle, className: 'text-warning', label: 'Perlu perhatian' },
    critical: { icon: XCircle, className: 'text-destructive', label: 'Bermasalah' },
};
const triggerLabel = { manual: 'Manual', scheduled: 'Terjadwal', pre_restore: 'Pengaman restore', imported: 'Impor' };
const backupStatus = { running: 'Berjalan', success: 'Berhasil', failed: 'Gagal', pruned: 'Dihapus (retensi)' };

export default function SystemPage({ checks, overall, backups, policy, can }: Props) {
    const [busy, setBusy] = useState<string | null>(null);
    const [del, setDel] = useState<BackupRow | null>(null);
    const [confirm, setConfirm] = useState('');
    const groups = [...new Set(checks.map((c) => c.group))];
    const counts = { critical: checks.filter((c) => c.status === 'critical').length, warning: checks.filter((c) => c.status === 'warning').length };
    const post = (key: string, url: string) =>
        router.post(url, {}, { preserveScroll: true, onStart: () => setBusy(key), onFinish: () => setBusy(null) });
    const O = statusMeta[overall];

    return (
        <AppLayout breadcrumbs={[{ title: 'Kesehatan sistem', href: '/admin/system' }]}>
            <Head title="Kesehatan sistem" />
            <PageHeader
                icon={Activity}
                title="Kesehatan sistem"
                description="Pemeriksaan otomatis server, backup, proses latar, dan keamanan. Halaman ini dimuat ulang setiap kali dibuka."
                actions={
                    <Button size="sm" variant="outline" onClick={() => router.reload()}>
                        <RefreshCw /> Periksa ulang
                    </Button>
                }
            />

            <div
                className={cn(
                    'flex items-center gap-3 rounded-xl border p-4',
                    overall === 'ok' ? 'bg-success/5' : overall === 'warning' ? 'bg-warning/5' : 'bg-destructive/5',
                )}
            >
                <O.icon className={cn('size-6 shrink-0', O.className)} />
                <div>
                    <p className="font-semibold">{overall === 'ok' ? 'Semua pemeriksaan baik' : O.label}</p>
                    <p className="text-muted-foreground text-sm">
                        {overall === 'ok'
                            ? 'Tidak ada yang perlu ditindaklanjuti.'
                            : `${counts.critical ? `${counts.critical} bermasalah` : ''}${counts.critical && counts.warning ? ', ' : ''}${counts.warning ? `${counts.warning} perlu perhatian` : ''}. Lihat saran di bawah.`}
                    </p>
                </div>
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                {groups.map((g) => (
                    <Panel key={g} title={g}>
                        <ul className="divide-y">
                            {checks
                                .filter((c) => c.group === g)
                                .map((c) => {
                                    const M = statusMeta[c.status];
                                    return (
                                        <li key={c.key} className="flex gap-3 px-4 py-2.5">
                                            <M.icon className={cn('mt-0.5 size-4 shrink-0', M.className)} aria-label={M.label} />
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                                                    <span className="text-sm font-medium">{c.label}</span>
                                                    <span className="text-muted-foreground text-sm">{c.value}</span>
                                                </div>
                                                {c.hint && <p className="text-muted-foreground mt-0.5 text-xs">{c.hint}</p>}
                                            </div>
                                        </li>
                                    );
                                })}
                        </ul>
                    </Panel>
                ))}
            </div>

            {can.backup && (
                <Panel
                    title={
                        <span className="flex items-center gap-2">
                            <DatabaseBackup className="text-primary size-4" /> Backup database
                        </span>
                    }
                    description={`Terenkripsi AES-256. Otomatis setiap hari pukul ${policy.schedule_at}; disimpan ${policy.keep_daily} hari terakhir, lalu 1 per minggu (${policy.keep_weekly} minggu) dan 1 per bulan (${policy.keep_monthly} bulan). Uji restore otomatis setiap Minggu.`}
                    actions={
                        <Button size="sm" disabled={busy !== null} onClick={() => post('run', '/admin/system/backups')}>
                            {busy === 'run' ? <LoaderCircle className="animate-spin" /> : <DatabaseBackup />} Backup sekarang
                        </Button>
                    }
                >
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Waktu</th>
                                    <th className="px-3 py-2 text-left">Jenis</th>
                                    <th className="px-3 py-2 text-right">Ukuran</th>
                                    <th className="hidden px-3 py-2 text-right md:table-cell">Isi</th>
                                    <th className="px-3 py-2 text-left">Status</th>
                                    <th className="px-3 py-2 text-left">Uji restore</th>
                                    <th className="w-32" />
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {backups.length === 0 && (
                                    <tr>
                                        <td colSpan={7} className="text-muted-foreground px-4 py-10 text-center">
                                            Belum ada backup. Klik “Backup sekarang”.
                                        </td>
                                    </tr>
                                )}
                                {backups.map((b) => (
                                    <tr key={b.id} className={cn(b.status === 'pruned' && 'text-muted-foreground')}>
                                        <td className="px-4 py-2">
                                            <div className="whitespace-nowrap">{dateTime(b.created_at)}</div>
                                            <div className="text-muted-foreground text-xs">{b.creator ?? 'Sistem'}</div>
                                        </td>
                                        <td className="px-3 py-2">{triggerLabel[b.trigger]}</td>
                                        <td className="tabular px-3 py-2 text-right whitespace-nowrap">
                                            {b.status === 'success' || b.status === 'pruned' ? b.size : '–'}
                                        </td>
                                        <td className="tabular text-muted-foreground hidden px-3 py-2 text-right text-xs md:table-cell">
                                            {b.tables} tabel · {number(b.rows)} baris
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge variant={b.status === 'failed' ? 'destructive' : 'secondary'} title={b.error ?? undefined}>
                                                {backupStatus[b.status]}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            {b.verify_status ? (
                                                <span
                                                    className={cn(
                                                        'flex items-center gap-1',
                                                        b.verify_status === 'passed' ? 'text-success' : 'text-destructive',
                                                    )}
                                                    title={b.verify_message ?? ''}
                                                >
                                                    {b.verify_status === 'passed' ? (
                                                        <ShieldCheck className="size-3.5" />
                                                    ) : (
                                                        <XCircle className="size-3.5" />
                                                    )}
                                                    {b.verify_status === 'passed' ? 'Lolos' : 'Gagal'} · {dateTime(b.verified_at)}
                                                </span>
                                            ) : (
                                                <span className="text-muted-foreground">Belum diuji</span>
                                            )}
                                        </td>
                                        <td className="px-2 py-2">
                                            {b.status === 'success' && (
                                                <div className="flex justify-end gap-1">
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        disabled={busy !== null}
                                                        onClick={() => post(`v${b.id}`, `/admin/system/backups/${b.id}/verify`)}
                                                        title="Pulihkan ke database uji lalu cocokkan isinya"
                                                    >
                                                        {busy === `v${b.id}` ? <LoaderCircle className="animate-spin" /> : <ShieldCheck />}
                                                        <span className="sr-only sm:not-sr-only">Uji</span>
                                                    </Button>
                                                    <Button size="icon" variant="ghost" className="size-8" asChild title="Unduh (terenkripsi)">
                                                        <a href={`/admin/system/backups/${b.id}/download`}>
                                                            <Download />
                                                        </a>
                                                    </Button>
                                                    <Button
                                                        size="icon"
                                                        variant="ghost"
                                                        className="size-8"
                                                        title="Hapus"
                                                        onClick={() => (setDel(b), setConfirm(''))}
                                                    >
                                                        <Trash2 />
                                                    </Button>
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="text-muted-foreground flex gap-2 border-t px-4 py-3 text-xs">
                        <Terminal className="mt-0.5 size-3.5 shrink-0" />
                        <p>
                            Memulihkan database utama sengaja tidak bisa dari browser. Di server jalankan{' '}
                            <code className="bg-muted rounded px-1">php artisan backup:list</code> lalu{' '}
                            <code className="bg-muted rounded px-1">php artisan backup:restore &lt;ID&gt;</code> — aplikasi otomatis masuk mode
                            perawatan dan backup pengaman dibuat lebih dulu. File unduhan hanya bisa dibuka dengan BACKUP_KEY server ini.
                        </p>
                    </div>
                </Panel>
            )}

            <ConfirmDialog
                open={!!del}
                onOpenChange={(o) => !o && setDel(null)}
                title="Hapus backup?"
                description={`File ${del?.filename ?? ''} akan dihapus permanen dan tidak bisa dipakai untuk restore. Riwayatnya tetap tercatat.`}
                confirmLabel="Hapus permanen"
                destructive
                processing={busy === 'del'}
                onConfirm={() =>
                    del &&
                    router.delete(`/admin/system/backups/${del.id}`, {
                        data: { confirm },
                        preserveScroll: true,
                        onStart: () => setBusy('del'),
                        onFinish: () => setBusy(null),
                        onSuccess: () => setDel(null),
                    })
                }
            >
                <div className="space-y-1">
                    <p className="text-sm">
                        Ketik <b>HAPUS</b> untuk konfirmasi.
                    </p>
                    <Input value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="off" />
                </div>
            </ConfirmDialog>
        </AppLayout>
    );
}
