<?php

namespace App\Domain\Inventory;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductSupplier;
use App\Models\ProductUnit;
use App\Models\StockDocument;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Barang masuk / keluar manual: draft → posted (ledger) → void (movement pembalik).
 */
class StockDocumentService
{
    public function __construct(private InventoryLedger $ledger) {}

    public function save(array $data, ?StockDocument $doc = null): StockDocument
    {
        return DB::transaction(function () use ($data, $doc) {
            if ($doc && $doc->status !== 'draft') {
                throw new InventoryException('Dokumen yang sudah diposting tidak dapat diubah. Batalkan lalu buat dokumen baru.');
            }

            $doc ??= new StockDocument(['direction' => $data['direction']]);
            $doc->fill([
                'direction' => $doc->direction ?? $data['direction'],
                'source' => $data['source'],
                'date' => TxDate::parse($data['date']),
                'warehouse_id' => $data['warehouse_id'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'extra_cost' => $doc->direction === 'in' ? ($data['extra_cost'] ?? 0) : 0,
                'notes' => $data['notes'] ?? null,
            ]);
            if (! $doc->exists) {
                $doc->number = NumberSequence::next($doc->direction === 'in' ? 'stock_in' : 'stock_out');
            }
            $doc->save();

            $doc->items()->delete();
            $lines = $this->buildLines($doc, $data['items']);
            foreach ($lines as $line) {
                $doc->items()->create($line);
            }
            $doc->update(['total' => $doc->direction === 'in' ? Dec::sum(array_column($lines, 'total_cost')) : 0]);

            return $doc->fresh('items');
        });
    }

    public function post(StockDocument $doc): StockDocument
    {
        return DB::transaction(function () use ($doc) {
            $doc = StockDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'draft') {
                throw new InventoryException('Dokumen ini sudah diposting atau dibatalkan.');
            }
            $doc->load('items.product');

            $inputs = $doc->items->map(fn ($item) => new MovementInput(
                productId: $item->product_id,
                warehouseId: $doc->warehouse_id,
                direction: $doc->direction,
                type: $doc->movementType(),
                qty: (string) $item->base_qty,
                unitCost: $doc->direction === 'in' ? (string) $item->unit_cost : null,
                date: $doc->date,
                reference: $doc,
                referenceNumber: $doc->number,
                reason: $doc->sourceLabel().($doc->notes ? ' — '.$doc->notes : ''),
                fixedTotalCost: $doc->direction === 'in' ? (string) $item->total_cost : null,
                serials: $item->serials ?: null,
            ))->all();

            $movements = $this->ledger->post($inputs);

            $total = '0';
            foreach ($doc->items as $i => $item) {
                $m = $movements[$i];
                if ($doc->direction === 'out') {
                    $item->update(['unit_cost' => $m->unit_cost, 'total_cost' => $m->total_cost]);
                }
                $total = Dec::add($total, $m->total_cost, 2);
                if ($doc->direction === 'in' && $doc->source === 'purchase') {
                    $this->recordPurchasePrice($item->product, (string) $item->unit_cost, $doc);
                }
            }

            $doc->forceFill(['status' => 'posted', 'posted_by' => Auth::id(), 'posted_at' => now(), 'total' => $total])->saveQuietly();
            app(AccountingPoster::class)->stockDocument($doc);
            AuditLogger::log('posted', $doc, ($doc->direction === 'in' ? 'Barang masuk ' : 'Barang keluar ').$doc->number.' diposting', null, ['total' => $total, 'items' => $doc->items->count()]);

            return $doc;
        });
    }

    public function void(StockDocument $doc, string $reason): StockDocument
    {
        return DB::transaction(function () use ($doc, $reason) {
            $doc = StockDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'posted') {
                throw new InventoryException('Hanya dokumen yang sudah diposting yang dapat dibatalkan.');
            }

            $movements = StockMovement::where('reference_type', $doc->getMorphClass())->where('reference_id', $doc->id)
                ->whereNull('reversal_of_id')->where('is_reversed', false)->orderBy('id')->get();
            foreach ($movements as $m) {
                $this->ledger->reverse($m, "Pembatalan {$doc->number}: {$reason}");
            }

            $doc->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            app(JournalService::class)->reverseFor($doc, $reason);
            AuditLogger::log('voided', $doc, "Dokumen {$doc->number} dibatalkan", ['status' => 'posted'], ['status' => 'void'], $reason);

            return $doc;
        });
    }

    /**
     * Hitung qty satuan dasar, alokasi biaya tambahan (proporsional nilai), dan HPP per unit.
     */
    private function buildLines(StockDocument $doc, array $items): array
    {
        $products = Product::whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        $lines = [];
        foreach ($items as $row) {
            $product = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
            $unitId = (int) ($row['unit_id'] ?? $product->base_unit_id);
            $conversion = $unitId === (int) $product->base_unit_id ? '1'
                : (string) (ProductUnit::where(['product_id' => $product->id, 'unit_id' => $unitId])->value('conversion') ?? throw new InventoryException("Satuan tidak terdaftar untuk {$product->name}."));
            $qty = Dec::round($row['qty'], 4);
            $baseQty = Dec::mul($qty, $conversion, 4);
            $price = $doc->direction === 'in' ? Dec::round($row['unit_price'] ?? 0, 4) : '0';
            $discount = $doc->direction === 'in' ? Dec::round($row['discount'] ?? 0, 2) : '0';
            $net = Dec::sub(Dec::mul($qty, $price, 4), $discount, 2);
            if (Dec::isNegative($net)) {
                throw new InventoryException("Diskon {$product->name} melebihi nilai barang.");
            }
            $lines[] = [
                'serials' => SerialTracker::normalize(is_string($row['serials'] ?? null) ? preg_split('/[\r\n,;]+/', $row['serials']) : ($row['serials'] ?? [])) ?: null,
                'product_id' => $product->id, 'unit_id' => $unitId, 'qty' => $qty, 'conversion' => $conversion, 'base_qty' => $baseQty,
                'unit_price' => $price, 'discount' => $discount, 'extra_cost' => '0', 'unit_cost' => '0', 'total_cost' => $net,
                'notes' => $row['notes'] ?? null,
            ];
        }

        if ($doc->direction === 'in') {
            $extra = Dec::round($doc->extra_cost, 2);
            $base = Dec::sum(array_column($lines, 'total_cost'));
            $byQty = Dec::isZero($base);
            $weightTotal = $byQty ? Dec::sum(array_column($lines, 'base_qty'), 4) : $base;
            $allocated = '0';
            foreach ($lines as $i => &$line) {
                $share = $i === array_key_last($lines)
                    ? Dec::sub($extra, $allocated, 2) // sisa ke baris terakhir agar total tepat
                    : Dec::div(Dec::mul($extra, $byQty ? $line['base_qty'] : $line['total_cost'], 6), $weightTotal, 2);
                $allocated = Dec::add($allocated, $share, 2);
                $line['extra_cost'] = $share;
                $line['total_cost'] = Dec::add($line['total_cost'], $share, 2);
                $line['unit_cost'] = Dec::div($line['total_cost'], $line['base_qty'], 4);
            }
            unset($line);
        }

        return $lines;
    }

    private function recordPurchasePrice(Product $product, string $unitCost, StockDocument $doc): void
    {
        $old = (string) $product->last_purchase_price;
        if (Dec::cmp($old, $unitCost) !== 0) {
            DB::table('products')->where('id', $product->id)->update(['last_purchase_price' => $unitCost]);
            ProductPriceHistory::create(['product_id' => $product->id, 'type' => 'purchase', 'old_price' => $old, 'new_price' => $unitCost, 'source' => $doc->number, 'changed_by' => Auth::id()]);
        }
        if ($doc->supplier_id) {
            ProductSupplier::updateOrCreate(['product_id' => $product->id, 'supplier_id' => $doc->supplier_id], ['last_price' => $unitCost]);
        }
    }
}
