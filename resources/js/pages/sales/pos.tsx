import { qty as fmtQty } from '@/components/app/inventory';
import { Field, MoneyInput, SelectInput } from '@/components/app/page';
import { type ProductHit } from '@/components/app/product-picker';
import { DeviceWatcher } from '@/components/pos/device-watcher';
import { CashDialog, HeldDialog, HistoryDialog } from '@/components/pos/pos-tools';
import { QrisBox } from '@/components/pos/qris-box';
import { ScannerControls } from '@/components/pos/scanner-controls';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { desktop, printReceipt } from '@/lib/desktop';
import { openCustomerDisplayWindow } from '@/lib/devices';
import { rupiah } from '@/lib/format';
import { getJson, postJson } from '@/lib/http';
import {
    enqueue,
    isNetworkError,
    loadCatalog,
    localQuote,
    offlineReceiptHtml,
    pendingSales,
    saveCatalog,
    searchCatalog,
    sendDisplay,
    syncQueue,
    type Catalog,
    type OfflineSale,
} from '@/lib/pos-offline';
import { debounce, deviceLabel, useRealtime } from '@/lib/realtime';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { type Option } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Archive,
    CheckCircle2,
    Coins,
    History,
    ImageOff,
    ListOrdered,
    LoaderCircle,
    LogOut,
    Minus,
    MonitorSmartphone,
    PauseCircle,
    Plus,
    Repeat,
    Printer,
    ScanBarcode,
    Search,
    Settings2,
    ShoppingCart,
    Tag,
    Trash2,
    User,
    Wallet,
    Wifi,
    WifiOff,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

type Method = { id: number; code: string; name: string; type: string; requires_reference: boolean };
type Line = {
    key: string;
    product_id: number;
    name: string;
    sku: string;
    unit_id: number;
    unit: string;
    units: { unit_id: number; code: string | null; conversion: string }[];
    qty: number;
    discount: number;
    stock: number | null;
    serials: string[];
    /** barang tukar wadah: pembeli TIDAK membawa wadah kosong → harga wadah ditambahkan */
    no_swap?: boolean;
};
type Quote = {
    lines: {
        product_id: number;
        unit_price: string;
        list_price: string;
        discount: string;
        promo_discount: string;
        promotion_name: string | null;
        subtotal: string;
        tax_amount: string;
        qty?: string;
        container_for_id?: number;
        container_name?: string;
        swap?: boolean;
    }[];
    gross_amount: string;
    line_discount: string;
    discount_amount: string;
    net_amount: string;
    tax_amount: string;
    rounding: string;
    total: string;
};
type Customer = { id: number; code: string; name: string; phone: string | null; price_level: string | null; credit_limit: string; points?: number };
type Done = { number: string; total: string; change: string; balance_due: string; print_url: string; points_earned?: number; offline?: OfflineSale };

interface Props {
    session: null | {
        id: number;
        number: string;
        opened_at: string;
        opening_cash: string;
        warehouse_id: number;
        warehouse: string;
        cash_account: string;
        terminal: string | null;
        summary: {
            transactions: number;
            omzet: string;
            credit: string;
            expected_cash: string;
            cash_in: string;
            cash_out: string;
            by_method: Record<string, string>;
        };
    };
    terminals: (Option & { warehouse_id: string; cash_account_id: string; busy: boolean })[];
    warehouses: Option[];
    cash_accounts: Option[];
    payment_methods: Method[];
    quick_products: {
        id: number;
        sku: string;
        name: string;
        selling_price: string;
        stock_qty: string;
        type: string;
        track_stock: boolean;
        image_url: string | null;
        category_id: number | null;
    }[];
    categories: Option[];
    settings: {
        default_opening_cash: number;
        blind_closing: boolean;
        merge_same_item: boolean;
        auto_print: boolean;
        receipt_paper: string;
        loyalty: { enabled: boolean; earn_per: string; point_value: string; min_redeem: number };
        offline_enabled: boolean;
        qris?: { merchant: string } | null;
    };
    can: { discount: boolean; price: boolean; cash: boolean; return: boolean };
}

export default function Pos(props: Props) {
    return props.session ? <PosScreen {...props} session={props.session} /> : <OpenSession {...props} />;
}

const TERMINAL_KEY = 'mart-pos-terminal';
const readTerminal = () => {
    try {
        return localStorage.getItem(TERMINAL_KEY) ?? '';
    } catch {
        return '';
    }
};

function OpenSession({ warehouses, cash_accounts, terminals, settings }: Props) {
    // terminal yang terakhir dipakai di perangkat ini diingat
    const remembered = terminals.find((t) => t.value === readTerminal() && !t.busy);
    const form = useForm({
        pos_terminal_id: remembered?.value ?? '',
        warehouse_id: remembered?.warehouse_id ?? warehouses[0]?.value ?? '',
        cash_account_id:
            remembered?.cash_account_id ?? cash_accounts.find((c) => /laci|kasir/i.test(c.label))?.value ?? cash_accounts[0]?.value ?? '',
        opening_cash: String(settings.default_opening_cash ?? 0),
    });
    const pickTerminal = (v: string) => {
        const t = terminals.find((x) => x.value === v);
        form.setData((d) => ({
            ...d,
            pos_terminal_id: v,
            warehouse_id: t?.warehouse_id ?? d.warehouse_id,
            cash_account_id: t?.cash_account_id ?? d.cash_account_id,
        }));
        try {
            localStorage.setItem(TERMINAL_KEY, v);
        } catch {
            /* penyimpanan lokal tidak tersedia */
        }
    };
    return (
        <AppLayout breadcrumbs={[{ title: 'Kasir', href: '/pos' }]}>
            <Head title="Buka kasir" />
            <div className="mx-auto w-full max-w-md">
                <div className="bg-card rounded-2xl border p-6 shadow-sm">
                    <div className="bg-accent text-accent-foreground mb-4 flex size-12 items-center justify-center rounded-xl">
                        <ShoppingCart className="size-6" />
                    </div>
                    <h1 className="text-xl font-semibold">Buka kasir</h1>
                    <p className="text-muted-foreground mt-1 text-sm">
                        Hitung uang di laci sebagai modal awal. Saat tutup kasir, sistem membandingkan uang fisik dengan catatan transaksi.
                    </p>
                    <form
                        className="mt-6 grid gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/pos/open');
                        }}
                    >
                        {terminals.length > 0 && (
                            <Field label="Terminal kasir" error={form.errors.pos_terminal_id} help="Gudang & laci mengikuti terminal">
                                <SelectInput
                                    value={form.data.pos_terminal_id}
                                    onChange={pickTerminal}
                                    options={terminals.map((t) => ({ value: t.value, label: t.busy ? `${t.label} (sedang dipakai)` : t.label }))}
                                    allowEmpty
                                    emptyLabel="— Tanpa terminal —"
                                />
                            </Field>
                        )}
                        <Field label="Gudang / lokasi stok" required error={form.errors.warehouse_id}>
                            <SelectInput
                                value={form.data.warehouse_id}
                                onChange={(v) => form.setData('warehouse_id', v)}
                                options={warehouses}
                                disabled={!!form.data.pos_terminal_id}
                            />
                        </Field>
                        <Field label="Laci / akun kas" required error={form.errors.cash_account_id}>
                            <SelectInput
                                value={form.data.cash_account_id}
                                onChange={(v) => form.setData('cash_account_id', v)}
                                options={cash_accounts}
                                disabled={!!form.data.pos_terminal_id}
                            />
                        </Field>
                        <Field label="Modal awal (uang di laci)" required error={form.errors.opening_cash}>
                            <MoneyInput value={form.data.opening_cash} onChange={(v) => form.setData('opening_cash', v)} />
                        </Field>
                        <Button size="lg" disabled={form.processing}>
                            {form.processing && <LoaderCircle className="animate-spin" />} Buka kasir
                        </Button>
                    </form>
                    <Link href="/pos/sessions" className="text-primary mt-4 block text-center text-sm hover:underline">
                        Riwayat sesi kasir
                    </Link>
                </div>
            </div>
        </AppLayout>
    );
}

function PosScreen({ session, payment_methods, quick_products, categories, settings, can }: Props & { session: NonNullable<Props['session']> }) {
    const [lines, setLines] = useState<Line[]>([]);
    const [customer, setCustomer] = useState<Customer | null>(null);
    const [discount, setDiscount] = useState('');
    const [quote, setQuote] = useState<Quote | null>(null);
    const [quoting, setQuoting] = useState(false);
    const [scan, setScan] = useState('');
    const [hits, setHits] = useState<ProductHit[]>([]);
    const [payOpen, setPayOpen] = useState(false);
    const [done, setDone] = useState<Done | null>(null);
    const [online, setOnline] = useState(true);
    const [catalog, setCatalog] = useState<Catalog | null>(null);
    const [queued, setQueued] = useState(0);
    const [heldOpen, setHeldOpen] = useState(false);
    const [cashOpen, setCashOpen] = useState(false);
    const [histOpen, setHistOpen] = useState(false);
    const [points, setPoints] = useState('');
    const [cartOpen, setCartOpen] = useState(false); // keranjang di layar kecil (bottom sheet)
    const [cat, setCat] = useState('');
    const localSales = useRef(new Set<string>());
    // realtime: stok dari kasir lain, transaksi akun ini di perangkat lain, sesi ditutup pengawas
    const reloadStock = useMemo(() => debounce(() => router.reload({ only: ['quick_products'] }), 800), []);
    const reloadSession = useMemo(() => debounce(() => router.reload({ only: ['session'] }), 500), []);
    useRealtime(['stock.changed', 'sale.created', 'sale.voided', 'sale.paid', 'session.closed'], (events) => {
        for (const e of events) {
            if (e.type === 'stock.changed') reloadStock();
            if (e.type === 'session.closed' && e.subject_id === session.id) {
                toast.warning('Sesi kasir ini ditutup dari perangkat lain.');
                router.reload();
                return;
            }
            if (e.type.startsWith('sale.') && e.payload.session_id === session.id) {
                reloadSession();
                const num = String(e.payload.number ?? '');
                if (e.type === 'sale.created' && !localSales.current.has(num)) {
                    toast.info(`Transaksi ${num} (${rupiah(String(e.payload.total ?? 0))}) masuk dari ${deviceLabel(e.payload.device)}.`);
                }
            }
        }
    });
    const shownProducts = cat ? quick_products.filter((p) => String(p.category_id) === cat) : quick_products;
    const user = usePage<{ auth: { user: { name: string } }; business?: { name: string } }>().props;
    const offlineOk = settings.offline_enabled && !!catalog;
    const [closeOpen, setCloseOpen] = useState(false);
    const [custOpen, setCustOpen] = useState(false);
    const scanRef = useRef<HTMLInputElement>(null);

    // HP/tablet (layar sentuh): jangan fokus otomatis — keyboard layar akan muncul & menutupi kasir.
    // Scanner Bluetooth/USB tetap terbaca lewat penangkap scan global walau kolom tidak aktif.
    const touchOnly = typeof window !== 'undefined' && window.matchMedia?.('(hover: none) and (pointer: coarse)').matches;
    const focusScan = () => !touchOnly && setTimeout(() => scanRef.current?.focus(), 30);
    useEffect(() => {
        focusScan();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // ── semi-offline: katalog di perangkat, deteksi koneksi, kirim antrian otomatis ──
    const refreshQueue = () =>
        pendingSales()
            .then((r) => setQueued(r.length))
            .catch(() => undefined);
    const sync = useCallback(async (manual = false) => {
        const r = await syncQueue();
        refreshQueue();
        if (r.sent) toast.success(`${r.sent} transaksi offline terkirim ke server.`);
        if (r.failed) toast.error(`${r.failed} transaksi offline ditolak server — cek di Riwayat (F8).`);
        if (manual && r.offline) toast.error('Masih belum terhubung ke server.');
        if (r.sent) router.reload({ only: ['session'] });
    }, []);
    useEffect(() => {
        if (!settings.offline_enabled) return;
        loadCatalog()
            .then((c) => c && setCatalog(c))
            .catch(() => undefined);
        getJson<Catalog>('/pos/catalog')
            .then((c) => {
                setCatalog(c);
                saveCatalog(c).catch(() => undefined);
            })
            .catch(() => undefined);
        refreshQueue();
        sync();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    useEffect(() => {
        const ping = () =>
            fetch('/up', { cache: 'no-store' })
                .then((r) => {
                    if (!r.ok) throw new Error();
                    setOnline((was) => {
                        if (!was) sync();
                        return true;
                    });
                })
                .catch(() => setOnline(false));
        const goOffline = () => setOnline(false);
        window.addEventListener('online', ping);
        window.addEventListener('offline', goOffline);
        const t = setInterval(ping, online ? 30000 : 8000);
        return () => {
            clearInterval(t);
            window.removeEventListener('online', ping);
            window.removeEventListener('offline', goOffline);
        };
    }, [online, sync]);

    // pratinjau total dari server (harga level, promo, PPN, pembulatan)
    useEffect(() => {
        if (lines.length === 0) {
            setQuote(null);
            return;
        }
        setQuoting(true);
        const t = setTimeout(() => {
            const local = () => setQuote(localQuote(catalog!, lines, Number(discount || 0)));
            if (!online && offlineOk) {
                local();
                setQuoting(false);
                return;
            }
            postJson<Quote>('/pos/quote', payload())
                .then(setQuote)
                .catch((e) => {
                    if (isNetworkError(e) && offlineOk) {
                        setOnline(false);
                        local();
                    } else toast.error(e.message);
                })
                .finally(() => setQuoting(false));
        }, 250);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [JSON.stringify(lines), customer?.id, discount, points, online]);

    const payload = () => ({
        customer_id: customer?.id ?? null,
        discount_amount: discount || 0,
        points_redeem: customer && Number(points) > 0 ? Number(points) : undefined,
        items: lines.map((l) => ({
            product_id: l.product_id,
            unit_id: l.unit_id,
            qty: l.qty,
            discount: l.discount || 0,
            no_swap: l.no_swap || undefined,
            serials: l.serials.length ? l.serials : undefined,
        })),
    });

    const add = useCallback(
        (p: ProductHit | Props['quick_products'][number], unitId?: number) => {
            const base = 'base_unit_id' in p ? p.base_unit_id : undefined;
            const units = 'units' in p ? p.units : [];
            const uid = unitId ?? ('matched_unit' in p && p.matched_unit ? p.matched_unit.unit_id : (base ?? 0));
            const serial = 'matched_serial' in p && p.matched_serial ? p.matched_serial : null;
            const scaleQty = 'scale_qty' in p && p.scale_qty ? Number(p.scale_qty) : null;
            setLines((prev) => {
                // nomor seri yang sama tidak boleh discan dua kali
                if (serial && prev.some((l) => l.serials.includes(serial))) return prev;
                const idx =
                    !scaleQty && (settings.merge_same_item || serial)
                        ? prev.findIndex((l) => l.product_id === p.id && (uid === 0 || l.unit_id === uid))
                        : -1;
                if (idx >= 0)
                    return prev.map((l, i) => (i === idx ? { ...l, qty: l.qty + 1, serials: serial ? [...l.serials, serial] : l.serials } : l));
                return [
                    ...prev,
                    {
                        key: `${p.id}-${Date.now()}`,
                        product_id: p.id,
                        name: p.name,
                        sku: p.sku,
                        unit_id: uid,
                        unit: units.find((u) => u.unit_id === uid)?.code ?? ('unit' in p ? (p.unit ?? '') : ''),
                        units,
                        qty: scaleQty ?? 1,
                        discount: 0,
                        stock: 'available' in p && p.available !== undefined ? Number(p.available) : 'stock_qty' in p ? Number(p.stock_qty) : null,
                        serials: serial ? [serial] : [],
                    },
                ];
            });
        },
        [settings.merge_same_item],
    );

    const lookup = async (q: string): Promise<ProductHit[]> => {
        if (!online && offlineOk) return searchCatalog(catalog!, q) as ProductHit[];
        try {
            return await getJson<ProductHit[]>(`/products/lookup?q=${encodeURIComponent(q)}&warehouse_id=${session.warehouse_id}`);
        } catch (e) {
            if (isNetworkError(e) && offlineOk) {
                setOnline(false);
                return searchCatalog(catalog!, q) as ProductHit[];
            }
            throw e;
        }
    };

    const addQuick = async (id: number, sku: string) => {
        const rows = await lookup(sku);
        const p = rows.find((r) => r.id === id);
        if (p) add(p, p.base_unit_id);
        focusScan();
    };

    // input scan: barcode + Enter → langsung masuk keranjang; ketik nama → daftar hasil
    useEffect(() => {
        if (scan.trim().length < 2) {
            setHits([]);
            return;
        }
        const ctrl = new AbortController();
        const t = setTimeout(() => {
            if (!online && offlineOk) return setHits(searchCatalog(catalog!, scan.trim()) as ProductHit[]);
            fetch(`/products/lookup?q=${encodeURIComponent(scan.trim())}&warehouse_id=${session.warehouse_id}`, {
                headers: { Accept: 'application/json' },
                signal: ctrl.signal,
            })
                .then((r) => (r.ok ? r.json() : []))
                .then((rows: ProductHit[]) => !ctrl.signal.aborted && setHits(rows))
                .catch(
                    (e) => !ctrl.signal.aborted && isNetworkError(e) && offlineOk && setHits(searchCatalog(catalog!, scan.trim()) as ProductHit[]),
                );
        }, 150);
        return () => {
            clearTimeout(t);
            ctrl.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [scan, session.warehouse_id, online, catalog]);

    const onScanCode = async (code: string) => {
        const rows = await lookup(code).catch(() => [] as ProductHit[]);
        const exact = rows.find((h) => h.exact) ?? (rows.length === 1 ? rows[0] : null);
        if (exact) {
            add(exact);
            navigator.vibrate?.(30);
        } else toast.error(`Barcode "${code}" tidak ditemukan.`);
    };

    const onScanEnter = async () => {
        const q = scan.trim();
        if (!q) {
            if (lines.length) setPayOpen(true);
            return;
        }
        // selalu cari ulang untuk kode yang sedang di-scan (hasil saran bisa milik ketikan sebelumnya)
        setScan('');
        setHits([]);
        const rows = await lookup(q).catch(() => [] as ProductHit[]);
        const exact = rows.find((h) => h.exact) ?? (rows.length === 1 ? rows[0] : null);
        if (exact) add(exact);
        else toast.error(`Produk "${q}" tidak ditemukan.`);
    };

    const resetCart = () => {
        setLines([]);
        setDiscount('');
        setCustomer(null);
        setPoints('');
        setQuote(null);
    };
    const holdCart = async () => {
        if (!lines.length) return;
        const label = window.prompt('Nama/penanda transaksi ditunda (opsional):', customer?.name ?? '') ?? null;
        if (label === null) return;
        try {
            const r = await postJson<{ label: string }>('/pos/held', { label, total: quote?.total ?? 0, cart: { lines, customer, discount } });
            toast.success(`Transaksi ditunda: ${r.label}`);
            resetCart();
            focusScan();
        } catch (e) {
            toast.error((e as Error).message);
        }
    };
    const recall = (cart: unknown) => {
        const c = cart as { lines: Line[]; customer: Customer | null; discount: string };
        if (lines.length && !confirm('Keranjang sekarang akan diganti. Lanjutkan?')) return;
        setLines(c.lines.map((l) => ({ ...l, serials: l.serials ?? [] })));
        setCustomer(c.customer);
        setDiscount(c.discount ?? '');
        setHeldOpen(false);
        focusScan();
    };

    // ── layar pelanggan: kirim isi keranjang ke jendela layar pelanggan ──
    useEffect(() => {
        if (done) return;
        if (!lines.length) return sendDisplay({ type: 'idle' });
        sendDisplay({
            type: 'cart',
            lines: lines.flatMap((l) => {
                const charge = quote?.lines.find((x) => x.container_for_id === l.product_id);
                const row = {
                    name: l.name,
                    qty: l.qty,
                    unit: l.unit,
                    subtotal: Number(quote?.lines.find((x) => x.product_id === l.product_id && !x.container_for_id)?.subtotal ?? 0),
                };
                return charge ? [row, { name: charge.container_name ?? 'Harga wadah', qty: Number(charge.qty ?? l.qty), unit: '', subtotal: Number(charge.subtotal) }] : [row];
            }),
            discount: Number(quote?.line_discount ?? 0) + Number(quote?.discount_amount ?? 0),
            tax: Number(quote?.tax_amount ?? 0),
            total: Number(quote?.total ?? 0),
            customer: customer?.name ?? null,
            points: customer?.points,
        });
        // jendela bayar ditutup (mis. batal QRIS) → layar pelanggan kembali menampilkan keranjang
    }, [lines, quote, customer, done, payOpen]);

    useEffect(() => {
        const key = (e: KeyboardEvent) => {
            if (e.key === 'F6') {
                e.preventDefault();
                holdCart();
            }
            if (e.key === 'F7') {
                e.preventDefault();
                setHeldOpen(true);
            }
            if (e.key === 'F8') {
                e.preventDefault();
                setHistOpen(true);
            }
            if (e.key === 'F2') {
                e.preventDefault();
                focusScan();
            }
            if (e.key === 'F4') {
                e.preventDefault();
                setCustOpen(true);
            }
            if (e.key === 'F9' && lines.length) {
                e.preventDefault();
                setPayOpen(true);
            }
        };
        window.addEventListener('keydown', key);
        return () => window.removeEventListener('keydown', key);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [lines.length, quote]);

    const printOffline = (sale: OfflineSale) => {
        const html = offlineReceiptHtml(sale, user.business?.name ?? 'Struk', user.auth.user.name, payment_methods);
        if (desktop?.printHtml) return desktop.printHtml(html).then((r) => !r.ok && toast.error(r.error));
        const w = window.open('', 'struk-offline', 'width=420,height=640');
        w?.document.write(html);
        w?.document.close();
    };

    const total = Number(quote?.total ?? 0);
    const qLine = (l: Line) => quote?.lines.find((x) => x.product_id === l.product_id && !x.container_for_id);
    const qCharge = (l: Line) => quote?.lines.find((x) => x.container_for_id === l.product_id);
    const itemCount = lines.reduce((s, l) => s + l.qty, 0);

    const cartPanel = (
        <>
            <div className="flex items-center gap-2 border-b p-3">
                <button
                    type="button"
                    onClick={() => setCustOpen(true)}
                    className="hover:bg-muted flex flex-1 items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm"
                >
                    <User className="text-muted-foreground size-4" />
                    {customer ? (
                        <span>
                            <b>{customer.name}</b>
                            {customer.price_level && <span className="text-muted-foreground"> · {customer.price_level}</span>}
                        </span>
                    ) : (
                        <span className="text-muted-foreground">Pelanggan umum (F4)</span>
                    )}
                </button>
                {customer && (
                    <Button variant="ghost" size="icon" className="size-8" onClick={() => setCustomer(null)}>
                        <X />
                    </Button>
                )}
                {desktop && (
                    <>
                        <Button
                            variant="ghost"
                            size="icon"
                            className="size-8"
                            title="Buka laci kas"
                            onClick={async () => {
                                const r = await desktop!.openDrawer('manual');
                                if (!r.ok) return toast.error(r.error);
                                // buka laci tanpa transaksi dicatat di log audit
                                postJson('/pos/drawer-opened', {}).catch(() => undefined);
                                toast.success('Laci kas dibuka.');
                            }}
                        >
                            <Archive />
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            className="size-8"
                            title="Pengaturan perangkat (Ctrl+Shift+S)"
                            onClick={() => desktop!.openSettings()}
                        >
                            <Settings2 />
                        </Button>
                    </>
                )}
                <Button variant="ghost" size="icon" className="size-8" title="Tutup kasir" onClick={() => setCloseOpen(true)}>
                    <LogOut />
                </Button>
            </div>

            <div className="flex-1 overflow-y-auto">
                {lines.length === 0 ? (
                    <div className="text-muted-foreground flex h-full min-h-48 flex-col items-center justify-center p-6 text-center text-sm">
                        <ShoppingCart className="mb-2 size-8 opacity-40" />
                        Scan barang untuk memulai transaksi.
                    </div>
                ) : (
                    <ul className="divide-y">
                        {lines.map((l) => {
                            const q = qLine(l);
                            const over = l.stock !== null && l.qty * Number(l.units.find((u) => u.unit_id === l.unit_id)?.conversion ?? 1) > l.stock;
                            return (
                                <li key={l.key} className="p-3">
                                    <div className="flex items-start gap-2">
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-medium">{l.name}</div>
                                            <div className="text-muted-foreground text-xs">
                                                {rupiah(q?.unit_price)} / {l.unit}
                                                {over && <span className="text-destructive"> · stok {fmtQty(l.stock)}</span>}
                                            </div>
                                            {l.serials.length > 0 && (
                                                <div className="text-muted-foreground truncate font-mono text-[11px]">SN: {l.serials.join(', ')}</div>
                                            )}
                                            {q?.container_name && (
                                                <button
                                                    type="button"
                                                    onClick={() => setLines(lines.map((x) => (x.key === l.key ? { ...x, no_swap: !x.no_swap } : x)))}
                                                    className={cn(
                                                        'mt-1 flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-left text-xs',
                                                        l.no_swap ? 'border-warning text-warning' : 'border-success/40 text-success',
                                                    )}
                                                    title="Ketuk untuk mengganti"
                                                >
                                                    <Repeat className="size-3 shrink-0" />
                                                    {l.no_swap
                                                        ? `Beli + wadah baru (${rupiah(qCharge(l)?.subtotal ?? 0)})`
                                                        : `Tukar ${q.container_name.replace(/\s*kosong\s*/i, ' ').trim()} kosong`}
                                                </button>
                                            )}
                                            {q?.promotion_name && (
                                                <div className="text-success flex items-center gap-1 text-xs">
                                                    <Tag className="size-3" />
                                                    {q.promotion_name} −{rupiah(q.promo_discount)}
                                                </div>
                                            )}
                                        </div>
                                        <div className="tabular text-sm font-semibold">{rupiah(q?.subtotal)}</div>
                                    </div>
                                    <div className="mt-2 flex items-center gap-1">
                                        <Button
                                            variant="outline"
                                            size="icon"
                                            className="size-8 lg:size-7"
                                            onClick={() =>
                                                setLines(
                                                    lines.map((x) =>
                                                        x.key === l.key
                                                            ? {
                                                                  ...x,
                                                                  qty: Math.max(1, x.qty - 1),
                                                                  serials: x.serials.slice(0, Math.max(1, x.qty - 1)),
                                                              }
                                                            : x,
                                                    ),
                                                )
                                            }
                                        >
                                            <Minus />
                                        </Button>
                                        <Input
                                            className="tabular h-8 w-16 text-center lg:h-7 lg:w-14"
                                            value={l.qty}
                                            inputMode="decimal"
                                            onChange={(e) => {
                                                const v = Number(e.target.value.replace(',', '.'));
                                                if (v > 0) setLines(lines.map((x) => (x.key === l.key ? { ...x, qty: v } : x)));
                                            }}
                                        />
                                        <Button
                                            variant="outline"
                                            size="icon"
                                            className="size-8 lg:size-7"
                                            onClick={() => setLines(lines.map((x) => (x.key === l.key ? { ...x, qty: x.qty + 1 } : x)))}
                                        >
                                            <Plus />
                                        </Button>
                                        {l.units.length > 1 && (
                                            <select
                                                className="bg-background h-7 rounded-md border px-1 text-xs"
                                                value={l.unit_id}
                                                onChange={(e) => {
                                                    const u = l.units.find((x) => x.unit_id === Number(e.target.value));
                                                    setLines(
                                                        lines.map((x) =>
                                                            x.key === l.key ? { ...x, unit_id: Number(e.target.value), unit: u?.code ?? '' } : x,
                                                        ),
                                                    );
                                                }}
                                            >
                                                {l.units.map((u) => (
                                                    <option key={u.unit_id} value={u.unit_id}>
                                                        {u.code}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                        {can.discount && (
                                            <Input
                                                className="tabular ml-auto h-7 w-24 text-right text-xs"
                                                placeholder="Diskon Rp"
                                                value={l.discount || ''}
                                                inputMode="numeric"
                                                onChange={(e) =>
                                                    setLines(
                                                        lines.map((x) =>
                                                            x.key === l.key ? { ...x, discount: Number(e.target.value.replace(/\D/g, '')) } : x,
                                                        ),
                                                    )
                                                }
                                            />
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className={cn('text-destructive size-7', !can.discount && 'ml-auto')}
                                            onClick={() => setLines(lines.filter((x) => x.key !== l.key))}
                                        >
                                            <Trash2 />
                                        </Button>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>

            <div className="border-t p-3 text-sm">
                <Row label={`Subtotal (${fmtQty(itemCount)} item)`} value={rupiah(Number(quote?.gross_amount ?? 0))} />
                {Number(quote?.line_discount) > 0 && <Row label="Diskon & promo" value={`−${rupiah(quote?.line_discount)}`} tone="text-success" />}
                {can.discount && (
                    <div className="flex items-center justify-between py-0.5">
                        <span className="text-muted-foreground">Diskon transaksi</span>
                        <MoneyInput className="w-32" value={discount} onChange={setDiscount} />
                    </div>
                )}
                {settings.loyalty.enabled && customer && online && (
                    <div className="flex items-center justify-between gap-2 py-0.5">
                        <span className="text-muted-foreground flex items-center gap-1">
                            <Coins className="size-3.5" /> Pakai poin (punya {customer.points ?? 0})
                        </span>
                        <Input
                            className="tabular h-8 w-24 text-right"
                            inputMode="numeric"
                            value={points}
                            placeholder="0"
                            onChange={(e) => setPoints(String(Math.min(Number(e.target.value.replace(/\D/g, '') || 0), customer.points ?? 0) || ''))}
                        />
                    </div>
                )}
                {Number(quote?.tax_amount) > 0 && <Row label="PPN" value={rupiah(quote?.tax_amount)} />}
                {Number(quote?.rounding) !== 0 && quote && <Row label="Pembulatan" value={rupiah(quote.rounding)} />}
                <div className="mt-2 flex items-center justify-between border-t pt-2">
                    <span className="font-semibold">Total</span>
                    <span className="tabular text-2xl font-bold">{quoting && !quote ? '…' : rupiah(total)}</span>
                </div>
                <div className="mt-3 grid grid-cols-[auto_1fr] gap-2">
                    <Button
                        variant="outline"
                        disabled={!lines.length}
                        onClick={() => {
                            resetCart();
                            focusScan();
                        }}
                    >
                        Batal
                    </Button>
                    <Button
                        size="lg"
                        className="h-12 text-base"
                        disabled={!lines.length || !quote || quoting}
                        onClick={() => (setCartOpen(false), setPayOpen(true))}
                    >
                        Bayar (F9)
                    </Button>
                </div>
            </div>
        </>
    );

    return (
        <AppLayout breadcrumbs={[{ title: 'Kasir', href: '/pos' }]}>
            <Head title="Kasir" />
            <div className="-m-2 flex flex-col gap-3 pb-28 sm:gap-4 md:-m-0 lg:grid lg:grid-cols-[minmax(0,1fr)_320px] lg:items-start lg:pb-0 xl:grid-cols-[minmax(0,1fr)_380px] 2xl:grid-cols-[minmax(0,1fr)_420px]">
                {/* kiri: scan & produk */}
                <div className="flex min-w-0 flex-col gap-3">
                    <div className="bg-card flex items-center gap-2 rounded-2xl border p-2 shadow-sm">
                        <ScanBarcode className="text-primary ml-2 hidden size-5 shrink-0 sm:block" />
                        <div className="relative flex-1">
                            <Input
                                ref={scanRef}
                                value={scan}
                                onChange={(e) => setScan(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        onScanEnter();
                                    }
                                    if (e.key === 'Escape') setScan('');
                                }}
                                placeholder="Scan barcode / ketik nama barang…"
                                className="h-11 border-0 text-base shadow-none focus-visible:ring-0 sm:h-12 sm:text-lg"
                                autoComplete="off"
                            />
                            {hits.length > 0 && (
                                <div className="bg-popover absolute top-12 right-0 left-0 z-30 max-h-80 overflow-y-auto rounded-lg border shadow-lg">
                                    {hits.map((h) => (
                                        <button
                                            key={h.id}
                                            type="button"
                                            className="hover:bg-accent flex w-full items-center gap-3 px-3 py-2 text-left text-sm"
                                            onClick={() => {
                                                add(h);
                                                setScan('');
                                                setHits([]);
                                                focusScan();
                                            }}
                                        >
                                            <span className="flex-1">
                                                <span className="font-medium">{h.name}</span>
                                                <span className="text-muted-foreground block text-xs">
                                                    {h.sku} · stok {fmtQty(h.available)}
                                                </span>
                                            </span>
                                            <span className="tabular font-medium">{rupiah(h.selling_price)}</span>
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                        <ScannerControls onCode={(code) => onScanCode(code)} />
                        <div className="text-muted-foreground hidden text-right text-xs 2xl:block">
                            <div>
                                {session.terminal ? `${session.terminal} · ` : ''}
                                {session.number} · {session.warehouse}
                            </div>
                            <div>F2 scan · F4 pelanggan · F6 tunda · F7 antrian · F8 riwayat · F9 bayar</div>
                        </div>
                    </div>

                    <div className="flex items-center gap-2 overflow-x-auto pb-1 [scrollbar-width:none]">
                        <span
                            className={cn(
                                'inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium',
                                online ? 'bg-success/10 text-success' : 'bg-warning/15 text-warning',
                            )}
                            title={catalog ? `Katalog offline: ${catalog.products.length} produk` : 'Katalog offline belum tersedia'}
                        >
                            {online ? <Wifi className="size-3.5" /> : <WifiOff className="size-3.5" />}
                            {online ? 'Online' : offlineOk ? 'Offline — disimpan di perangkat' : 'Offline'}
                        </span>
                        {queued > 0 && (
                            <button type="button" onClick={() => sync(true)} className="text-warning shrink-0 text-xs font-medium hover:underline">
                                {queued} transaksi menunggu dikirim · kirim sekarang
                            </button>
                        )}
                        <div className="ml-auto flex shrink-0 gap-1">
                            <Button size="sm" variant="outline" disabled={!lines.length || !online} onClick={holdCart} title="Tunda transaksi (F6)">
                                <PauseCircle /> <span className="hidden md:inline lg:hidden 2xl:inline">Tunda</span>
                            </Button>
                            <Button size="sm" variant="outline" disabled={!online} onClick={() => setHeldOpen(true)} title="Transaksi ditunda (F7)">
                                <ListOrdered /> <span className="hidden md:inline lg:hidden 2xl:inline">Antrian</span>
                            </Button>
                            {can.cash && (
                                <Button size="sm" variant="outline" disabled={!online} onClick={() => setCashOpen(true)}>
                                    <Wallet /> <span className="hidden md:inline lg:hidden 2xl:inline">Kas</span>
                                </Button>
                            )}
                            <Button size="sm" variant="outline" onClick={() => setHistOpen(true)} title="Riwayat & cetak ulang (F8)">
                                <History /> <span className="hidden md:inline lg:hidden 2xl:inline">Riwayat</span>
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                title="Buka layar pelanggan (monitor kedua)"
                                onClick={() =>
                                    desktop?.openCustomerDisplay
                                        ? desktop.openCustomerDisplay().then((r) => !r.ok && toast.error(r.error))
                                        : openCustomerDisplayWindow()
                                }
                            >
                                <MonitorSmartphone /> <span className="hidden md:inline lg:hidden 2xl:inline">Layar pelanggan</span>
                            </Button>
                        </div>
                    </div>

                    {categories.length > 0 && (
                        <div className="flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none]">
                            {[{ value: '', label: 'Semua' }, ...categories].map((c) => (
                                <button
                                    key={c.value}
                                    type="button"
                                    onClick={() => setCat(c.value)}
                                    className={cn(
                                        'shrink-0 rounded-full border px-3.5 py-1.5 text-sm transition-colors',
                                        cat === c.value ? 'border-primary bg-primary text-primary-foreground' : 'bg-card hover:bg-muted',
                                    )}
                                >
                                    {c.label}
                                </button>
                            ))}
                        </div>
                    )}

                    <div className="grid grid-cols-[repeat(auto-fill,minmax(128px,1fr))] gap-2 sm:grid-cols-[repeat(auto-fill,minmax(150px,1fr))] sm:gap-3">
                        {shownProducts.length === 0 && (
                            <p className="text-muted-foreground col-span-full py-10 text-center text-sm">
                                Belum ada produk cepat. Scan barcode atau ketik nama barang di atas.
                            </p>
                        )}
                        {shownProducts.map((p) => {
                            const out = p.track_stock && p.type !== 'service' && p.type !== 'bundle' && Number(p.stock_qty) <= 0;
                            return (
                                <button
                                    key={p.id}
                                    type="button"
                                    onClick={() => addQuick(p.id, p.sku)}
                                    className={cn(
                                        'bg-card hover:border-primary flex flex-col overflow-hidden rounded-2xl border text-left shadow-xs transition active:scale-[0.98]',
                                        out && 'opacity-50',
                                    )}
                                >
                                    <div className="bg-muted flex aspect-[4/3] items-center justify-center">
                                        {p.image_url ? (
                                            <img src={p.image_url} alt="" className="size-full object-cover" loading="lazy" />
                                        ) : (
                                            <ImageOff className="text-muted-foreground size-5" />
                                        )}
                                    </div>
                                    <div className="flex flex-1 flex-col p-2.5">
                                        <div className="line-clamp-2 min-h-[2.5em] text-sm leading-tight font-medium">{p.name}</div>
                                        <div className="mt-1.5 flex items-center justify-between text-xs">
                                            <span className="tabular text-primary text-sm font-semibold">{rupiah(p.selling_price)}</span>
                                            {p.track_stock && p.type === 'goods' && (
                                                <span className="text-muted-foreground">{fmtQty(p.stock_qty)}</span>
                                            )}
                                        </div>
                                    </div>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* kanan: keranjang (layar besar) */}
                <aside className="bg-card hidden flex-col rounded-2xl border shadow-sm lg:sticky lg:top-16 lg:flex lg:max-h-[calc(100svh-5rem)]">
                    {cartPanel}
                </aside>
            </div>

            {/* layar kecil: ringkasan tetap di bawah + keranjang sebagai bottom sheet */}
            <div className="bg-background/95 fixed inset-x-0 bottom-0 z-30 border-t p-3 shadow-[0_-4px_16px_rgba(0,0,0,0.06)] backdrop-blur lg:hidden">
                <div className="mx-auto flex max-w-3xl items-center gap-2">
                    <button
                        type="button"
                        onClick={() => setCartOpen(true)}
                        className="flex min-w-0 flex-1 items-center gap-3 rounded-xl border px-3 py-2 text-left"
                    >
                        <span className="bg-primary/10 text-primary relative flex size-10 shrink-0 items-center justify-center rounded-lg">
                            <ShoppingCart className="size-5" />
                            {lines.length > 0 && (
                                <span className="bg-primary text-primary-foreground absolute -top-1.5 -right-1.5 rounded-full px-1.5 text-[11px] font-semibold">
                                    {lines.length}
                                </span>
                            )}
                        </span>
                        <span className="min-w-0">
                            <span className="text-muted-foreground block text-xs">
                                {lines.length ? `${fmtQty(itemCount)} item · lihat keranjang` : 'Keranjang kosong'}
                            </span>
                            <span className="tabular block truncate text-lg font-bold">{quoting && !quote ? '…' : rupiah(total)}</span>
                        </span>
                    </button>
                    <Button size="lg" className="h-14 px-6 text-base" disabled={!lines.length || !quote || quoting} onClick={() => setPayOpen(true)}>
                        Bayar
                    </Button>
                </div>
            </div>
            <Sheet open={cartOpen} onOpenChange={setCartOpen}>
                <SheetContent side="bottom" className="flex h-[88svh] flex-col gap-0 rounded-t-2xl p-0 lg:hidden">
                    <SheetHeader className="border-b px-4 py-3">
                        <SheetTitle>Keranjang</SheetTitle>
                    </SheetHeader>
                    <div className="flex min-h-0 flex-1 flex-col">{cartPanel}</div>
                </SheetContent>
            </Sheet>

            <CustomerDialog
                open={custOpen}
                onClose={() => {
                    setCustOpen(false);
                    focusScan();
                }}
                onPick={(c) => {
                    setCustomer(c);
                    setPoints('');
                    setCustOpen(false);
                    focusScan();
                }}
            />
            {payOpen && quote && (
                <PaymentDialog
                    total={total}
                    qris={online && !!settings.qris}
                    methods={online ? payment_methods : payment_methods.filter((m) => m.type !== 'credit')}
                    customer={online ? customer : null}
                    onClose={() => {
                        setPayOpen(false);
                        focusScan();
                    }}
                    onPay={async (payments, key) => {
                        const cashPaid = payments.some((p) => payment_methods.find((m) => m.id === p.payment_method_id)?.type === 'cash');
                        const paid = payments.reduce((sum, p) => sum + p.amount, 0);
                        const finish = (res: Done) => {
                            localSales.current.add(res.number);
                            setPayOpen(false);
                            setDone(res);
                            resetCart();
                            sendDisplay({
                                type: 'paid',
                                total: Number(res.total),
                                paid,
                                change: Number(res.change),
                                number: res.number,
                                points_earned: res.points_earned,
                            });
                            // aplikasi desktop: buka laci untuk pembayaran tunai & cetak langsung ke printer
                            if (desktop && cashPaid) desktop.openDrawer('cash').then((r) => !r.ok && toast.error(r.error));
                        };
                        const saveOffline = async () => {
                            const sale: OfflineSale = {
                                offline_id: key,
                                offline_at: new Date().toISOString(),
                                pos_session_id: session.id,
                                total,
                                discount_amount: Number(discount || 0),
                                items: lines.map((l) => ({
                                    product_id: l.product_id,
                                    unit_id: l.unit_id,
                                    qty: l.qty,
                                    unit_price: quote?.lines.find((x) => x.product_id === l.product_id && !x.container_for_id)?.unit_price ?? '0',
                                    discount: l.discount || 0,
                                    no_swap: l.no_swap || undefined,
                                    serials: l.serials.length ? l.serials : undefined,
                                    name: l.name,
                                    unit: l.unit,
                                })),
                                payments,
                                change: Math.max(0, paid - total),
                            };
                            await enqueue(sale);
                            refreshQueue();
                            finish({
                                number: 'Offline',
                                total: String(total),
                                change: String(sale.change),
                                balance_due: '0',
                                print_url: '',
                                offline: sale,
                            });
                            if (settings.auto_print) printOffline(sale);
                        };
                        if (!online && offlineOk) return saveOffline();
                        try {
                            const res = await postJson<Done>('/pos/checkout', { ...payload(), payments }, { 'X-Idempotency-Key': key });
                            finish(res);
                            if (settings.auto_print) printReceipt(res.print_url).then((r) => !r.ok && toast.error(r.error));
                            router.reload({ only: ['session', 'quick_products'] });
                        } catch (e) {
                            // server tak terjangkau saat bayar → simpan di perangkat (hanya tanpa tempo/poin)
                            if (isNetworkError(e) && offlineOk && !customer) {
                                setOnline(false);
                                toast.warning('Server tidak terjangkau — transaksi disimpan offline dan dikirim otomatis.');
                                return saveOffline();
                            }
                            throw e;
                        }
                    }}
                />
            )}
            <Dialog
                open={!!done}
                onOpenChange={(v) => {
                    if (!v) {
                        setDone(null);
                        focusScan();
                    }
                }}
            >
                <DialogContent className="sm:max-w-sm">
                    <div className="flex flex-col items-center py-2 text-center">
                        <CheckCircle2 className="text-success size-14" />
                        <DialogTitle className="mt-3 text-lg">{done?.offline ? 'Transaksi disimpan offline' : 'Transaksi berhasil'}</DialogTitle>
                        <DialogDescription>
                            {done?.offline ? 'Dikirim otomatis ke server saat koneksi kembali.' : done?.number} · total {rupiah(done?.total)}
                        </DialogDescription>
                        {!!done?.points_earned && <div className="text-primary mt-1 text-sm">+{done.points_earned} poin member</div>}
                        {Number(done?.change) > 0 && (
                            <div className="mt-4">
                                <div className="text-muted-foreground text-sm">Kembalian</div>
                                <div className="tabular text-4xl font-bold">{rupiah(done?.change)}</div>
                            </div>
                        )}
                        {Number(done?.balance_due) > 0 && (
                            <div className="text-warning mt-3 text-sm">Sisa tagihan {rupiah(done?.balance_due)} dicatat sebagai piutang.</div>
                        )}
                    </div>
                    <DialogFooter className="gap-2 sm:justify-center">
                        <Button
                            variant="outline"
                            onClick={() =>
                                done?.offline
                                    ? printOffline(done.offline)
                                    : printReceipt(done!.print_url).then((r) =>
                                          r.ok ? desktop && toast.success('Struk dicetak.') : toast.error(r.error),
                                      )
                            }
                        >
                            <Printer /> Cetak struk
                        </Button>
                        <Button
                            autoFocus
                            onClick={() => {
                                setDone(null);
                                focusScan();
                            }}
                        >
                            Transaksi baru
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <CloseSessionDialog
                open={closeOpen}
                onClose={() => setCloseOpen(false)}
                session={session}
                blind={settings.blind_closing}
                queued={queued}
                online={online}
            />
            <HeldDialog open={heldOpen} onClose={() => (setHeldOpen(false), focusScan())} onRecall={recall} />
            <CashDialog open={cashOpen} onClose={() => (setCashOpen(false), focusScan())} onDone={() => router.reload({ only: ['session'] })} />
            <DeviceWatcher />
            <HistoryDialog open={histOpen} onClose={() => (setHistOpen(false), focusScan())} canReturn={can.return} onSync={() => sync(true)} />
        </AppLayout>
    );
}

function Row({ label, value, tone }: { label: string; value: string; tone?: string }) {
    return (
        <div className="flex justify-between py-0.5">
            <span className="text-muted-foreground">{label}</span>
            <span className={cn('tabular', tone)}>{value}</span>
        </div>
    );
}

function CustomerDialog({ open, onClose, onPick }: { open: boolean; onClose: () => void; onPick: (c: Customer) => void }) {
    const [q, setQ] = useState('');
    const [rows, setRows] = useState<Customer[]>([]);
    useEffect(() => {
        if (!open) return;
        const t = setTimeout(
            () =>
                getJson<Customer[]>(`/pos/customers?q=${encodeURIComponent(q)}`)
                    .then(setRows)
                    .catch(() => {}),
            150,
        );
        return () => clearTimeout(t);
    }, [q, open]);
    return (
        <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Pilih pelanggan</DialogTitle>
                    <DialogDescription>Harga otomatis mengikuti level harga pelanggan.</DialogDescription>
                </DialogHeader>
                <div className="relative">
                    <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                    <Input autoFocus className="pl-9" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Nama, telepon, atau kode…" />
                </div>
                <ul className="max-h-72 divide-y overflow-y-auto rounded-md border">
                    {rows.length === 0 && (
                        <li className="text-muted-foreground p-4 text-center text-sm">
                            Tidak ditemukan.{' '}
                            <Link href="/partners/customers?new=1" className="text-primary">
                                Tambah pelanggan
                            </Link>
                        </li>
                    )}
                    {rows.map((c) => (
                        <li key={c.id}>
                            <button type="button" className="hover:bg-accent w-full px-3 py-2 text-left text-sm" onClick={() => onPick(c)}>
                                <b>{c.name}</b>{' '}
                                <span className="text-muted-foreground">
                                    {c.phone} · {c.price_level ?? 'Harga default'}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            </DialogContent>
        </Dialog>
    );
}

function PaymentDialog({
    total,
    methods,
    customer,
    qris,
    onClose,
    onPay,
}: {
    total: number;
    qris?: boolean;
    methods: Method[];
    customer: Customer | null;
    onClose: () => void;
    onPay: (p: { payment_method_id: number; amount: number; reference?: string }[], key: string) => Promise<void>;
}) {
    const cash = methods.find((m) => m.type === 'cash');
    const [rows, setRows] = useState<{ method_id: number; amount: string; reference: string }[]>([
        { method_id: cash?.id ?? methods[0]?.id, amount: '', reference: '' },
    ]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const key = useMemo(() => uuid(), []);
    const paidNonCredit = rows.reduce((s, r) => s + (methods.find((m) => m.id === r.method_id)?.type === 'credit' ? 0 : Number(r.amount || 0)), 0);
    const credit = rows.reduce((s, r) => s + (methods.find((m) => m.id === r.method_id)?.type === 'credit' ? Number(r.amount || 0) : 0), 0);
    const change = Math.max(0, paidNonCredit - total);
    const short = Math.max(0, total - paidNonCredit - credit);
    const quick = [total, Math.ceil(total / 10000) * 10000, Math.ceil(total / 50000) * 50000, 100000]
        .filter((v, i, a) => v >= total && a.indexOf(v) === i)
        .slice(0, 4);

    const submit = async () => {
        setError('');
        setBusy(true);
        try {
            const payments: { payment_method_id: number; amount: number; reference?: string }[] = rows
                .filter((r) => Number(r.amount) > 0)
                .map((r) => ({ payment_method_id: r.method_id, amount: Number(r.amount), reference: r.reference || undefined }));
            if (short > 0 && customer) payments.push({ payment_method_id: methods.find((m) => m.type === 'credit')!.id, amount: short });
            await onPay(payments, key);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Pembayaran</DialogTitle>
                    <DialogDescription>
                        Total tagihan <b className="text-foreground tabular text-base">{rupiah(total)}</b>
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-3 [&>*]:min-w-0">
                    {rows.map((r, i) => {
                        const m = methods.find((x) => x.id === r.method_id);
                        const upd = (patch: Partial<typeof r>) => setRows(rows.map((x, j) => (j === i ? { ...x, ...patch } : x)));
                        return (
                            <div key={i} className="grid gap-2 rounded-lg border p-3">
                                <div className="flex flex-wrap gap-1">
                                    {methods
                                        .filter((x) => x.type !== 'credit')
                                        .map((x) => (
                                            <button
                                                key={x.id}
                                                type="button"
                                                onClick={() =>
                                                    upd({
                                                        method_id: x.id,
                                                        // non-tunai (QRIS/transfer/kartu) biasanya pas sejumlah sisa tagihan
                                                        amount:
                                                            r.amount ||
                                                            (x.type !== 'cash'
                                                                ? String(Math.max(0, total - (paidNonCredit - Number(r.amount || 0))))
                                                                : ''),
                                                    })
                                                }
                                                className={cn(
                                                    'rounded-md border px-3 py-1.5 text-sm',
                                                    r.method_id === x.id
                                                        ? 'border-primary bg-accent text-accent-foreground font-medium'
                                                        : 'hover:bg-muted',
                                                )}
                                            >
                                                {x.name}
                                            </button>
                                        ))}
                                    {rows.length > 1 && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="text-destructive ml-auto size-8"
                                            onClick={() => setRows(rows.filter((_, j) => j !== i))}
                                        >
                                            <Trash2 />
                                        </Button>
                                    )}
                                </div>
                                <MoneyInput value={r.amount} onChange={(v) => upd({ amount: v })} className="[&_input]:h-11 [&_input]:text-lg" />
                                {m?.type === 'cash' && i === 0 && (
                                    <div className="flex flex-wrap gap-1">
                                        {quick.map((v) => (
                                            <Button key={v} type="button" size="sm" variant="secondary" onClick={() => upd({ amount: String(v) })}>
                                                {v === total ? 'Uang pas' : rupiah(v)}
                                            </Button>
                                        ))}
                                    </div>
                                )}
                                {m?.type === 'qris' && qris && (
                                    <QrisBox amount={Number(r.amount || 0) || Math.max(0, total - (paidNonCredit - Number(r.amount || 0)))} />
                                )}
                                {m?.requires_reference && (
                                    <Input
                                        placeholder="No. referensi / approval code"
                                        value={r.reference}
                                        onChange={(e) => upd({ reference: e.target.value })}
                                    />
                                )}
                            </div>
                        );
                    })}
                    <Button
                        variant="outline"
                        size="sm"
                        type="button"
                        className="h-auto min-h-8 py-1.5 whitespace-normal"
                        onClick={() =>
                            setRows([
                                ...rows,
                                {
                                    method_id: methods.find((m) => m.type !== 'cash' && m.type !== 'credit')?.id ?? methods[0].id,
                                    amount: String(Math.max(0, total - paidNonCredit) || ''),
                                    reference: '',
                                },
                            ])
                        }
                    >
                        <Plus /> Bayar dengan metode lain (pembayaran campuran)
                    </Button>
                    <div className="bg-muted/50 rounded-lg p-3 text-sm">
                        <Row label="Dibayar" value={rupiah(paidNonCredit)} />
                        {change > 0 && (
                            <div className="flex justify-between text-base font-semibold">
                                <span>Kembalian</span>
                                <span className="tabular">{rupiah(change)}</span>
                            </div>
                        )}
                        {short > 0 &&
                            (customer ? (
                                <div className="text-warning flex justify-between font-medium">
                                    <span>Sisa jadi piutang {customer.name}</span>
                                    <span className="tabular">{rupiah(short)}</span>
                                </div>
                            ) : (
                                <div className="text-destructive">Kurang {rupiah(short)}. Pilih pelanggan bila ingin dicatat sebagai piutang.</div>
                            ))}
                    </div>
                    {error && <p className="text-destructive text-sm">{error}</p>}
                </div>
                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={onClose}>
                        Kembali
                    </Button>
                    <Button size="lg" disabled={busy || (short > 0 && !customer)} onClick={submit}>
                        {busy && <LoaderCircle className="animate-spin" />} Selesaikan transaksi
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function CloseSessionDialog({
    open,
    onClose,
    session,
    blind,
    queued,
    online,
}: {
    open: boolean;
    onClose: () => void;
    session: NonNullable<Props['session']>;
    blind: boolean;
    queued: number;
    online: boolean;
}) {
    const form = useForm({ counted_cash: '', note: '' });
    const diff = Number(form.data.counted_cash || 0) - Number(session.summary.expected_cash);
    return (
        <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Tutup kasir</DialogTitle>
                    <DialogDescription>Hitung semua uang tunai di laci lalu masukkan jumlahnya.</DialogDescription>
                </DialogHeader>
                <div className="bg-muted/50 rounded-lg p-3 text-sm">
                    <Row label="Transaksi" value={String(session.summary.transactions)} />
                    <Row label="Omzet" value={rupiah(session.summary.omzet)} />
                    {Object.entries(session.summary.by_method).map(([k, v]) => (
                        <Row key={k} label={`• ${k}`} value={rupiah(v)} />
                    ))}
                    <Row label="Modal awal" value={rupiah(session.opening_cash)} />
                    {Number(session.summary.cash_in) > 0 && <Row label="Kas masuk" value={`+${rupiah(session.summary.cash_in)}`} />}
                    {Number(session.summary.cash_out) > 0 && <Row label="Kas keluar" value={`−${rupiah(session.summary.cash_out)}`} />}
                    {!blind && (
                        <div className="mt-1 flex justify-between border-t pt-1 font-semibold">
                            <span>Uang tunai seharusnya</span>
                            <span className="tabular">{rupiah(session.summary.expected_cash)}</span>
                        </div>
                    )}
                </div>
                {(queued > 0 || !online) && (
                    <p className="bg-warning/10 text-warning rounded-md px-3 py-2 text-sm">
                        {queued > 0
                            ? `${queued} transaksi offline belum terkirim. Tunggu koneksi kembali & kirim dulu agar hitungan kas tepat.`
                            : 'Kasir sedang offline. Tutup kasir setelah koneksi kembali.'}
                    </p>
                )}
                <Field label="Uang tunai di laci (hasil hitung)" required error={form.errors.counted_cash}>
                    <MoneyInput value={form.data.counted_cash} onChange={(v) => form.setData('counted_cash', v)} />
                </Field>
                {!blind && form.data.counted_cash !== '' && diff !== 0 && (
                    <p className={cn('text-sm font-medium', diff < 0 ? 'text-destructive' : 'text-warning')}>
                        {diff < 0 ? 'Kurang' : 'Lebih'} {rupiah(Math.abs(diff))} — akan dicatat sebagai selisih kas.
                    </p>
                )}
                <Field label="Catatan">
                    <Textarea value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                </Field>
                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        disabled={form.processing || form.data.counted_cash === '' || queued > 0 || !online}
                        onClick={() => form.post(`/pos/sessions/${session.id}/close`)}
                    >
                        Tutup kasir
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
