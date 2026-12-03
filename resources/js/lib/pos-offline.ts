/**
 * Mode semi-offline kasir (setara Bee POS): katalog produk & harga disimpan di perangkat (IndexedDB),
 * sehingga saat internet putus kasir tetap bisa scan, menghitung total, dan menerima pembayaran.
 * Transaksi offline disimpan di antrian perangkat dan dikirim otomatis ke server saat online
 * (POST /pos/offline-sync, idempoten lewat offline_id — aman dikirim ulang).
 */
import { HttpError, postJson } from '@/lib/http';

export interface CatalogUnit {
    unit_id: number;
    code: string;
    conversion: string;
    barcode: string | null;
    price: string;
}
export interface CatalogProduct {
    id: number;
    sku: string;
    name: string;
    base_unit_id: number;
    tax_rate: string;
    use_serial: boolean;
    stock: string;
    units: CatalogUnit[];
}
export interface Catalog {
    version: string;
    price_includes_tax: boolean;
    rounding: number;
    products: CatalogProduct[];
}
export interface OfflineSale {
    offline_id: string;
    offline_at: string;
    pos_session_id: number;
    total: number;
    discount_amount: number;
    items: {
        product_id: number;
        unit_id: number;
        qty: number;
        unit_price: string;
        discount: number;
        serials?: string[];
        no_swap?: boolean;
        name: string;
        unit: string;
    }[];
    payments: { payment_method_id: number; amount: number; reference?: string }[];
    change: number;
    error?: string;
    number?: string;
}

// ── IndexedDB mini ──
const DB = 'mart-pos';
function db(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(DB, 1);
        req.onupgradeneeded = () => {
            req.result.createObjectStore('kv');
            req.result.createObjectStore('queue', { keyPath: 'offline_id' });
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}
async function tx<T>(store: string, mode: IDBTransactionMode, fn: (s: IDBObjectStore) => IDBRequest<T>): Promise<T> {
    const d = await db();
    return new Promise((resolve, reject) => {
        const r = fn(d.transaction(store, mode).objectStore(store));
        r.onsuccess = () => resolve(r.result);
        r.onerror = () => reject(r.error);
    });
}

export const saveCatalog = (c: Catalog) => tx('kv', 'readwrite', (s) => s.put(c, 'catalog'));
export const loadCatalog = () => tx<Catalog | undefined>('kv', 'readonly', (s) => s.get('catalog'));
export const enqueue = (sale: OfflineSale) => tx('queue', 'readwrite', (s) => s.put(sale));
export const pendingSales = () => tx<OfflineSale[]>('queue', 'readonly', (s) => s.getAll());
const removeSale = (id: string) => tx('queue', 'readwrite', (s) => s.delete(id));

/** Error jaringan (server tidak terjangkau) — bukan penolakan dari server. */
export function isNetworkError(e: unknown): boolean {
    return e instanceof TypeError || (e instanceof HttpError && (e.status === 0 || e.status >= 502));
}

// ── Pencarian katalog lokal (bentuk sama dengan /products/lookup) ──
export function searchCatalog(cat: Catalog, q: string) {
    const code = q.trim();
    const lower = code.toLowerCase();
    const toHit = (p: CatalogProduct, matched?: CatalogUnit) => {
        const base = p.units.find((u) => u.unit_id === p.base_unit_id) ?? p.units[0];
        return {
            id: p.id,
            sku: p.sku,
            name: p.name,
            unit: base?.code ?? '',
            base_unit_id: p.base_unit_id,
            selling_price: base?.price ?? '0',
            exact: !!matched || p.sku === code,
            available: p.stock,
            use_serial: p.use_serial,
            matched_unit: matched ? { unit_id: matched.unit_id, conversion: matched.conversion } : null,
            units: p.units.map((u) => ({ unit_id: u.unit_id, code: u.code, conversion: u.conversion, barcode: u.barcode })),
        };
    };
    for (const p of cat.products) {
        const u = p.units.find((x) => x.barcode && x.barcode === code);
        if (u) return [toHit(p, u)];
        if (p.sku === code) return [toHit(p)];
    }
    if (lower.length < 2) return [];
    return cat.products
        .filter((p) => p.name.toLowerCase().includes(lower) || p.sku.toLowerCase().startsWith(lower))
        .slice(0, 20)
        .map((p) => toHit(p));
}

// ── Hitung total secara lokal (tanpa promo; harga level umum) ──
export function localQuote(cat: Catalog, lines: { product_id: number; unit_id: number; qty: number; discount: number }[], discountAmount: number) {
    const out = lines.map((l) => {
        const p = cat.products.find((x) => x.id === l.product_id);
        const u = p?.units.find((x) => x.unit_id === l.unit_id) ?? p?.units[0];
        const price = Number(u?.price ?? 0);
        const gross = Math.round(l.qty * price * 100) / 100;
        const subtotal = Math.max(0, gross - (l.discount || 0));
        return {
            product_id: l.product_id,
            unit_price: String(price),
            list_price: String(price),
            discount: String(l.discount || 0),
            promo_discount: '0',
            promotion_name: null,
            subtotal: String(subtotal),
            tax_amount: '0',
            rate: Number(p?.tax_rate ?? 0),
            gross,
        };
    });
    const sum = out.reduce((s, l) => s + Number(l.subtotal), 0);
    const disc = Math.min(discountAmount || 0, sum);
    let net = 0;
    let tax = 0;
    out.forEach((l) => {
        const after = Number(l.subtotal) - (sum ? (disc * Number(l.subtotal)) / sum : 0);
        const t = l.rate > 0 ? (cat.price_includes_tax ? after - (after * 100) / (100 + l.rate) : (after * l.rate) / 100) : 0;
        l.tax_amount = String(Math.round(t * 100) / 100);
        net += cat.price_includes_tax ? after - t : after;
        tax += t;
    });
    const raw = Math.round((net + tax) * 100) / 100;
    const total = cat.rounding > 0 ? Math.round(raw / cat.rounding) * cat.rounding : raw;
    return {
        lines: out.map((l) => ({
            product_id: l.product_id,
            unit_price: l.unit_price,
            list_price: l.list_price,
            discount: l.discount,
            promo_discount: l.promo_discount,
            promotion_name: l.promotion_name,
            subtotal: l.subtotal,
            tax_amount: l.tax_amount,
        })),
        gross_amount: String(out.reduce((s, l) => s + l.gross, 0)),
        line_discount: String(lines.reduce((s, l) => s + (l.discount || 0), 0)),
        discount_amount: String(disc),
        net_amount: String(Math.round(net * 100) / 100),
        tax_amount: String(Math.round(tax * 100) / 100),
        rounding: String(Math.round((total - raw) * 100) / 100),
        total: String(total),
        offline: true,
    };
}

/**
 * Kirim antrian ke server. Berhenti saat jaringan masih putus; transaksi yang ditolak server
 * (mis. data tidak valid) ditandai error agar bisa diperiksa, bukan dibuang.
 */
export async function syncQueue(): Promise<{ sent: number; failed: number; offline: boolean }> {
    const rows = await pendingSales();
    let sent = 0;
    let failed = 0;
    for (const s of rows) {
        try {
            const body = {
                offline_id: s.offline_id,
                offline_at: s.offline_at,
                pos_session_id: s.pos_session_id,
                total: s.total,
                discount_amount: s.discount_amount,
                payments: s.payments,
                items: s.items.map((i) => ({
                    product_id: i.product_id,
                    unit_id: i.unit_id,
                    qty: i.qty,
                    unit_price: i.unit_price,
                    discount: i.discount,
                    serials: i.serials,
                })),
            };
            await postJson('/pos/offline-sync', body, { 'X-Idempotency-Key': `offline-${s.offline_id}` });
            await removeSale(s.offline_id);
            sent++;
        } catch (e) {
            if (isNetworkError(e)) return { sent, failed, offline: true };
            await enqueue({ ...s, error: (e as Error).message });
            failed++;
        }
    }
    return { sent, failed, offline: false };
}

export async function discardSale(id: string) {
    await removeSale(id);
}

// ── Layar pelanggan: kanal siaran antar-jendela di perangkat yang sama ──
export type DisplayMessage =
    | {
          type: 'cart';
          lines: { name: string; qty: number; unit: string; subtotal: number }[];
          discount: number;
          tax: number;
          total: number;
          customer: string | null;
          points?: number;
      }
    | { type: 'paid'; total: number; paid: number; change: number; number: string; points_earned?: number }
    | { type: 'qris'; svg: string; amount: number; merchant: string }
    | { type: 'idle' };

let channel: BroadcastChannel | null = null;
export function displayChannel(): BroadcastChannel | null {
    if (typeof BroadcastChannel === 'undefined') return null;
    channel ??= new BroadcastChannel('mart-pos-display');
    return channel;
}
export function sendDisplay(m: DisplayMessage) {
    displayChannel()?.postMessage(m);
}

// ── Struk offline (dicetak dari perangkat karena server belum bisa dihubungi) ──
export function offlineReceiptHtml(s: OfflineSale, store: string, cashier: string, methods: { id: number; name: string }[]): string {
    const f = (v: number) => new Intl.NumberFormat('id-ID').format(Math.round(v));
    const esc = (v: string) => v.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]!);
    const rows = s.items
        .map(
            (i) =>
                `<tr><td colspan="2">${esc(i.name)}</td></tr><tr><td>&nbsp;${i.qty} ${esc(i.unit)} x ${f(Number(i.unit_price))}</td><td class="r">${f(i.qty * Number(i.unit_price) - i.discount)}</td></tr>`,
        )
        .join('');
    const pays = s.payments
        .map((p) => `<tr><td>${esc(methods.find((m) => m.id === p.payment_method_id)?.name ?? 'Bayar')}</td><td class="r">${f(p.amount)}</td></tr>`)
        .join('');
    return `<!doctype html><html><head><meta charset="utf-8"><title>Struk offline</title><style>@page{margin:0}body{font-family:'Courier New',monospace;font-size:11px;margin:0;color:#000}.w{width:72mm;padding:3mm 2mm;margin:0 auto}.c{text-align:center}.r{text-align:right}table{width:100%;border-collapse:collapse}hr{border:0;border-top:1px dashed #000}</style></head><body><div class="w"><div class="c"><b>${esc(store)}</b></div><hr><table><tr><td>Tgl</td><td class="r">${new Date(s.offline_at).toLocaleString('id-ID')}</td></tr><tr><td>Kasir</td><td class="r">${esc(cashier)}</td></tr><tr><td>Ref</td><td class="r">OFF-${s.offline_id.slice(0, 8).toUpperCase()}</td></tr></table><hr><table>${rows}</table><hr><table>${s.discount_amount ? `<tr><td>Diskon</td><td class="r">-${f(s.discount_amount)}</td></tr>` : ''}<tr><td><b>TOTAL</b></td><td class="r"><b>${f(s.total)}</b></td></tr>${pays}${s.change ? `<tr><td>Kembali</td><td class="r">${f(s.change)}</td></tr>` : ''}</table><hr><div class="c">Transaksi offline — nomor faktur diberikan setelah tersinkron.</div><div class="c">Terima kasih</div></div><script>window.addEventListener('load',()=>{if(!window.martDesktop)setTimeout(()=>window.print(),200)})</script></body></html>`;
}
