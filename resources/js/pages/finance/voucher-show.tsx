import { DocStatus, useIdempotency } from '@/components/app/inventory';
import { ConfirmDialog, Field, PageHeader, Panel } from '@/components/app/page';
import { TaggingBadges, type TaggedDoc } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, rupiah } from '@/lib/format';
import { Head, router, useForm } from '@inertiajs/react';
import { Ban, CheckCircle2, FileText, Receipt, XCircle } from 'lucide-react';
import { useState } from 'react';

interface Props {
    voucher: TaggedDoc & {
        id: number;
        number: string;
        type: string;
        type_label: string;
        status: string;
        status_label: string;
        date: string;
        amount: string;
        description: string;
        reference: string | null;
        reject_reason: string | null;
        void_reason: string | null;
        approved_at: string | null;
        cash_account: { name: string };
        to_cash_account: { name: string } | null;
        category: { name: string } | null;
        account: { code: string; name: string } | null;
        creator: { name: string } | null;
        approver: { name: string } | null;
        attachments: { id: number; name: string; url: string }[];
    };
    journals: {
        id: number;
        number: string;
        date: string;
        description: string;
        lines: { id: number; debit: string; credit: string; account: { code: string; name: string } }[];
    }[];
    can: { approve: boolean; void: boolean };
}
const tone: Record<string, string> = { posted: 'posted', pending: 'requested', rejected: 'void', void: 'void' };

export default function VoucherShow({ voucher: v, journals, can }: Props) {
    const idem = useIdempotency();
    const [dialog, setDialog] = useState<null | 'reject' | 'void'>(null);
    const form = useForm({ reason: '' });
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Biaya & kas', href: '/finance/vouchers' },
                { title: v.number, href: '#' },
            ]}
        >
            <Head title={v.number} />
            <PageHeader
                icon={Receipt}
                title={v.number}
                description={
                    <span className="flex items-center gap-2">
                        {v.type_label} · {date(v.date)} · <DocStatus status={tone[v.status]} label={v.status_label} />
                    </span>
                }
                actions={
                    <>
                        {can.approve && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('reject')}>
                                <XCircle /> Tolak
                            </Button>
                        )}
                        {can.approve && (
                            <Button onClick={() => router.post(`/finance/vouchers/${v.id}/approve`, {}, { headers: idem.headers() })}>
                                <CheckCircle2 /> Setujui
                            </Button>
                        )}
                        {can.void && (
                            <Button variant="outline" className="text-destructive" onClick={() => setDialog('void')}>
                                <Ban /> Batalkan
                            </Button>
                        )}
                    </>
                }
            />
            <TaggingBadges project={v.project} department={v.department} tags={v.tags} />
            {v.reject_reason && <div className="bg-destructive/10 text-destructive rounded-lg px-4 py-3 text-sm">Ditolak: {v.reject_reason}</div>}
            {v.void_reason && (
                <div className="bg-destructive/10 text-destructive rounded-lg px-4 py-3 text-sm">
                    Dibatalkan: {v.void_reason}. Kas & jurnal sudah dibalik.
                </div>
            )}
            <div className="grid gap-4 lg:grid-cols-[1fr_360px]">
                <Panel title="Jurnal" description="Pencatatan akuntansi otomatis dari voucher ini.">
                    {journals.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-4 text-sm">Belum diposting (menunggu persetujuan).</p>
                    ) : (
                        journals.map((j) => (
                            <div key={j.id} className="border-b last:border-0">
                                <div className="text-muted-foreground px-4 pt-3 text-xs">
                                    {j.number} · {j.description}
                                </div>
                                <table className="w-full text-sm">
                                    <tbody>
                                        {j.lines.map((l) => (
                                            <tr key={l.id}>
                                                <td className={`px-4 py-1 ${Number(l.credit) > 0 ? 'pl-10' : ''}`}>
                                                    {l.account.code} · {l.account.name}
                                                </td>
                                                <td className="tabular px-4 py-1 text-right">{Number(l.debit) > 0 ? rupiah(l.debit) : ''}</td>
                                                <td className="tabular px-4 py-1 text-right">{Number(l.credit) > 0 ? rupiah(l.credit) : ''}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ))
                    )}
                </Panel>
                <Panel title="Detail">
                    <dl className="divide-y text-sm">
                        {[
                            ['Jumlah', rupiah(v.amount)],
                            [v.type === 'transfer' ? 'Dari' : v.type === 'expense' ? 'Dibayar dari' : 'Akun kas', v.cash_account.name],
                            ...(v.to_cash_account ? [['Ke', v.to_cash_account.name]] : []),
                            ...(v.category ? [['Kategori', v.category.name]] : []),
                            ...(v.account ? [['Akun', `${v.account.code} · ${v.account.name}`]] : []),
                            ['Keterangan', v.description],
                            ['Referensi', v.reference ?? '—'],
                            ['Dibuat oleh', v.creator?.name ?? '—'],
                            ['Disetujui', v.approver ? `${v.approver.name} · ${dateTime(v.approved_at)}` : '—'],
                        ].map(([k, val]) => (
                            <div key={k} className="flex justify-between gap-3 px-4 py-2">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd className="text-right">{val}</dd>
                            </div>
                        ))}
                    </dl>
                    {v.attachments.length > 0 && (
                        <ul className="border-t text-sm">
                            {v.attachments.map((a) => (
                                <li key={a.id}>
                                    <a href={a.url} target="_blank" rel="noopener" className="hover:bg-muted/50 flex items-center gap-2 px-4 py-2">
                                        <FileText className="size-4" />
                                        {a.name}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
            <ConfirmDialog
                open={!!dialog}
                onOpenChange={(o) => !o && setDialog(null)}
                title={dialog === 'reject' ? 'Tolak pengajuan biaya?' : 'Batalkan voucher?'}
                description={dialog === 'void' ? 'Kas dan jurnal akan dibalik; histori tetap tersimpan.' : undefined}
                confirmLabel={dialog === 'reject' ? 'Tolak' : 'Batalkan'}
                destructive
                processing={form.processing}
                onConfirm={() =>
                    form.post(`/finance/vouchers/${v.id}/${dialog}`, {
                        headers: idem.headers(),
                        onSuccess: () => {
                            idem.renew();
                            setDialog(null);
                        },
                    })
                }
            >
                <Field label="Alasan" required error={form.errors.reason}>
                    <Textarea value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                </Field>
            </ConfirmDialog>
        </AppLayout>
    );
}
