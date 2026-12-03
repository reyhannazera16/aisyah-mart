<?php

namespace App\Http\Controllers\Reports;

use App\Domain\Audit\AuditLogger;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ReportExporter;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Business;
use App\Models\CashAccount;
use App\Models\Channel;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Pusat Laporan: daftar laporan, tampilan laporan (tabel + grafik + drill-down), dan export.
 */
class ReportController extends Controller
{
    private const FILTER_KEYS = ['from', 'to', 'branch', 'warehouse', 'customer', 'supplier', 'salesman', 'channel', 'category', 'brand', 'product', 'cash_account', 'terminal'];

    public function __construct(private ReportCatalog $catalog, private ReportExporter $exporter) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(['report.view', 'report.financial']), 403);
        $groups = collect(ReportCatalog::definitions())->filter(fn ($d) => $request->user()->can($d['permission']))
            ->map(fn ($d, $k) => ['key' => $k, 'group' => $d['group'], 'title' => $d['title'], 'description' => $d['description']])
            ->groupBy('group')->map(fn ($items, $g) => ['key' => $g, 'title' => ReportCatalog::GROUPS[$g], 'items' => $items->values()])->values();

        // Laporan keuangan (akuntansi) tetap di modulnya, ditautkan dari sini.
        $financial = $request->user()->can('report.financial') ? [
            ['href' => '/accounting/profit-loss', 'title' => 'Laba rugi', 'description' => 'Laba bersih dengan penjelasan sederhana.'],
            ['href' => '/accounting/balance-sheet', 'title' => 'Neraca', 'description' => 'Aset, kewajiban dan modal pada satu tanggal.'],
            ['href' => '/accounting/cashflow', 'title' => 'Arus kas', 'description' => 'Uang masuk & keluar per hari/bulan.'],
            ['href' => '/accounting/trial-balance', 'title' => 'Neraca saldo', 'description' => 'Saldo semua akun.'],
            ['href' => '/accounting/ledger', 'title' => 'Buku besar', 'description' => 'Mutasi per akun.'],
            ['href' => '/accounting/tax', 'title' => 'Laporan PPN', 'description' => 'PPN keluaran, masukan, dan kurang/lebih bayar.'],
            ['href' => '/finance/aging/receivable', 'title' => 'Umur piutang', 'description' => 'Piutang pelanggan per umur jatuh tempo.'],
            ['href' => '/finance/aging/payable', 'title' => 'Umur hutang', 'description' => 'Hutang supplier per umur jatuh tempo.'],
        ] : [];

        return Inertia::render('reports/index', ['groups' => $groups, 'financial' => $financial]);
    }

    public function show(Request $request, string $key): Response
    {
        $def = $this->authorizeReport($request, $key);
        $filters = $this->catalog->normalize($request->only(self::FILTER_KEYS));
        $result = $this->catalog->run($key, $filters, $request->user());

        return Inertia::render('reports/show', [
            'report' => ['key' => $key] + $def + ['group_title' => ReportCatalog::GROUPS[$def['group']]],
            'result' => $result,
            'filters' => array_map(fn ($v) => $v === null ? '' : (string) $v, $filters),
            'period' => $this->catalog->periodLabel($filters['from'], $filters['to']),
            'options' => $this->options($def['filters'], $filters),
            'can' => ['export' => $request->user()->can('report.export')],
        ]);
    }

    public function export(Request $request, string $key, string $format): HttpResponse
    {
        $def = $this->authorizeReport($request, $key);
        abort_unless(in_array($format, ['csv', 'xlsx', 'pdf', 'print'], true), 404);
        abort_unless($request->user()->can('report.export'), 403, 'Anda tidak punya izin export laporan.');
        $filters = $this->catalog->normalize($request->only(self::FILTER_KEYS));
        $result = $this->catalog->run($key, $filters, $request->user());

        AuditLogger::log('exported', null, "Export laporan {$def['title']} ({$format})", null, ['report' => $key, 'filters' => array_filter($filters), 'rows' => count($result['rows'])]);

        return $this->exporter->export($format, $key, $def, $result, [
            'from' => $filters['from'], 'to' => $filters['to'],
            'period' => ($def['no_period'] ?? false) ? 'Per '.$this->catalog->periodLabel(now()->toDateString(), now()->toDateString()) : $this->catalog->periodLabel($filters['from'], $filters['to']),
            'business' => Business::find(CurrentBusiness::id())?->name ?? '',
            'filters' => $this->filterSummary($def['filters'], $filters),
            'printed_at' => now()->format('d/m/Y H:i'), 'user' => $request->user()->name,
        ]);
    }

    private function authorizeReport(Request $request, string $key): array
    {
        $def = ReportCatalog::definitions()[$key] ?? abort(404);
        abort_unless($request->user()->can($def['permission']), 403);

        return $def;
    }

    /** Pilihan filter hanya untuk filter yang dipakai laporan ini. */
    private function options(array $used, array $f): array
    {
        $opt = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])->values();
        $map = [
            'branch' => fn () => $opt(Branch::orderBy('name')->get(['id', 'name'])),
            'warehouse' => fn () => $opt(Warehouse::where('is_transit', false)->orderBy('name')->get(['id', 'name'])),
            'customer' => fn () => $opt(Customer::orderBy('name')->limit(1000)->get(['id', 'name'])),
            'supplier' => fn () => $opt(Supplier::orderBy('name')->limit(1000)->get(['id', 'name'])),
            'salesman' => fn () => $opt(Employee::orderBy('name')->get(['id', 'name'])),
            'channel' => fn () => $opt(Channel::orderBy('name')->get(['id', 'name'])),
            'category' => fn () => $opt(ProductCategory::orderBy('name')->get(['id', 'name'])),
            'brand' => fn () => $opt(Brand::orderBy('name')->get(['id', 'name'])),
            'cash_account' => fn () => $opt(CashAccount::orderBy('name')->get(['id', 'name'])),
            'terminal' => fn () => PosTerminal::orderBy('code')->get(['id', 'code', 'name'])->map(fn ($t) => ['value' => (string) $t->id, 'label' => "{$t->code} · {$t->name}"])->values(),
        ];
        $out = [];
        foreach ($used as $k) {
            if (isset($map[$k])) {
                $out[$k] = $map[$k]();
            }
        }
        if (in_array('product', $used, true)) {
            $p = $f['product'] ? Product::find($f['product'], ['id', 'sku', 'name', 'variant_name']) : null;
            $out['product'] = $p ? [['value' => (string) $p->id, 'label' => trim("{$p->name} {$p->variant_name}")." ({$p->sku})"]] : [];
        }

        return $out;
    }

    private function filterSummary(array $used, array $f): string
    {
        $models = ['branch' => Branch::class, 'warehouse' => Warehouse::class, 'customer' => Customer::class, 'supplier' => Supplier::class, 'salesman' => Employee::class,
            'channel' => Channel::class, 'category' => ProductCategory::class, 'brand' => Brand::class, 'product' => Product::class, 'cash_account' => CashAccount::class, 'terminal' => PosTerminal::class];
        $labels = ['branch' => 'Cabang', 'warehouse' => 'Gudang', 'customer' => 'Pelanggan', 'supplier' => 'Supplier', 'salesman' => 'Salesman', 'channel' => 'Channel',
            'category' => 'Kategori', 'brand' => 'Merek', 'product' => 'Produk', 'cash_account' => 'Akun kas', 'terminal' => 'Terminal kasir'];
        $parts = [];
        foreach ($used as $k) {
            if (isset($models[$k]) && $f[$k]) {
                $parts[] = $labels[$k].': '.($models[$k]::find($f[$k])?->name ?? '-');
            }
        }

        return implode(' · ', $parts);
    }
}
