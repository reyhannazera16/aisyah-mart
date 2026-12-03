<?php

namespace App\Domain\Purchasing;

use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Inventory\MovementInput;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\Consignment;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\StockMovement;
use App\Models\Supplier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Konsinyasi (barang titipan supplier):
 * - Terima titipan: stok masuk dengan harga titip; kewajiban "Hutang Konsinyasi" (belum ditagih).
 * - Barang dijual seperti biasa (HPP = harga titip).
 * - Setoran: barang titipan yang terjual pada periode → faktur pembelian (hutang ke supplier) senilai HPP-nya.
 * - Retur titipan: sisa barang dikembalikan, kewajiban berkurang.
 */
class ConsignmentService
{
    public function __construct(private InventoryLedger $ledger, private JournalService $journal) {}

    public function receive(array $data): Consignment
    {
        return DB::transaction(function () use ($data) {
            $supplier = Supplier::findOrFail($data['supplier_id']);
            $date = TxDate::parse($data['date']);
            $c = Consignment::create(['number' => NumberSequence::next('consignment_receipt'), 'type' => 'receipt', 'supplier_id' => $supplier->id,
                'warehouse_id' => $data['warehouse_id'], 'date' => $date->toDateString(), 'notes' => $data['notes'] ?? null]);
            $inputs = [];
            $total = '0';
            $products = Product::whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            foreach ($data['items'] as $row) {
                $p = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
                if ($p->consignor_id && $p->consignor_id !== $supplier->id) {
                    throw new InventoryException("{$p->name} adalah barang titipan supplier lain.");
                }
                if (! $p->consignor_id) {
                    $p->forceFill(['consignor_id' => $supplier->id])->saveQuietly();
                }
                $qty = Dec::round($row['qty'], 4);
                $cost = Dec::round($row['unit_cost'], 4);
                if (! Dec::isPositive($qty)) {
                    throw new InventoryException("Qty {$p->name} harus lebih dari 0.");
                }
                $line = Dec::mul($qty, $cost, 2);
                $c->items()->create(['product_id' => $p->id, 'qty' => $qty, 'unit_cost' => $cost, 'total' => $line]);
                $inputs[] = new MovementInput($p->id, $c->warehouse_id, 'in', 'consignment_in', $qty, $cost, date: $date, reference: $c, referenceNumber: $c->number, reason: "Titipan {$supplier->name}");
                $total = Dec::add($total, $line, 2);
            }
            if ($inputs === []) {
                throw new InventoryException('Tambahkan barang titipan.');
            }
            $this->ledger->post($inputs);
            $c->forceFill(['total' => $total])->saveQuietly();
            $this->journal->post($date->toDateString(), "Terima titipan {$c->number} — {$supplier->name}", 'stock', [['inventory', $total, 0], ['consignment_liability', 0, $total]], $c, $c->number);
            AuditLogger::log('posted', $c, "Terima titipan {$c->number} dari {$supplier->name} (Rp".number_format((float) $total, 0, ',', '.').')');

            return $c->fresh('items');
        });
    }

    public function returnGoods(array $data): Consignment
    {
        return DB::transaction(function () use ($data) {
            $supplier = Supplier::findOrFail($data['supplier_id']);
            $date = TxDate::parse($data['date']);
            $c = Consignment::create(['number' => NumberSequence::next('consignment_return'), 'type' => 'return', 'supplier_id' => $supplier->id,
                'warehouse_id' => $data['warehouse_id'], 'date' => $date->toDateString(), 'notes' => $data['notes'] ?? null]);
            $inputs = [];
            foreach ($data['items'] as $row) {
                $p = Product::findOrFail($row['product_id']);
                if ($p->consignor_id !== $supplier->id) {
                    throw new InventoryException("{$p->name} bukan barang titipan {$supplier->name}.");
                }
                $inputs[] = new MovementInput($p->id, $c->warehouse_id, 'out', 'consignment_out', Dec::round($row['qty'], 4), null, date: $date, reference: $c, referenceNumber: $c->number, reason: "Retur titipan ke {$supplier->name}");
            }
            $total = '0';
            foreach ($this->ledger->post($inputs) as $m) {
                $c->items()->create(['product_id' => $m->product_id, 'qty' => $m->qty, 'unit_cost' => $m->unit_cost, 'total' => $m->total_cost]);
                $total = Dec::add($total, $m->total_cost, 2);
            }
            $c->forceFill(['total' => $total])->saveQuietly();
            $this->journal->post($date->toDateString(), "Retur titipan {$c->number} — {$supplier->name}", 'stock', [['consignment_liability', $total, 0], ['inventory', 0, $total]], $c, $c->number);
            AuditLogger::log('posted', $c, "Retur titipan {$c->number} ke {$supplier->name}");

            return $c->fresh('items');
        });
    }

    /** Barang titipan supplier yang terjual (bersih dari batal & retur) dalam periode — dasar setoran. */
    public function sold(Supplier $supplier, string $from, string $to): array
    {
        $rows = StockMovement::query()->join('products as p', 'p.id', '=', 'stock_movements.product_id')
            ->where('stock_movements.business_id', CurrentBusiness::id())->where('p.consignor_id', $supplier->id)
            ->whereBetween('stock_movements.date', [$from.' 00:00:00', $to.' 23:59:59'])
            ->whereIn('stock_movements.type', ['sale', 'delivery', 'customer_return'])->where('stock_movements.is_reversed', false)->whereNull('stock_movements.reversal_of_id')
            ->groupBy('stock_movements.product_id', 'p.name', 'p.sku')
            ->selectRaw("stock_movements.product_id, p.name, p.sku,
                SUM(CASE WHEN stock_movements.direction = 'out' THEN stock_movements.qty ELSE -stock_movements.qty END) as qty,
                SUM(CASE WHEN stock_movements.direction = 'out' THEN stock_movements.total_cost ELSE -stock_movements.total_cost END) as total")
            ->havingRaw('qty > 0')->get();

        return $rows->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $r->name, 'sku' => $r->sku, 'qty' => Dec::round((string) $r->qty, 4),
            'total' => Dec::round((string) $r->total, 2), 'unit_cost' => Dec::div((string) $r->total, (string) $r->qty, 4)])->values()->all();
    }

    /** Setoran: buat faktur hutang ke supplier untuk barang titipan yang terjual pada periode. */
    public function settle(Supplier $supplier, string $from, string $to, string $date): Consignment
    {
        return DB::transaction(function () use ($supplier, $from, $to, $date) {
            $overlap = Consignment::where('type', 'settlement')->where('supplier_id', $supplier->id)->where('status', 'posted')
                ->where('period_from', '<=', $to)->where('period_to', '>=', $from)->first();
            if ($overlap) {
                throw new InventoryException("Periode ini bertumpuk dengan setoran {$overlap->number} ({$overlap->period_from->format('d/m/Y')}–{$overlap->period_to->format('d/m/Y')}).");
            }
            $sold = $this->sold($supplier, $from, $to);
            if ($sold === []) {
                throw new InventoryException('Tidak ada barang titipan yang terjual pada periode ini.');
            }
            $total = Dec::sum(array_column($sold, 'total'));
            $c = Consignment::create(['number' => NumberSequence::next('consignment_settlement'), 'type' => 'settlement', 'supplier_id' => $supplier->id,
                'date' => $date, 'period_from' => $from, 'period_to' => $to, 'total' => $total]);
            foreach ($sold as $s) {
                $c->items()->create(['product_id' => $s['product_id'], 'qty' => $s['qty'], 'unit_cost' => $s['unit_cost'], 'total' => $s['total']]);
            }
            $days = max(0, (int) $supplier->term_days);
            $inv = PurchaseInvoice::create([
                'number' => NumberSequence::next('purchase_invoice'), 'supplier_invoice_number' => $c->number, 'supplier_id' => $supplier->id, 'goods_receipt_id' => null,
                'date' => $date, 'due_date' => Carbon::parse($date)->addDays($days)->toDateString(), 'subtotal' => $total, 'total' => $total, 'balance_due' => $total,
                'payment_status' => 'unpaid', 'status' => 'posted',
            ]);
            $c->forceFill(['purchase_invoice_id' => $inv->id])->saveQuietly();
            $this->journal->post($date, "Setoran titipan {$c->number} — {$supplier->name}", 'goods_receipt', [['consignment_liability', $total, 0], ['payable', 0, $total]], $c, $c->number);
            AuditLogger::log('posted', $c, "Setoran titipan {$c->number}: faktur {$inv->number} Rp".number_format((float) $total, 0, ',', '.'));

            return $c->fresh('items');
        });
    }
}
