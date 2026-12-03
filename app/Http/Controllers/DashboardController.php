<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Support\Dec;
use App\Models\AuditLog;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard: kinerja penjualan & laba periode terpilih dibanding periode sebelumnya (dengan penjelasan bahasa awam),
 * posisi kas/piutang/hutang, persediaan, dan langkah awal. Semua angka dari transaksi nyata.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        if ($request->user()->area() === 'kasir' && $request->user()->can('sale.pos')) {
            return redirect('/pos'); // area kasir tidak memakai dashboard back office
        }
        Gate::authorize('dashboard.view');
        $user = $request->user();

        $productQuery = Product::query()->where('is_active', true)->where('has_variants', false);

        return Inertia::render('dashboard', [
            'stats' => [
                'products' => (clone $productQuery)->count(),
                'products_without_price' => (clone $productQuery)->where('is_sellable', true)->where('selling_price', '<=', 0)->count(),
                'suppliers' => Supplier::where('is_active', true)->count(),
                'customers' => Customer::where('is_active', true)->count(),
                'warehouses' => Warehouse::where('is_active', true)->where('is_transit', false)->count(),
            ],
            'inventory' => $user->can('inventory.view') ? $this->inventory($user->can('product.view_cost')) : null,
            'sales' => $user->can('dashboard.financial') ? $this->sales((string) $request->query('range', 'month')) : null,
            'setup' => [
                ['key' => 'business', 'label' => 'Lengkapi profil bisnis (nama, alamat, logo)', 'done' => filled($user->business?->address), 'href' => '/admin/settings', 'perm' => 'settings.manage'],
                ['key' => 'warehouse', 'label' => 'Atur gudang & cabang', 'done' => Warehouse::where('is_transit', false)->count() > 0, 'href' => '/master/warehouses', 'perm' => 'warehouse.manage'],
                ['key' => 'products', 'label' => 'Tambahkan produk pertama', 'done' => Product::exists(), 'href' => '/products/create', 'perm' => 'product.create'],
                ['key' => 'opening', 'label' => 'Catat stok awal barang', 'done' => StockMovement::exists(), 'href' => '/inventory/in/create?source=opening', 'perm' => 'inventory.stock_in'],
                ['key' => 'suppliers', 'label' => 'Tambahkan supplier', 'done' => Supplier::exists(), 'href' => '/partners/suppliers', 'perm' => 'supplier.manage'],
                ['key' => 'users', 'label' => 'Undang tim & atur hak akses', 'done' => User::count() > 1, 'href' => '/admin/users', 'perm' => 'user.manage'],
                ['key' => '2fa', 'label' => 'Aktifkan verifikasi 2 langkah untuk akun Anda', 'done' => $user->hasTwoFactorEnabled(), 'href' => '/settings/security', 'perm' => null],
            ],
            'recent_activity' => $user->can('audit.view')
                ? AuditLog::with('user:id,name')->whereNotIn('event', ['login_failed'])->latest('id')->limit(8)->get()
                    ->map(fn ($l) => ['id' => $l->id, 'user' => $l->user?->name, 'description' => $l->description, 'created_at' => $l->created_at])
                : [],
            'recent_products' => Product::whereNull('parent_id')->latest('id')->limit(5)->get(['id', 'sku', 'name', 'selling_price', 'created_at']),
        ]);
    }

    public const RANGES = ['today' => 'Hari ini', '7d' => '7 hari terakhir', 'month' => 'Bulan ini', 'last_month' => 'Bulan lalu', 'year' => 'Tahun ini'];

    /** Periode terpilih & periode pembanding dengan panjang yang sama tepat sebelumnya. */
    public static function range(string $range): array
    {
        $today = now()->startOfDay();
        [$from, $to] = match ($range) {
            'today' => [$today->copy(), $today->copy()],
            '7d' => [$today->copy()->subDays(6), $today->copy()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'year' => [$today->copy()->startOfYear(), $today->copy()],
            default => [$today->copy()->startOfMonth(), $today->copy()],
        };
        // Bulan berjalan dibanding rentang tanggal yang sama bulan lalu (1–29 Nov vs 1–29 Okt); tahun berjalan vs tahun lalu.
        if ($range === 'month' || $range === 'last_month') {
            $prevFrom = $from->copy()->subMonthNoOverflow()->startOfMonth();
            $prevTo = $range === 'month'
                ? $prevFrom->copy()->addDays(min((int) $from->diffInDays($to), $prevFrom->daysInMonth - 1))
                : $prevFrom->copy()->endOfMonth()->startOfDay();
        } elseif ($range === 'year') {
            $prevFrom = $from->copy()->subYear();
            $prevTo = $to->copy()->subYear();
        } else {
            $days = (int) $from->diffInDays($to) + 1;
            $prevTo = $from->copy()->subDay();
            $prevFrom = $prevTo->copy()->subDays($days - 1);
        }

        return [$from->toDateString(), $to->toDateString(), $prevFrom->toDateString(), $prevTo->toDateString()];
    }

    private function sales(string $range): array
    {
        $range = array_key_exists($range, self::RANGES) ? $range : 'month';
        [$from, $to, $pFrom, $pTo] = self::range($range);
        $catalog = app(ReportCatalog::class);
        $acc = app(AccountingReports::class);
        $now = $catalog->summaryFor(['from' => $from, 'to' => $to]);
        $prev = $catalog->summaryFor(['from' => $pFrom, 'to' => $pTo]);
        $pl = $acc->profitLoss($from, $to);
        $plPrev = $acc->profitLoss($pFrom, $pTo);
        $now += ['expenses' => $pl['total_expenses'], 'net_profit' => $pl['net_profit']];
        $prev += ['expenses' => $plPrev['total_expenses'], 'net_profit' => $plPrev['net_profit']];

        $user = auth()->user();
        $f = ['from' => $from, 'to' => $to];
        $byDay = $catalog->run($range === 'today' ? 'sales-by-hour' : 'sales-by-day', $f, $user);
        $top = $catalog->run('sales-by-product', $f, $user);
        $pay = $catalog->run('sales-by-payment', $f, $user);

        return [
            'range' => $range, 'ranges' => collect(self::RANGES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'from' => $from, 'to' => $to,
            'period' => $catalog->periodLabel($from, $to), 'prev_period' => $catalog->periodLabel($pFrom, $pTo),
            'now' => $now, 'prev' => $prev,
            'series' => collect($byDay['rows'])->map(fn ($r) => ['label' => $r['label'], 'net' => $r['net'], 'profit' => $r['profit'] ?? null, 'link' => $r['_link'] ?? null])->values(),
            'series_kind' => $range === 'today' ? 'hour' : 'day',
            'top_products' => collect($top['rows'])->take(5)->map(fn ($r) => ['label' => $r['label'], 'qty' => $r['qty'], 'net' => $r['net'], 'link' => $r['_link']])->values(),
            'payments' => collect($pay['rows'])->take(6)->map(fn ($r) => ['label' => $r['label'], 'amount' => $r['amount'], 'share' => $r['share']])->values(),
            'cash' => (string) CashAccount::where('is_active', true)->sum('balance'),
            'receivable' => $acc->aging('receivable', $to)['totals']['total'],
            'payable' => $acc->aging('payable', $to)['totals']['total'],
            'explanation' => $this->explain($now, $prev, $pl, mb_strtolower(self::RANGES[$range])),
        ];
    }

    /** Penjelasan bahasa awam: laba rugi + perbandingan + beda laba vs uang yang diterima. */
    private function explain(array $now, array $prev, array $pl, string $label): array
    {
        $fmt = fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.');
        $lines = app(AccountingReports::class)->explain($pl, $label);
        if (Dec::isZero($now['net']) && Dec::isZero($now['expenses'])) {
            return $lines;
        }
        if (Dec::isPositive($prev['net'])) {
            $pct = round(((float) $now['net'] - (float) $prev['net']) / (float) $prev['net'] * 100, 1);
            $lines[] = 'Dibanding periode sebelumnya, penjualan '.($pct >= 0 ? "naik {$pct}%" : 'turun '.abs($pct).'%')
                ." (dari {$fmt($prev['net'])} menjadi {$fmt($now['net'])})."
                .((int) $now['trx'] > 0 ? " Ada {$now['trx']} transaksi dengan rata-rata {$fmt($now['avg'])} per transaksi." : '');
        }
        if (Dec::isPositive($now['receivable'])) {
            $lines[] = "Uang yang benar-benar diterima dari penjualan {$fmt($now['received'])}; {$fmt($now['receivable'])} masih berupa piutang, jadi laba belum tentu sama dengan uang di kas.";
        }

        return $lines;
    }

    /** Ringkasan persediaan: nilai, stok menipis/habis, dan barang masuk/keluar terakhir. */
    private function inventory(bool $canCost): array
    {
        $stockable = fn () => Product::where('track_stock', true)->where('has_variants', false)->whereIn('type', ['goods', 'raw_material'])->where('is_active', true);
        $recent = fn (string $dir) => StockMovement::with(['product:id,name', 'warehouse:id,name,is_transit'])
            ->where('direction', $dir)->where('affects_cost', true)->whereNull('reversal_of_id')->latest('id')->limit(5)->get()
            ->map(fn ($m) => ['id' => $m->id, 'date' => $m->date, 'product_id' => $m->product_id, 'product' => $m->product?->name, 'type_label' => $m->typeLabel(),
                'qty' => $m->qty, 'total_cost' => $canCost ? $m->total_cost : null, 'reference_number' => $m->reference_number]);

        return [
            'value' => $canCost ? (string) $stockable()->sum('stock_value') : null,
            'low_count' => $stockable()->where('min_stock', '>', 0)->where('stock_qty', '>', 0)->whereColumn('stock_qty', '<=', 'min_stock')->count(),
            'empty_count' => $stockable()->where('stock_qty', '<=', 0)->count(),
            'low_stock' => $stockable()->with('baseUnit:id,code')->where('min_stock', '>', 0)->whereColumn('stock_qty', '<=', 'min_stock')
                ->orderByRaw('stock_qty / min_stock')->limit(6)->get(['id', 'sku', 'name', 'stock_qty', 'min_stock', 'base_unit_id'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'qty' => $p->stock_qty, 'min' => $p->min_stock, 'unit' => $p->baseUnit?->code]),
            'recent_in' => $recent('in'),
            'recent_out' => $recent('out'),
        ];
    }
}
