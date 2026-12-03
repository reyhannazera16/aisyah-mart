import { PageHeader, Panel } from '@/components/app/page';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { Head, Link } from '@inertiajs/react';
import { BarChart3, BookOpenCheck, ChevronRight, Package, Search, ShieldAlert, ShoppingBag, ShoppingCart, Wallet } from 'lucide-react';
import { useState } from 'react';

type Item = { key: string; title: string; description: string };
type Group = { key: string; title: string; items: Item[] };
type Fin = { href: string; title: string; description: string };

const icons: Record<string, React.ElementType> = { control: ShieldAlert, sales: ShoppingCart, purchase: ShoppingBag, stock: Package, finance: Wallet };

export default function ReportsIndex({ groups, financial }: { groups: Group[]; financial: Fin[] }) {
    const [q, setQ] = useState('');
    const match = (t: string, d: string) => !q || `${t} ${d}`.toLowerCase().includes(q.toLowerCase());
    const all = [
        ...groups.map((g) => ({
            key: g.key,
            title: g.title,
            items: g.items.map((i) => ({ href: `/reports/${i.key}`, title: i.title, description: i.description })),
        })),
        ...(financial.length ? [{ key: 'accounting', title: 'Akuntansi & keuangan', items: financial }] : []),
    ]
        .map((g) => ({ ...g, items: g.items.filter((i) => match(i.title, i.description)) }))
        .filter((g) => g.items.length);

    return (
        <AppLayout breadcrumbs={[{ title: 'Laporan', href: '/reports' }]}>
            <Head title="Pusat laporan" />
            <PageHeader
                icon={BarChart3}
                title="Pusat laporan"
                description="Semua laporan di satu tempat. Setiap laporan bisa difilter, diklik sampai ke transaksinya, dicetak, dan diexport ke Excel, CSV, atau PDF."
                actions={
                    <div className="relative w-full sm:w-64">
                        <Search className="text-muted-foreground absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                        <Input className="h-9 pl-8" placeholder="Cari laporan…" value={q} onChange={(e) => setQ(e.target.value)} />
                    </div>
                }
            />
            {all.length === 0 && <p className="text-muted-foreground py-10 text-center text-sm">Tidak ada laporan yang cocok dengan “{q}”.</p>}
            <div className="grid gap-4 lg:grid-cols-2">
                {all.map((g) => {
                    const Icon = icons[g.key] ?? BookOpenCheck;
                    return (
                        <Panel
                            key={g.key}
                            title={
                                <span className="flex items-center gap-2">
                                    <Icon className="text-primary size-4" /> {g.title}
                                </span>
                            }
                        >
                            <ul className="divide-y">
                                {g.items.map((i) => (
                                    <li key={i.href}>
                                        <Link href={i.href} className="hover:bg-muted/50 flex items-center gap-3 px-4 py-2.5 md:px-5">
                                            <div className="min-w-0 flex-1">
                                                <p className="text-sm font-medium">{i.title}</p>
                                                <p className="text-muted-foreground truncate text-xs">{i.description}</p>
                                            </div>
                                            <ChevronRight className="text-muted-foreground size-4 shrink-0" />
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    );
                })}
            </div>
        </AppLayout>
    );
}
