import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { getJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { Bell, CheckCircle2 } from 'lucide-react';
import { useEffect, useState } from 'react';

type Item = { type: string; title: string; text: string; url: string; tone: 'danger' | 'warning' | 'info'; count: number };

/** Lonceng notifikasi: jatuh tempo, stok menipis, persetujuan tertunda (diperbarui tiap navigasi & tiap 2 menit). */
export function NotificationBell() {
    const [data, setData] = useState<{ items: Item[]; count: number }>({ items: [], count: 0 });
    useEffect(() => {
        const load = () =>
            getJson<{ items: Item[]; count: number }>('/notifications')
                .then(setData)
                .catch(() => {});
        load();
        const t = setInterval(load, 120000);
        const off = router.on('navigate', load);
        return () => {
            clearInterval(t);
            off();
        };
    }, []);
    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button variant="ghost" size="icon" className="relative size-9" aria-label="Notifikasi">
                    <Bell className="size-4.5" />
                    {data.count > 0 && (
                        <span className="bg-destructive absolute top-1 right-1 flex min-w-4 items-center justify-center rounded-full px-1 text-[10px] font-semibold text-white">
                            {data.count > 99 ? '99+' : data.count}
                        </span>
                    )}
                </Button>
            </PopoverTrigger>
            <PopoverContent align="end" className="w-80">
                <div className="border-b px-4 py-2 text-sm font-semibold">Perlu perhatian</div>
                {data.items.length === 0 ? (
                    <div className="text-muted-foreground flex items-center gap-2 px-4 py-6 text-sm">
                        <CheckCircle2 className="text-success size-4" /> Semua aman. Tidak ada yang perlu ditindaklanjuti.
                    </div>
                ) : (
                    <ul className="divide-y">
                        {data.items.map((i) => (
                            <li key={i.type}>
                                <Link href={i.url} className="hover:bg-muted/50 flex items-start gap-3 px-4 py-3">
                                    <span
                                        className={cn(
                                            'mt-0.5 min-w-6 rounded-full px-1.5 text-center text-xs font-semibold',
                                            i.tone === 'danger'
                                                ? 'bg-destructive/10 text-destructive'
                                                : i.tone === 'warning'
                                                  ? 'bg-warning/10 text-warning'
                                                  : 'bg-accent text-accent-foreground',
                                        )}
                                    >
                                        {i.count}
                                    </span>
                                    <span className="text-sm">
                                        <span className="block font-medium">{i.title}</span>
                                        <span className="text-muted-foreground block text-xs">{i.text}</span>
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </PopoverContent>
        </Popover>
    );
}
