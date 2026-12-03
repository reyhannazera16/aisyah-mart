import { EmptyState, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { PeriodFilter } from '@/components/app/report';
import AppLayout from '@/layouts/app-layout';
import { date, rupiah } from '@/lib/format';
import { type Option } from '@/types';
import { Head, router } from '@inertiajs/react';
import { BookText } from 'lucide-react';

interface Props {
    account: { id: number; code: string; name: string; normal_balance: string } | null;
    report: null | {
        opening: string;
        closing: string;
        debit: string;
        credit: string;
        rows: {
            id: number;
            date: string;
            debit: string;
            credit: string;
            memo: string | null;
            number: string;
            description: string;
            reference_number: string | null;
            balance: string;
        }[];
    };
    accounts: Option[];
    filters: { from: string; to: string; account_id: string };
}

export default function Ledger({ account, report, accounts, filters }: Props) {
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Akuntansi', href: '#' },
                { title: 'Buku besar', href: '#' },
            ]}
        >
            <Head title="Buku besar" />
            <PageHeader
                icon={BookText}
                title="Buku besar"
                description="Seluruh transaksi yang memengaruhi satu akun, lengkap dengan saldo berjalan."
                actions={<PeriodFilter url="/accounting/ledger" from={filters.from} to={filters.to} extra={{ account_id: filters.account_id }} />}
            />
            <div className="max-w-md">
                <SelectInput
                    value={filters.account_id}
                    onChange={(v) => router.get('/accounting/ledger', { ...filters, account_id: v }, { preserveState: true })}
                    options={accounts}
                    placeholder="Pilih akun"
                />
            </div>
            {!report || !account ? (
                <Panel>
                    <EmptyState icon={BookText} title="Pilih akun" />
                </Panel>
            ) : (
                <Panel
                    title={`${account.code} · ${account.name}`}
                    description={`Saldo normal ${account.normal_balance === 'debit' ? 'debit' : 'kredit'}`}
                >
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Tanggal</th>
                                    <th className="px-4 py-2 text-left">Keterangan</th>
                                    <th className="px-4 py-2 text-right">Debit</th>
                                    <th className="px-4 py-2 text-right">Kredit</th>
                                    <th className="px-4 py-2 text-right">Saldo</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                <tr className="text-muted-foreground">
                                    <td className="px-4 py-2" colSpan={4}>
                                        Saldo awal
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">{rupiah(report.opening)}</td>
                                </tr>
                                {report.rows.map((l) => (
                                    <tr key={l.id}>
                                        <td className="px-4 py-1.5 whitespace-nowrap">{date(l.date, 'short')}</td>
                                        <td className="px-4 py-1.5">
                                            {l.description}
                                            <div className="text-muted-foreground font-mono text-xs">
                                                {l.number}
                                                {l.reference_number ? ` · ${l.reference_number}` : ''}
                                                {l.memo ? ` · ${l.memo}` : ''}
                                            </div>
                                        </td>
                                        <td className="tabular px-4 py-1.5 text-right">{Number(l.debit) ? rupiah(l.debit) : ''}</td>
                                        <td className="tabular px-4 py-1.5 text-right">{Number(l.credit) ? rupiah(l.credit) : ''}</td>
                                        <td className="tabular px-4 py-1.5 text-right font-medium">{rupiah(l.balance)}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t-2 font-semibold">
                                    <td className="px-4 py-2" colSpan={2}>
                                        Saldo akhir
                                    </td>
                                    <td className="tabular px-4 py-2 text-right">{rupiah(report.debit)}</td>
                                    <td className="tabular px-4 py-2 text-right">{rupiah(report.credit)}</td>
                                    <td className="tabular px-4 py-2 text-right">{rupiah(report.closing)}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </Panel>
            )}
        </AppLayout>
    );
}
