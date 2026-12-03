<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Sales\LoyaltyService;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Http\Controllers\QrisController;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\PosSession;
use App\Models\PosTerminal;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PosController extends Controller
{
    public function __construct(private PosSessionService $sessions, private SaleService $sales) {}

    public function index(Request $request): Response
    {
        Gate::authorize('sale.pos');
        $session = PosSession::with(['warehouse:id,name', 'cashAccount:id,name', 'terminal:id,code,name'])->where('user_id', $request->user()->id)->where('status', 'open')->first();
        $business = CurrentBusiness::get();

        return Inertia::render('sales/pos', [
            'session' => $session ? array_merge($session->only(['id', 'number', 'opened_at', 'opening_cash', 'warehouse_id']), [
                'warehouse' => $session->warehouse?->name, 'cash_account' => $session->cashAccount?->name, 'summary' => $this->sessions->summary($session),
                'terminal' => $session->terminal ? "{$session->terminal->code} · {$session->terminal->name}" : null,
            ]) : null,
            'warehouses' => Warehouse::where('is_active', true)->where('is_transit', false)->orderByDesc('is_default')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            'cash_accounts' => CashAccount::where('is_active', true)->where('type', 'cash')->get(['id', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name]),
            'terminals' => PosTerminal::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'warehouse_id', 'cash_account_id'])
                ->map(fn ($t) => ['value' => (string) $t->id, 'label' => "{$t->code} · {$t->name}", 'warehouse_id' => (string) $t->warehouse_id, 'cash_account_id' => (string) $t->cash_account_id,
                    'busy' => PosSession::where('pos_terminal_id', $t->id)->where('status', 'open')->exists()]),
            'payment_methods' => PaymentMethod::where('is_active', true)->orderBy('id')->get(['id', 'code', 'name', 'type', 'requires_reference']),
            'quick_products' => $session ? Product::where('is_active', true)->where('show_in_pos', true)->where('has_variants', false)->where('is_sellable', true)
                ->orderBy('name')->limit(120)->get(['id', 'sku', 'name', 'selling_price', 'image_path', 'stock_qty', 'type', 'track_stock', 'category_id'])
                ->map(fn ($p) => array_merge($p->only(['id', 'sku', 'name', 'selling_price', 'stock_qty', 'type', 'track_stock', 'category_id']), ['image_url' => $p->image_path ? Storage::url($p->image_path) : null])) : [],
            // kategori untuk filter cepat produk di layar kasir
            'categories' => $session ? ProductCategory::whereIn('id', Product::where('is_active', true)->where('show_in_pos', true)->whereNotNull('category_id')->select('category_id'))
                ->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]) : [],
            'settings' => [
                'default_opening_cash' => $business->setting('pos_default_opening_cash', 0),
                'blind_closing' => (bool) $business->setting('pos_blind_closing', false),
                'merge_same_item' => (bool) $business->setting('pos_merge_same_item', true),
                'auto_print' => (bool) $business->setting('pos_auto_print', true),
                'receipt_paper' => $business->setting('receipt_paper', '80mm'),
                'loyalty' => LoyaltyService::config(),
                'offline_enabled' => (bool) $business->setting('pos_offline_enabled', true),
                'qris' => QrisController::info() ? ['merchant' => QrisController::info()['merchant']] : null,
            ],
            'can' => ['discount' => $request->user()->can('sale.discount'), 'price' => $request->user()->can('product.update_price'),
                'cash' => $request->user()->can('sale.pos_cash'), 'return' => $request->user()->can('sale.return')],
        ]);
    }

    public function open(Request $request): RedirectResponse
    {
        Gate::authorize('sale.pos');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'cash_account_id' => ['required', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'pos_terminal_id' => ['nullable', Rule::exists('pos_terminals', 'id')->where('business_id', $bid)->where('is_active', true)],
        ]);
        if (! empty($data['pos_terminal_id'])) {
            // terminal menentukan gudang & laci kas
            $t = PosTerminal::find($data['pos_terminal_id']);
            [$data['warehouse_id'], $data['cash_account_id']] = [$t->warehouse_id, $t->cash_account_id];
        }
        $this->sessions->open((int) $data['warehouse_id'], (int) $data['cash_account_id'], (string) $data['opening_cash'], isset($t) ? $t->id : null);

        return back()->with('success', 'Kasir dibuka. Selamat bertugas!');
    }

    public function close(Request $request, PosSession $session): RedirectResponse
    {
        abort_unless($request->user()->canAny(['sale.pos', 'sale.pos_monitor', 'finance.view']), 403);
        $data = $request->validate(['counted_cash' => ['required', 'numeric', 'min:0'], 'note' => ['nullable', 'string', 'max:255']]);
        $s = $this->sessions->close($session, (string) $data['counted_cash'], $data['note'] ?? null);
        if ($request->boolean('stay')) {
            return back()->with('success', "Sesi {$s->number} diakhiri; terminal bisa dipakai lagi.");
        }

        return redirect()->route('pos.sessions.show', $s)->with('success', 'Kasir ditutup.');
    }

    /** Monitor & rekap sesi kasir (seperti Beecloud): tab sesi aktif / riwayat, filter terminal & tanggal, total, ekspor. */
    public function sessions(Request $request): Response
    {
        Gate::authorize('sale.view');
        $all = $request->user()->can('finance.view') || $request->user()->can('sale.pos_monitor');
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $f = [
            'tab' => $request->query('tab') === 'active' ? 'active' : 'history',
            'terminal' => (string) $request->query('terminal', ''),
            'from' => $date($request->query('from')) ?? now()->subDays(30)->toDateString(),
            'to' => $date($request->query('to')) ?? now()->toDateString(),
            'q' => trim((string) $request->query('q', '')),
        ];
        $base = PosSession::query()
            ->when(! $all, fn ($q) => $q->where('user_id', $request->user()->id))
            ->when($f['tab'] === 'active', fn ($q) => $q->where('status', 'open'), fn ($q) => $q->whereBetween('opened_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59']))
            ->when($f['terminal'] !== '', fn ($q) => $f['terminal'] === 'none' ? $q->whereNull('pos_terminal_id') : $q->where('pos_terminal_id', (int) $f['terminal']))
            ->when($f['q'] !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$f['q']}%")->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$f['q']}%"))));

        $ids = (clone $base)->select('pos_sessions.id');
        $sales = Sale::whereIn('pos_session_id', $ids)->where('status', 'posted')->selectRaw('COUNT(*) as c, COALESCE(SUM(total), 0) as s')->first();
        $totals = [
            'sessions' => (clone $base)->count(),
            'trx' => (int) $sales->c,
            'omzet' => (string) $sales->s,
            'received' => (string) SalePayment::where('is_void', false)->whereHas('sale', fn ($q) => $q->whereIn('pos_session_id', $ids))->sum('amount'),
            'difference' => (string) (clone $base)->sum('difference'),
        ];

        $rows = (clone $base)->with(['user:id,name', 'warehouse:id,name', 'terminal:id,code,name,branch_id', 'terminal.branch:id,name'])
            ->select('pos_sessions.*')->addSelect([
                'omzet' => Sale::selectRaw('COALESCE(SUM(total), 0)')->whereColumn('pos_session_id', 'pos_sessions.id')->where('status', 'posted'),
                'trx' => Sale::selectRaw('COUNT(*)')->whereColumn('pos_session_id', 'pos_sessions.id')->where('status', 'posted'),
                'received' => SalePayment::selectRaw('COALESCE(SUM(sale_payments.amount), 0)')->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
                    ->whereColumn('sales.pos_session_id', 'pos_sessions.id')->where('sale_payments.is_void', false),
            ])
            ->orderByDesc('opened_at')->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (PosSession $s) => array_merge($s->only(['id', 'number', 'shift', 'opened_at', 'closed_at', 'opening_cash', 'expected_cash', 'counted_cash', 'difference', 'status']), [
                'user' => $s->user?->name, 'warehouse' => $s->warehouse?->name,
                'terminal' => $s->terminal ? "{$s->terminal->code} · {$s->terminal->name}" : null,
                'branch' => $s->terminal?->branch?->name ?? $s->warehouse?->name,
                'omzet' => (string) $s->omzet, 'count' => (int) $s->trx, 'received' => (string) $s->received,
                // sesi berjalan: uang tunai yang seharusnya ada di laci saat ini
                'live_cash' => $s->status === 'open' ? $this->sessions->expectedCash($s) : null,
            ]));

        return Inertia::render('sales/pos-sessions', [
            'sessions' => $rows, 'filters' => $f, 'totals' => $totals,
            'terminals' => PosTerminal::orderBy('code')->get(['id', 'code', 'name'])->map(fn ($t) => ['value' => (string) $t->id, 'label' => "{$t->code} · {$t->name}"]),
            'can' => ['monitor' => $all, 'export' => $request->user()->can('report.export') && $request->user()->can('report.view')],
        ]);
    }

    /** Status terminal kasir: sedang dipakai siapa, sejak kapan, terakhir download/upload — dan tombol Akhiri. */
    public function terminals(Request $request): Response
    {
        abort_unless($request->user()->canAny(['sale.pos_monitor', 'finance.view']), 403);
        $open = PosSession::with('user:id,name')->where('status', 'open')->whereNotNull('pos_terminal_id')->get()->keyBy('pos_terminal_id');
        $rows = PosTerminal::with(['branch:id,name', 'warehouse:id,name', 'cashAccount:id,name'])->orderBy('code')->get()
            ->map(function (PosTerminal $t) use ($open) {
                $s = $open[$t->id] ?? null;

                return ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'branch' => $t->branch?->name, 'warehouse' => $t->warehouse?->name, 'cash_account' => $t->cashAccount?->name,
                    'is_active' => $t->is_active, 'last_download_at' => $t->last_download_at, 'last_upload_at' => $t->last_upload_at,
                    'session' => $s ? ['id' => $s->id, 'number' => $s->number, 'shift' => $s->shift, 'user' => $s->user?->name, 'opened_at' => $s->opened_at,
                        'expected_cash' => $this->sessions->expectedCash($s)] : null];
            });
        // sesi terbuka tanpa terminal (kasir lama / tanpa terminal) tetap ditampilkan agar bisa diakhiri
        $loose = PosSession::with('user:id,name', 'warehouse:id,name')->where('status', 'open')->whereNull('pos_terminal_id')->get()
            ->map(fn ($s) => ['id' => $s->id, 'number' => $s->number, 'shift' => $s->shift, 'user' => $s->user?->name, 'warehouse' => $s->warehouse?->name, 'opened_at' => $s->opened_at,
                'expected_cash' => $this->sessions->expectedCash($s)]);

        return Inertia::render('sales/pos-terminals', ['terminals' => $rows, 'loose' => $loose]);
    }

    public function showSession(Request $request, PosSession $session): Response
    {
        Gate::authorize('sale.view');
        abort_unless($session->user_id === $request->user()->id || $request->user()->can('finance.view') || $request->user()->can('sale.pos_monitor'), 403);
        $session->load(['user:id,name', 'warehouse:id,name', 'cashAccount:id,name']);

        return Inertia::render('sales/pos-session', [
            'session' => array_merge($session->toArray(), ['summary' => $this->sessions->summary($session)]),
            'sales' => $session->sales()->with('customer:id,name')->latest('id')->limit(200)->get(['id', 'number', 'date', 'total', 'status', 'payment_status', 'customer_id']),
        ]);
    }

    /** Pratinjau total, PPN, promo (tanpa menyimpan). */
    public function quote(Request $request): JsonResponse
    {
        Gate::authorize(Gate::allows('sale.pos') ? 'sale.pos' : 'sale.create');
        $calc = $this->sales->quote($this->validated($request, quote: true));

        return response()->json([
            'lines' => array_map(fn ($l) => collect($l)->only(['product_id', 'name', 'unit_id', 'qty', 'unit_price', 'list_price', 'discount', 'promo_discount', 'promotion_name', 'subtotal', 'tax_amount', 'container_for_id', 'container_name', 'swap'])->all(), $calc['lines']),
            'gross_amount' => $calc['gross_amount'], 'line_discount' => $calc['line_discount'], 'discount_amount' => $calc['discount_amount'], 'net_amount' => $calc['net_amount'],
            'tax_amount' => $calc['tax_amount'], 'rounding' => $calc['rounding'], 'total' => $calc['total'],
        ]);
    }

    /**
     * Katalog untuk mode offline kasir: produk yang bisa dijual + satuan, barcode, dan harga umum per satuan
     * (level harga default, qty 1). Disimpan di perangkat kasir dan dipakai saat internet putus.
     */
    public function catalog(Request $request): JsonResponse
    {
        Gate::authorize('sale.pos');
        $this->touchTerminal($request, 'last_download_at');
        $business = CurrentBusiness::get();
        $level = PriceLevel::where('is_default', true)->value('id');
        $products = Product::where('is_active', true)->where('is_sellable', true)->where('has_variants', false)
            ->get(['id', 'sku', 'name', 'variant_name', 'selling_price', 'base_unit_id', 'sales_tax_rate', 'type', 'track_stock', 'use_serial', 'stock_qty']);
        $units = DB::table('product_units as pu')->join('units as u', 'u.id', '=', 'pu.unit_id')->whereIn('pu.product_id', $products->pluck('id'))
            ->get(['pu.id', 'pu.product_id', 'pu.unit_id', 'pu.conversion', 'pu.barcode', 'pu.selling_price', 'pu.is_base', 'u.code'])->groupBy('product_id');
        $levelPrices = $level ? DB::table('product_prices')->where('price_level_id', $level)->where('min_qty', '<=', 1)->orderBy('min_qty')
            ->get(['product_unit_id', 'price', 'discount'])->keyBy('product_unit_id') : collect();
        $baseCodes = DB::table('units')->whereIn('id', $products->pluck('base_unit_id')->unique())->pluck('code', 'id');

        $rows = $products->map(function (Product $p) use ($units, $levelPrices, $baseCodes) {
            $list = ($units[$p->id] ?? collect())->map(function ($u) use ($p, $levelPrices) {
                $lp = $levelPrices[$u->id] ?? null;
                $price = $lp ? Dec::sub($lp->price, $lp->discount, 2)
                    : ((int) $u->unit_id === (int) $p->base_unit_id || $u->is_base ? Dec::round($p->selling_price, 2)
                        : (Dec::isPositive((string) $u->selling_price) ? Dec::round($u->selling_price, 2) : Dec::mul($p->selling_price, $u->conversion, 2)));

                return ['unit_id' => (int) $u->unit_id, 'code' => $u->code, 'conversion' => (string) $u->conversion, 'barcode' => $u->barcode, 'price' => $price];
            })->values();
            if (! $list->contains('unit_id', (int) $p->base_unit_id)) {
                $list->prepend(['unit_id' => (int) $p->base_unit_id, 'code' => $baseCodes[$p->base_unit_id] ?? '', 'conversion' => '1', 'barcode' => null, 'price' => Dec::round($p->selling_price, 2)]);
            }

            return ['id' => $p->id, 'sku' => $p->sku, 'name' => trim("{$p->name} {$p->variant_name}"), 'base_unit_id' => (int) $p->base_unit_id,
                'tax_rate' => (string) $p->sales_tax_rate, 'use_serial' => (bool) $p->use_serial, 'stock' => (string) $p->stock_qty, 'units' => $list->all()];
        });

        return response()->json([
            'version' => now()->toIso8601String(),
            'price_includes_tax' => (bool) $business->setting('price_includes_tax', false),
            'rounding' => $business->setting('rounding_enabled', false) ? (int) $business->setting('rounding_unit', 100) : 0,
            'products' => $rows->values(),
        ]);
    }

    /**
     * Sinkron transaksi yang dibuat saat kasir offline. Idempoten lewat offline_id: dikirim ulang → faktur yang sama.
     * Harga mengikuti yang sudah dibayar di kasir; stok boleh minus karena barang sudah keluar secara fisik.
     */
    public function offlineSync(Request $request): JsonResponse
    {
        Gate::authorize('sale.pos');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'offline_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'offline_at' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(10)->toIso8601String(), 'after:'.now()->subDays(14)->toIso8601String()],
            'pos_session_id' => ['required', 'integer'],
            'total' => ['required', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.unit_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.no_swap' => ['nullable', 'boolean'],
            'items.*.serials' => ['nullable', 'array', 'max:10000'], 'items.*.serials.*' => ['nullable', 'string', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('business_id', $bid)->whereNot('type', 'credit')],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
        ], ['offline_at.after' => 'Transaksi offline lebih dari 14 hari tidak bisa disinkronkan otomatis.']);
        $existing = Sale::where('offline_id', $data['offline_id'])->first();
        if ($existing) {
            return response()->json($this->saleResult($existing) + ['duplicate' => true]);
        }
        $session = PosSession::whereKey($data['pos_session_id'])->where('user_id', $request->user()->id)->firstOrFail();
        $this->touchTerminal($request, 'last_upload_at', $session);
        $sale = InventoryLedger::allowNegativeDuring(fn () => $this->sales->create([
            'source' => 'pos', 'pos_session_id' => $session->id, 'warehouse_id' => $session->warehouse_id, 'date' => $data['offline_at'],
            'items' => $data['items'], 'payments' => $data['payments'], 'discount_amount' => $data['discount_amount'] ?? 0, '_offline' => true, '_offline_id' => $data['offline_id'],
            'notes' => 'Transaksi offline kasir',
        ]));
        if (Dec::cmp($sale->total, $data['total']) !== 0) {
            // hitungan server berbeda dari kasir offline (mis. PPN/pembulatan) — dicatat untuk diperiksa
            AuditLogger::log('updated', $sale, "Total transaksi offline {$sale->number} berbeda: kasir Rp".number_format((float) $data['total'], 0, ',', '.').', server Rp'.number_format((float) $sale->total, 0, ',', '.'));
        }

        return response()->json($this->saleResult($sale));
    }

    /** Layar pelanggan (monitor kedua): menampilkan keranjang & total dari kasir di perangkat yang sama. */
    public function display(Request $request): Response
    {
        Gate::authorize('sale.pos');

        $b = CurrentBusiness::get();

        return Inertia::render('sales/customer-display', ['business' => $b->only(['name']), 'logo' => $b->logo_path ? Storage::disk('public')->url($b->logo_path) : null]);
    }

    /** Catat kapan terminal kasir terakhir mengunduh katalog / mengirim transaksi (kolom Status terminal). */
    private function touchTerminal(Request $request, string $column, ?PosSession $session = null): void
    {
        $session ??= PosSession::where('user_id', $request->user()->id)->where('status', 'open')->first();
        if ($session?->pos_terminal_id) {
            PosTerminal::whereKey($session->pos_terminal_id)->update([$column => now()]);
        }
    }

    private function saleResult(Sale $sale): array
    {
        return ['id' => $sale->id, 'number' => $sale->number, 'total' => $sale->total, 'paid' => $sale->paid_amount, 'change' => $sale->change_amount, 'balance_due' => $sale->balance_due,
            'points_earned' => $sale->points_earned, 'print_url' => route('sales.print', ['sale' => $sale->id, 'paper' => CurrentBusiness::get()->setting('receipt_paper', '80mm')])];
    }

    /** Laci kas dibuka manual dari aplikasi desktop (tanpa transaksi) — dicatat untuk pengawasan. */
    public function drawerOpened(Request $request): JsonResponse
    {
        Gate::authorize('sale.pos');
        $session = PosSession::where('user_id', $request->user()->id)->where('status', 'open')->first();
        AuditLogger::log('drawer_opened', $session, 'Laci kas dibuka manual'.($session ? " (sesi {$session->number})" : ''), null, ['device' => mb_substr((string) $request->userAgent(), -40)]);

        return response()->json(['ok' => true]);
    }

    public function checkout(Request $request): JsonResponse
    {
        Gate::authorize('sale.pos');
        $data = $this->validated($request);
        $session = PosSession::where('user_id', $request->user()->id)->where('status', 'open')->first();
        $sale = $this->sales->create($data + ['source' => 'pos', 'pos_session_id' => $session?->id, 'warehouse_id' => $session?->warehouse_id ?? $data['warehouse_id'] ?? 0]);
        $this->touchTerminal($request, 'last_upload_at', $session);

        return response()->json($this->saleResult($sale));
    }

    public function customers(Request $request): JsonResponse
    {
        Gate::authorize(Gate::allows('sale.pos') ? 'sale.pos' : 'sale.create');
        $q = trim((string) $request->query('q'));

        return response()->json(Customer::where('is_active', true)->when($q, fn ($w) => $w->where(fn ($s) => $s->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")->orWhere('code', $q)))
            ->with('priceLevel:id,name')->orderBy('name')->limit(15)->get(['id', 'code', 'name', 'phone', 'price_level_id', 'credit_limit', 'term_days', 'points'])
            ->map(fn ($c) => array_merge($c->only(['id', 'code', 'name', 'phone', 'credit_limit', 'points']), ['price_level' => $c->priceLevel?->name])));
    }

    private function validated(Request $request, bool $quote = false): array
    {
        $bid = CurrentBusiness::id();

        return $request->validate([
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('business_id', $bid)],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.no_swap' => ['nullable', 'boolean'],
            'items.*.serials' => ['nullable', 'array', 'max:10000'], 'items.*.serials.*' => ['nullable', 'string', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'payments' => [$quote ? 'nullable' : 'required', 'array'],
            'payments.*.payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('business_id', $bid)->where('is_active', true)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
            'salesman_id' => ['nullable', Rule::exists('employees', 'id')->where('business_id', $bid)],
            'channel_id' => ['nullable', Rule::exists('channels', 'id')->where('business_id', $bid)],
            'notes' => ['nullable', 'string', 'max:500'],
            'points_redeem' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ], ['items.required' => 'Keranjang masih kosong.', 'payments.required' => 'Pilih metode pembayaran.']);
    }
}
