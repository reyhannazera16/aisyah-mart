import { Direction } from '@/components/app/inventory';
import { EmptyState, PageHeader, Pagination, Panel, useFilters } from '@/components/app/page';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { cashTypes as types } from '@/lib/cash-types';
import { dateTime, rupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Paginated } from '@/types';
import { Head } from '@inertiajs/react';
import { Landmark } from 'lucide-react';

interface Props {
    account: { id: number; name: string; type: string; balance: string; bank_name: string | null; account_number: string | null };
    opening: string;
    in: string;
    out: string;
    closing: string;
    rows: Paginated<{
        id: number;
        date: string;
        direction: string;
        type: string;
        amount: string;
        balance_after: string;
        reference_number: string | null;
        description: string | null;
        user: string | null;
        is_reversed: boolean;
    }>;
    filters: { from: string; to: string };
}

export default function CashCard({ account, opening, in: cin, out, closing, rows, filters }: Props) {
    const [f, setF] = useFilters(filters);
    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Keuangan', href: '/finance' },
                { title: account.name, href: '#' },
            ]}
        >
            <Head title={`Kartu kas ${account.name}`} />
            <PageHeader
                icon={Landmark}
                title={`Kartu kas — ${account.name}`}
                description={
                    account.account_number ? `${account.bank_name ?? ''} ${account.account_number}` : 'Riwayat uang masuk dan keluar akun ini.'
                }
                actions={
                    <div className="flex items-center gap-2">
                        <Input type="date" className="h-9" value={f.from} onChange={(e) => setF({ from: e.target.value })} />
                        <span className="text-muted-foreground text-xs">s/d</span>
                        <Input type="date" className="h-9" value={f.to} onChange={(e) => setF({ to: e.target.value })} />
                    </div>
                }
            />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {[
                    ['Saldo awal', opening, ''],
                    ['Masuk', cin, 'text-success'],
                    ['Keluar', out, 'text-destructive'],
                    ['Saldo akhir', closing, ''],
                ].map(([l, v, c]) => (
                    <div key={l} className="bg-card rounded-xl border p-4">
                        <div className="text-muted-foreground text-sm">{l}</div>
                        <div className={cn('tabular text-xl font-semibold', c)}>{rupiah(v)}</div>
                    </div>
                ))}
            </div>
            <Panel>
                {rows.data.length === 0 ? (
                    <EmptyState icon={Landmark} title="Tidak ada mutasi pada periode ini" />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                                <tr>
                                    <th className="px-4 py-2 text-left">Waktu</th>
                                    <th className="px-4 py-2 text-left">Keterangan</th>
                                    <th className="px-4 py-2 text-right">Masuk</th>
                                    <th className="px-4 py-2 text-right">Keluar</th>
                                    <th className="px-4 py-2 text-right">Saldo</th>
                                    <th className="px-4 py-2 text-left">Oleh</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rows.data.map((r) => (
                                    <tr key={r.id} className={cn(r.is_reversed && 'text-muted-foreground line-through')}>
                                        <td className="px-4 py-2 whitespace-nowrap">{dateTime(r.date)}</td>
                                        <td className="px-4 py-2">
                                            <Direction direction={r.direction} label={types[r.type] ?? r.type} />
                                            <div className="text-muted-foreground text-xs">
                                                {r.reference_number} {r.description ? `· ${r.description}` : ''}
                                            </div>
                                        </td>
                                        <td className="tabular text-success px-4 py-2 text-right">{r.direction === 'in' ? rupiah(r.amount) : ''}</td>
                                        <td className="tabular text-destructive px-4 py-2 text-right">
                                            {r.direction === 'out' ? rupiah(r.amount) : ''}
                                        </td>
                                        <td className="tabular px-4 py-2 text-right font-medium">{rupiah(r.balance_after)}</td>
                                        <td className="text-muted-foreground px-4 py-2 text-xs">{r.user ?? 'Sistem'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination data={rows} />
            </Panel>
        </AppLayout>
    );
}
