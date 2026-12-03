<?php

namespace App\Domain\Ops;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Support\CurrentBusiness;
use App\Models\Business;

/**
 * Uji performa pada data nyata: ukur waktu dashboard, laporan keuangan, dan semua laporan operasional per bisnis.
 * Dipakai oleh `php artisan ops:benchmark` (mis. setelah impor data besar atau sebelum go-live).
 */
class PerformanceCheck
{
    public function __construct(private ReportCatalog $catalog, private AccountingReports $accounting) {}

    /** @return list<array{business: string, name: string, ms: int, rows: int, limit: int}> */
    public function run(?string $from = null, ?string $to = null): array
    {
        $from ??= now()->startOfMonth()->toDateString();
        $to ??= now()->toDateString();
        $out = [];
        foreach (Business::orderBy('id')->get(['id', 'name']) as $business) {
            CurrentBusiness::runAs($business->id, function () use ($business, $from, $to, &$out) {
                $time = function (string $name, callable $fn, int $limit = 1500) use ($business, &$out) {
                    $t = hrtime(true);
                    $rows = $fn();
                    $out[] = ['business' => $business->name, 'name' => $name, 'ms' => (int) ((hrtime(true) - $t) / 1e6), 'rows' => $rows, 'limit' => $limit];
                };
                $time('Dashboard: ringkasan penjualan', fn () => (int) $this->catalog->summaryFor(['from' => $from, 'to' => $to])['trx']);
                $time('Laba rugi', fn () => count($this->accounting->profitLoss($from, $to)['gross_sales']['accounts']));
                $time('Neraca', fn () => count($this->accounting->balanceSheet($to)['assets']['accounts']), 3000);
                $time('Umur piutang', fn () => count($this->accounting->aging('receivable', $to)['documents']));
                foreach (ReportCatalog::definitions() as $key => $def) {
                    $time('Laporan: '.$def['title'], fn () => count($this->catalog->run($key, ['from' => $from, 'to' => $to], null)['rows']));
                }
            });
        }

        return $out;
    }
}
