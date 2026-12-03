import { EmptyState, PageHeader, Pagination, Panel, SearchInput, SelectInput, useFilters } from '@/components/app/page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Head } from '@inertiajs/react';
import { ChevronDown, FileDown, ScrollText } from 'lucide-react';
import { useState } from 'react';

interface Log {
    id: number;
    created_at: string;
    user: string | null;
    event: string;
    event_label: string;
    subject: string | null;
    description: string | null;
    old_values: Record<string, unknown> | null;
    new_values: Record<string, unknown> | null;
    reason: string | null;
    ip_address: string | null;
    user_agent: string | null;
}

interface Props {
    logs: Paginated<Log>;
    filters: { user_id: string; event: string; from: string; to: string; q: string };
    users: Option[];
    events: Option[];
    can_export: boolean;
}

const tone = (e: string) =>
    e.includes('failed') || e.includes('blocked') || e === 'deleted' || e === 'voided'
        ? 'bg-destructive/10 text-destructive'
        : e.includes('changed') || e === 'updated' || e.includes('2fa')
          ? 'bg-warning/10 text-warning'
          : 'bg-accent text-accent-foreground';

const show = (v: unknown) => (v === null || v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

export default function AuditLogs({ logs, filters, users, events, can_export }: Props) {
    const [f, setF] = useFilters(filters);
    const [openId, setOpenId] = useState<number | null>(null);

    return (
        <AppLayout breadcrumbs={[{ title: 'Audit log', href: '/admin/audit-logs' }]}>
            <Head title="Audit log" />
            <PageHeader
                icon={ScrollText}
                title="Audit log"
                description="Jejak semua aktivitas penting: login, perubahan data, harga, hak akses, dan pengaturan. Log tidak dapat diubah atau dihapus."
                actions={
                    can_export && (
                        <Button size="sm" variant="outline" asChild>
                            <a href={`/admin/audit-logs/export?${new URLSearchParams(Object.fromEntries(Object.entries(f).filter(([, v]) => v)))}`}>
                                <FileDown /> Export CSV
                            </a>
                        </Button>
                    )
                }
            />
            <Panel>
                <div className="grid gap-2 border-b p-3 sm:grid-cols-2 lg:flex lg:flex-wrap">
                    <SearchInput value={f.q} onChange={(q) => setF({ q })} placeholder="Cari keterangan, IP…" />
                    <SelectInput
                        className="lg:w-44"
                        value={f.user_id}
                        onChange={(user_id) => setF({ user_id })}
                        options={users}
                        allowEmpty
                        emptyLabel="Semua pengguna"
                        placeholder="Pengguna"
                    />
                    <SelectInput
                        className="lg:w-48"
                        value={f.event}
                        onChange={(event) => setF({ event })}
                        options={events}
                        allowEmpty
                        emptyLabel="Semua aktivitas"
                        placeholder="Aktivitas"
                    />
                    <div className="flex items-center gap-2">
                        <Input
                            type="date"
                            className="h-9"
                            value={f.from}
                            onChange={(e) => setF({ from: e.target.value })}
                            aria-label="Dari tanggal"
                        />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} aria-label="Sampai tanggal" />
                    </div>
                </div>
                {logs.data.length === 0 ? (
                    <EmptyState icon={ScrollText} title="Tidak ada log yang cocok" />
                ) : (
                    <ul className="divide-y">
                        {logs.data.map((l) => {
                            const hasDiff = l.old_values || l.new_values;
                            const open = openId === l.id;
                            const keys = [...new Set([...Object.keys(l.old_values ?? {}), ...Object.keys(l.new_values ?? {})])].filter(
                                (k) => !['created_at', 'updated_at', 'id'].includes(k),
                            );
                            return (
                                <li key={l.id}>
                                    <button
                                        type="button"
                                        className="hover:bg-muted/40 flex w-full items-start gap-3 px-4 py-3 text-left md:px-5"
                                        onClick={() => setOpenId(open ? null : l.id)}
                                    >
                                        <div className="text-muted-foreground w-32 shrink-0 text-xs">{dateTime(l.created_at)}</div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                                <span className={cn('rounded px-1.5 py-0.5 text-[11px] font-medium', tone(l.event))}>
                                                    {l.event_label}
                                                </span>
                                                <span className="font-medium">{l.user ?? 'Sistem / tamu'}</span>
                                                <span className="text-muted-foreground">{l.description}</span>
                                                {l.subject && (
                                                    <Badge variant="outline" className="font-mono text-[10px]">
                                                        {l.subject}
                                                    </Badge>
                                                )}
                                            </div>
                                            {l.reason && <div className="text-muted-foreground mt-0.5 text-xs">Alasan: {l.reason}</div>}
                                        </div>
                                        <div className="text-muted-foreground hidden text-xs md:block">{l.ip_address}</div>
                                        {(hasDiff || l.user_agent) && (
                                            <ChevronDown className={cn('text-muted-foreground size-4 transition-transform', open && 'rotate-180')} />
                                        )}
                                    </button>
                                    {open && (
                                        <div className="bg-muted/30 border-t px-4 py-3 text-xs md:px-5">
                                            {keys.length > 0 && (
                                                <table className="mb-2 w-full">
                                                    <thead className="text-muted-foreground">
                                                        <tr>
                                                            <th className="py-1 text-left font-medium">Kolom</th>
                                                            <th className="py-1 text-left font-medium">Sebelum</th>
                                                            <th className="py-1 text-left font-medium">Sesudah</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {keys.map((k) => (
                                                            <tr key={k} className="border-t">
                                                                <td className="py-1 pr-2 font-mono">{k}</td>
                                                                <td className="text-destructive py-1 pr-2 break-all">{show(l.old_values?.[k])}</td>
                                                                <td className="text-success py-1 break-all">{show(l.new_values?.[k])}</td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            )}
                                            <div className="text-muted-foreground">
                                                IP: {l.ip_address ?? '—'} · Perangkat: {l.user_agent ?? '—'}
                                            </div>
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
                <Pagination data={logs} />
            </Panel>
        </AppLayout>
    );
}
