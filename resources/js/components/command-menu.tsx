import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { useCan } from '@/hooks/use-can';
import { rupiah } from '@/lib/format';
import { navigation, quickActions } from '@/lib/navigation';
import { router } from '@inertiajs/react';
import { Package, Search } from 'lucide-react';
import { useEffect, useState } from 'react';

interface ProductHit {
    id: number;
    sku: string;
    name: string;
    selling_price: string;
}

/**
 * Menu perintah global (Ctrl/⌘ + K): navigasi, aksi cepat, dan cari produk (nama/SKU/barcode).
 */
export function CommandMenu() {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [products, setProducts] = useState<ProductHit[]>([]);
    const can = useCan();

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.key === 'k' || e.key === 'K') && (e.metaKey || e.ctrlKey)) {
                e.preventDefault();
                setOpen((o) => !o);
            }
        };
        const onOpen = () => setOpen(true);
        window.addEventListener('keydown', onKey);
        window.addEventListener('open-command-menu', onOpen);
        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener('open-command-menu', onOpen);
        };
    }, []);

    useEffect(() => {
        if (!can('product.view') || query.trim().length < 2) {
            setProducts([]);
            return;
        }
        const ctrl = new AbortController();
        const t = setTimeout(() => {
            fetch(`/products/lookup?q=${encodeURIComponent(query.trim())}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal })
                .then((r) => (r.ok ? r.json() : []))
                .then(setProducts)
                .catch(() => {});
        }, 200);
        return () => {
            clearTimeout(t);
            ctrl.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);

    const go = (url: string) => {
        setOpen(false);
        setQuery('');
        router.visit(url);
    };

    const pages = navigation.flatMap((g) =>
        g.items
            .filter((i) => !i.soon && can(i.permission))
            .flatMap((i) =>
                i.children?.length
                    ? i.children.filter((c) => can(c.permission)).map((c) => ({ ...c, icon: i.icon, group: i.title }))
                    : [{ ...i, group: g.title }],
            ),
    );

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent className="overflow-hidden p-0 sm:max-w-xl">
                <DialogTitle className="sr-only">Menu perintah</DialogTitle>
                <DialogDescription className="sr-only">Cari halaman, aksi, atau produk</DialogDescription>
                <Command shouldFilter={true} loop>
                    <CommandInput placeholder="Cari halaman, aksi, produk, SKU, atau barcode…" value={query} onValueChange={setQuery} />
                    <CommandList>
                        <CommandEmpty>Tidak ada hasil untuk “{query}”.</CommandEmpty>
                        {products.length > 0 && (
                            <CommandGroup heading="Produk">
                                {products.map((p) => (
                                    <CommandItem key={p.id} value={`produk ${p.name} ${p.sku} ${query}`} onSelect={() => go(`/products/${p.id}`)}>
                                        <Package />
                                        <span className="flex-1 truncate">{p.name}</span>
                                        <span className="text-muted-foreground text-xs">{p.sku}</span>
                                        <span className="tabular text-xs">{rupiah(p.selling_price)}</span>
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        )}
                        <CommandGroup heading="Aksi cepat">
                            {quickActions
                                .filter((a) => can(a.permission))
                                .map((a) => (
                                    <CommandItem key={a.url} value={a.title} onSelect={() => go(a.url)}>
                                        <a.icon />
                                        {a.title}
                                    </CommandItem>
                                ))}
                        </CommandGroup>
                        <CommandGroup heading="Halaman">
                            {pages.map((p) => (
                                <CommandItem key={p.url + p.title} value={`${p.group} ${p.title}`} onSelect={() => go(p.url)}>
                                    {p.icon ? <p.icon /> : <Search />}
                                    <span>{p.title}</span>
                                    {p.group !== p.title && <span className="text-muted-foreground ml-auto text-xs">{p.group}</span>}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    </CommandList>
                </Command>
            </DialogContent>
        </Dialog>
    );
}
