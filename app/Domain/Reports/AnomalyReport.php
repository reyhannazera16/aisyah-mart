<?php

namespace App\Domain\Reports;

use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\StockMovement;
use App\Models\StockOpname;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Laporan pengawasan:
 *  - "Transaksi janggal": kejadian yang biasanya menandakan kesalahan atau kecurangan, dikumpulkan dari
 *    penjualan, kasir, retur, stok, dan audit log ke satu daftar berurutan waktu dengan tingkat Tinggi/Sedang/Rendah.
 *  - "Saldo tabung & galon": hitungan wadah (isi + kosong) untuk barang tukar wadah.
 *
 * Laporan ini hanya membaca data; ambangnya sengaja sederhana supaya mudah dijelaskan ke pemilik toko.
 */
class AnomalyReport
{
    /** Diskon manual dianggap besar bila ≥ persen ini dari harga, atau ≥ nominal ini. */
    public const DISCOUNT_PCT = 20;

    public const DISCOUNT_AMOUNT = 100000;

    /** Jam "larut malam": transaksi di antara jam ini dan jam buka. */
    public const LATE_FROM = 22;

    public const EARLY_UNTIL = 6;

    private const LEVEL_ORDER = ['Tinggi' => 0, 'Sedang' => 1, 'Rendah' => 2];

    public function run(array $f): array
    {
        $bid = CurrentBusiness::id();
        [$from, $to] = [$f['from'].' 00:00:00', $f['to'].' 23:59:59'];
        $branch = $f['branch'] ?? null;
        $users = DB::table('users')->pluck('name', 'id');
        $who = fn ($id) => $id ? ($users[$id] ?? '—') : '—';
        $rows = collect();
        $push = function (string $date, string $level, string $kind, ?int $userId, ?string $number, string $note, $value, ?string $link) use ($rows, $who) {
            $rows->push(['date' => $date, 'level' => $level, 'kind' => $kind, 'who' => $who($userId), 'number' => $number, 'note' => $note,
                'value' => $value === null ? null : Dec::round((string) $value, 2), '_link' => $link]);
        };
        $sales = fn () => DB::table('sales as s')->where('s.business_id', $bid)->when($branch, fn ($q, $b) => $q->where('s.branch_id', $b));

        // 1. penjualan dibatalkan
        foreach ($sales()->where('s.status', 'void')->whereBetween('s.voided_at', [$from, $to])->get(['s.id', 's.number', 's.voided_at', 's.voided_by', 's.created_by', 's.total', 's.void_reason']) as $s) {
            $push($s->voided_at, 'Tinggi', 'Penjualan dibatalkan', $s->voided_by, $s->number,
                'Alasan: '.($s->void_reason ?: '-').' · dibuat oleh '.$who($s->created_by), $s->total, "/sales/{$s->id}");
        }

        // 2. diskon manual besar (promo otomatis & poin member tidak dihitung)
        $manual = DB::table('sale_items')->selectRaw('sale_id, SUM(discount) as line_manual, SUM(qty * unit_price) as gross')->groupBy('sale_id');
        foreach ($sales()->where('s.status', 'posted')->whereBetween('s.date', [$from, $to])->joinSub($manual, 'm', 'm.sale_id', '=', 's.id')
            ->selectRaw('s.id, s.number, s.date, s.created_by, m.gross, m.line_manual + GREATEST(s.discount_amount - COALESCE(s.points_value, 0), 0) as manual')
            ->havingRaw('manual > 0 AND (manual >= ? OR manual * 100 >= gross * ?)', [self::DISCOUNT_AMOUNT, self::DISCOUNT_PCT])->get() as $s) {
            $pct = Dec::isPositive((string) $s->gross) ? round($s->manual * 100 / $s->gross) : 100;
            $push($s->date, 'Sedang', 'Diskon manual besar', $s->created_by, $s->number, "Diskon {$pct}% dari harga", $s->manual, "/sales/{$s->id}");
        }

        // 3. dijual di bawah modal (HPP)
        foreach ($sales()->where('s.status', 'posted')->whereBetween('s.date', [$from, $to])->join('sale_items as i', 'i.sale_id', '=', 's.id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->whereNull('i.container_for_id')->whereRaw('i.cogs > 0 AND i.net_amount < i.cogs')
            ->groupBy('s.id', 's.number', 's.date', 's.created_by')
            ->selectRaw("s.id, s.number, s.date, s.created_by, SUM(i.cogs - i.net_amount) as loss, GROUP_CONCAT(p.name SEPARATOR ', ') as names")->get() as $s) {
            $push($s->date, 'Sedang', 'Dijual di bawah modal', $s->created_by, $s->number, 'Rugi pada: '.mb_strimwidth((string) $s->names, 0, 120, '…'), $s->loss, "/sales/{$s->id}");
        }

        // 4. transaksi larut malam / dini hari
        foreach ($sales()->where('s.status', 'posted')->whereBetween('s.date', [$from, $to])->whereNull('s.offline_at')
            ->where(fn ($q) => $q->whereRaw('HOUR(s.date) >= ?', [self::LATE_FROM])->orWhereRaw('HOUR(s.date) < ?', [self::EARLY_UNTIL]))
            ->get(['s.id', 's.number', 's.date', 's.created_by', 's.total']) as $s) {
            $push($s->date, 'Rendah', 'Transaksi larut malam', $s->created_by, $s->number, sprintf('Di luar jam %02d.00–%02d.00', self::EARLY_UNTIL, self::LATE_FROM), $s->total, "/sales/{$s->id}");
        }

        // 5. selisih uang laci saat tutup kasir
        foreach (DB::table('pos_sessions as ps')->leftJoin('warehouses as w', 'w.id', '=', 'ps.warehouse_id')->where('ps.business_id', $bid)
            ->when($branch, fn ($q, $b) => $q->where('w.branch_id', $b))->whereBetween('ps.closed_at', [$from, $to])->where('ps.difference', '!=', 0)
            ->get(['ps.id', 'ps.number', 'ps.closed_at', 'ps.user_id', 'ps.difference', 'ps.closing_note']) as $s) {
            $short = Dec::isNegative((string) $s->difference);
            $push($s->closed_at, $short ? 'Tinggi' : 'Sedang', $short ? 'Uang laci kurang' : 'Uang laci lebih', $s->user_id, $s->number,
                'Catatan kasir: '.($s->closing_note ?: '-'), $s->difference, "/pos/sessions/{$s->id}");
        }

        // 6. laci kas dibuka tanpa transaksi
        foreach (DB::table('audit_logs')->where('business_id', $bid)->where('event', 'drawer_opened')->whereBetween('created_at', [$from, $to])->get(['created_at', 'user_id', 'description']) as $a) {
            $push($a->created_at, 'Sedang', 'Laci dibuka manual', $a->user_id, null, $a->description, null, null);
        }

        // 7. retur penjualan
        foreach (DB::table('sales_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')->where('r.business_id', $bid)->when($branch, fn ($q, $b) => $q->where('s.branch_id', $b))
            ->whereBetween('r.date', [$from, $to])->get(['r.number', 'r.date', 'r.created_by', 'r.total', 'r.reason', 's.id as sale_id', 's.number as sale_number']) as $r) {
            $push($r->date, 'Sedang', 'Retur penjualan', $r->created_by, $r->number, "Dari {$r->sale_number} · alasan: ".($r->reason ?: '-'), $r->total, "/sales/{$r->sale_id}");
        }

        // 8. barang hilang / rusak / dikurangi / selisih opname & transfer (per dokumen)
        $lossTypes = ['lost', 'damaged', 'adjustment_out', 'opname_out', 'transfer_loss', 'internal_use'];
        foreach (DB::table('stock_movements as m')->leftJoin('warehouses as w', 'w.id', '=', 'm.warehouse_id')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.business_id', $bid)->whereIn('m.type', $lossTypes)->where('m.is_reversed', false)->whereNull('m.reversal_of_id')
            ->when($branch, fn ($q, $b) => $q->where('w.branch_id', $b))->whereBetween('m.date', [$from, $to])
            ->groupBy('m.type', 'm.reference_type', 'm.reference_id', 'm.reference_number', 'm.created_by')
            ->selectRaw("m.type, m.reference_type, m.reference_id, m.reference_number, m.created_by, MAX(m.date) as date, SUM(m.total_cost) as value, COUNT(*) as cnt,
                MIN(m.product_id) as product_id, GROUP_CONCAT(DISTINCT p.name SEPARATOR ', ') as names")->get() as $m) {
            $level = in_array($m->type, ['lost', 'opname_out', 'transfer_loss'], true) ? 'Tinggi' : ($m->type === 'internal_use' ? 'Rendah' : 'Sedang');
            $link = $m->reference_type === (new StockOpname)->getMorphClass() ? "/inventory/opnames/{$m->reference_id}" : "/inventory/card/{$m->product_id}";
            $push($m->date, $level, StockMovement::TYPES[$m->type] ?? $m->type, $m->created_by, $m->reference_number,
                "{$m->cnt} barang: ".mb_strimwidth((string) $m->names, 0, 120, '…'), Dec::neg((string) $m->value, 2), $link);
        }

        // 9. penerimaan barang dibatalkan
        foreach (DB::table('goods_receipts as g')->join('suppliers as su', 'su.id', '=', 'g.supplier_id')->where('g.business_id', $bid)->where('g.status', 'void')
            ->whereBetween('g.voided_at', [$from, $to])->get(['g.number', 'g.voided_at', 'g.voided_by', 'g.void_reason', 'su.name']) as $g) {
            $push($g->voided_at, 'Sedang', 'Penerimaan barang dibatalkan', $g->voided_by, $g->number, "Supplier {$g->name} · alasan: ".($g->void_reason ?: '-'), null, null);
        }

        // 10. perubahan harga jual & login gagal berulang
        foreach (DB::table('audit_logs')->where('business_id', $bid)->where('event', 'price_changed')->whereBetween('created_at', [$from, $to])->get(['created_at', 'user_id', 'description']) as $a) {
            $push($a->created_at, 'Rendah', 'Harga jual diubah', $a->user_id, null, $a->description, null, null);
        }
        foreach (DB::table('audit_logs')->where('event', 'login_failed')->where(fn ($q) => $q->where('business_id', $bid)->orWhereNull('business_id'))->whereBetween('created_at', [$from, $to])
            ->groupByRaw('DATE(created_at), ip_address')->havingRaw('COUNT(*) >= 3')->selectRaw('MAX(created_at) as at, ip_address, COUNT(*) as cnt')->get() as $a) {
            $push($a->at, 'Rendah', 'Login gagal berulang', null, null, "{$a->cnt}× gagal masuk dari IP {$a->ip_address}", null, '/admin/audit-logs');
        }

        // 11. stok minus saat ini (tidak tergantung periode)
        $neg = DB::table('warehouse_stocks as ws')->join('products as p', 'p.id', '=', 'ws.product_id')->join('warehouses as w', 'w.id', '=', 'ws.warehouse_id')
            ->where('p.business_id', $bid)->where('ws.qty', '<', 0)->whereNull('p.deleted_at')->when($branch, fn ($q, $b) => $q->where('w.branch_id', $b))
            ->get(['p.id', 'p.name', 'p.sku', 'w.name as warehouse', 'ws.qty']);
        foreach ($neg as $n) {
            $push(now()->toDateTimeString(), 'Sedang', 'Stok minus', null, $n->sku, "{$n->name} di {$n->warehouse}: ".rtrim(rtrim((string) $n->qty, '0'), '.')." (barang terjual tapi belum tercatat masuk)", null, "/inventory/card/{$n->id}");
        }

        $rows = $rows->sort(fn ($a, $b) => [self::LEVEL_ORDER[$a['level']], $b['date']] <=> [self::LEVEL_ORDER[$b['level']], $a['date']])->values();
        $count = fn (string $l) => $rows->where('level', $l)->count();

        return [
            'columns' => [
                ['key' => 'level', 'label' => 'Tingkat', 'type' => 'level'], ['key' => 'date', 'label' => 'Waktu', 'type' => 'datetime'], ['key' => 'kind', 'label' => 'Kejadian', 'type' => 'text'],
                ['key' => 'who', 'label' => 'Oleh', 'type' => 'text'], ['key' => 'number', 'label' => 'Dokumen', 'type' => 'text'], ['key' => 'note', 'label' => 'Keterangan', 'type' => 'text'],
                ['key' => 'value', 'label' => 'Nilai', 'type' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => ['level' => $rows->count().' kejadian', 'kind' => "Tinggi {$count('Tinggi')} · Sedang {$count('Sedang')} · Rendah {$count('Rendah')}"],
            'notes' => [
                'Tinggi = segera dicek (pembatalan, uang laci kurang, barang hilang, selisih opname). Sedang = perlu ditanyakan. Rendah = untuk diketahui.',
                'Diskon besar = diskon manual ≥ '.self::DISCOUNT_PCT.'% dari harga atau ≥ Rp'.number_format(self::DISCOUNT_AMOUNT, 0, ',', '.').' (promo otomatis & poin member tidak dihitung).',
                sprintf('Transaksi larut malam = antara pukul %02d.00 dan %02d.00 (transaksi kasir offline tidak dihitung).', self::LATE_FROM, self::EARLY_UNTIL),
                'Stok minus selalu menampilkan keadaan saat ini. Klik baris untuk membuka dokumennya.',
            ],
        ];
    }

    /** Saldo wadah untuk barang tukar wadah (tabung gas, galon). */
    public function containers(array $f): array
    {
        $bid = CurrentBusiness::id();
        [$from, $to] = [$f['from'].' 00:00:00', $f['to'].' 23:59:59'];
        $wh = $f['warehouse'] ?? null;
        $fills = DB::table('products')->where('business_id', $bid)->whereNotNull('container_product_id')->whereNull('deleted_at')->get(['id', 'name', 'container_product_id'])->groupBy('container_product_id');
        if ($fills->isEmpty()) {
            return ['columns' => $this->containerColumns(), 'rows' => [], 'totals' => [],
                'notes' => ['Belum ada barang tukar wadah. Buka produk isi (mis. Gas LPG 3kg) › tab Stok › "Tukar wadah", lalu pilih produk wadah kosongnya.']];
        }
        $containers = DB::table('products')->whereIn('id', $fills->keys())->get(['id', 'name', 'sku'])->keyBy('id');
        $allIds = $fills->flatten()->pluck('id')->merge($fills->keys())->all();
        $stock = $wh
            ? DB::table('warehouse_stocks')->where('warehouse_id', $wh)->whereIn('product_id', $allIds)->pluck('qty', 'product_id')
            : DB::table('products')->whereIn('id', $allIds)->pluck('stock_qty', 'id');
        // pergerakan bersih per produk & jenis dalam periode (pembatalan dikeluarkan)
        $mv = DB::table('stock_movements')->where('business_id', $bid)->whereIn('product_id', $allIds)->whereBetween('date', [$from, $to])
            ->where('is_reversed', false)->whereNull('reversal_of_id')->when($wh, fn ($q, $w) => $q->where('warehouse_id', $w))
            ->groupBy('product_id', 'type')->selectRaw("product_id, type, SUM(CASE WHEN direction = 'in' THEN qty ELSE -qty END) as net")->get()
            ->groupBy('product_id')->map(fn (Collection $g) => $g->pluck('net', 'type'));
        $soldNew = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->where('s.business_id', $bid)->where('s.status', 'posted')
            ->whereBetween('s.date', [$from, $to])->whereNotNull('i.container_for_id')->when($wh, fn ($q, $w) => $q->where('s.warehouse_id', $w))
            ->groupBy('i.product_id')->selectRaw('i.product_id, SUM(i.base_qty) as qty')->pluck('qty', 'product_id');

        $rows = [];
        foreach ($fills as $cid => $items) {
            $c = $containers[$cid] ?? null;
            if (! $c) {
                continue;
            }
            $full = Dec::sum($items->map(fn ($p) => (string) ($stock[$p->id] ?? '0'))->all(), 4);
            $empty = (string) ($stock[$cid] ?? '0');
            $cm = $mv[$cid] ?? collect();
            $fullSold = Dec::neg(Dec::sum($items->map(fn ($p) => (string) (($mv[$p->id] ?? collect())['sale'] ?? '0'))->all(), 4), 4);
            $fullIn = Dec::sum($items->map(fn ($p) => (string) (($mv[$p->id] ?? collect())['purchase'] ?? '0'))->all(), 4);
            $adjust = Dec::sum($cm->except(['container_in', 'container_out', 'purchase', 'sale'])->map(fn ($v) => (string) $v)->values()->all(), 4);
            $rows[] = [
                'container' => "{$c->name} ({$c->sku})", 'fills' => $items->pluck('name')->implode(', '),
                'full' => Dec::round($full, 4), 'empty' => Dec::round($empty, 4), 'total' => Dec::add($full, $empty, 4),
                'full_in' => $fullIn, 'full_sold' => $fullSold,
                'from_customer' => Dec::round((string) ($cm['container_in'] ?? '0'), 4), 'to_supplier' => Dec::neg((string) ($cm['container_out'] ?? '0'), 4),
                'sold_new' => Dec::round((string) ($soldNew[$cid] ?? '0'), 4), 'empty_bought' => Dec::round((string) ($cm['purchase'] ?? '0'), 4),
                'adjust' => $adjust, '_link' => "/inventory/card/{$cid}",
            ];
        }

        return [
            'columns' => $this->containerColumns(),
            'rows' => $rows,
            'totals' => ['container' => count($rows).' jenis wadah'],
            'notes' => [
                'Total wadah = isi + kosong = semua tabung/galon milik toko. Angka ini hanya boleh berkurang karena "Terjual tanpa tukar" atau penyesuaian/opname; bertambah karena membeli wadah baru.',
                'Bila hitungan fisik (isi + kosong) lebih sedikit dari Total wadah, ada wadah yang hilang atau belum dikembalikan pembeli. Catat lewat stock opname produk wadah kosong.',
                'Wadah dari pembeli = jumlah penjualan dengan tukar wadah. Diserahkan ke agen = wadah kosong yang ditukar saat barang isi diterima.',
            ],
        ];
    }

    private function containerColumns(): array
    {
        return [
            ['key' => 'container', 'label' => 'Wadah', 'type' => 'text'], ['key' => 'fills', 'label' => 'Barang isi', 'type' => 'text'],
            ['key' => 'full', 'label' => 'Isi (stok)', 'type' => 'qty'], ['key' => 'empty', 'label' => 'Kosong (stok)', 'type' => 'qty'], ['key' => 'total', 'label' => 'Total wadah', 'type' => 'qty'],
            ['key' => 'full_in', 'label' => 'Isi diterima', 'type' => 'qty'], ['key' => 'full_sold', 'label' => 'Isi terjual', 'type' => 'qty'],
            ['key' => 'from_customer', 'label' => 'Wadah dari pembeli', 'type' => 'qty'], ['key' => 'to_supplier', 'label' => 'Diserahkan ke agen', 'type' => 'qty'],
            ['key' => 'sold_new', 'label' => 'Terjual tanpa tukar', 'type' => 'qty'], ['key' => 'empty_bought', 'label' => 'Beli wadah kosong', 'type' => 'qty'],
            ['key' => 'adjust', 'label' => 'Penyesuaian/opname (kosong)', 'type' => 'qty'],
        ];
    }
}
