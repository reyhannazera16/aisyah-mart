<?php

namespace App\Domain\Sales;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Audit\AuditLogger;
use App\Domain\Finance\CashLedger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Inventory\MovementInput;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Retur penjualan berdasarkan transaksi asli.
 * - Nilai retur = porsi DPP & PPN baris asli (termasuk diskon yang dulu diberikan).
 * - Barang layak jual masuk lagi ke stok di HPP asal transaksi (bukan HPP saat ini).
 * - Penyelesaian: kembalikan uang (kas keluar) atau kurangi piutang.
 */
class SalesReturnService
{
    public function __construct(private InventoryLedger $ledger, private CashLedger $cash, private ReceiptService $receipts) {}

    /**
     * @param  array{date?:string, reason:string, settlement:string, cash_account_id?:int, items: list<array{sale_item_id:int, qty:string, condition:string}>}  $data  qty dalam satuan transaksi
     */
    public function create(Sale $sale, array $data): SalesReturn
    {
        return DB::transaction(function () use ($sale, $data) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status !== 'posted') {
                throw new InventoryException('Transaksi yang dibatalkan tidak dapat diretur.');
            }
            $sale->load('items.product');
            $items = $sale->items->keyBy('id');

            $return = SalesReturn::create([
                'number' => NumberSequence::next('sales_return'), 'sale_id' => $sale->id, 'date' => now(), 'reason' => $data['reason'],
                'settlement' => $data['settlement'], 'cash_account_id' => $data['cash_account_id'] ?? null,
            ]);

            $net = '0';
            $tax = '0';
            $cogs = '0';
            $inputs = [];
            foreach ($data['items'] as $row) {
                $item = $items[$row['sale_item_id']] ?? throw new InventoryException('Barang tidak ada di transaksi ini.');
                $baseQty = Dec::mul($row['qty'], $item->conversion, 4);
                if (! Dec::isPositive($baseQty)) {
                    continue;
                }
                $remaining = Dec::sub($item->base_qty, $item->returned_qty);
                if (Dec::cmp($baseQty, $remaining) > 0) {
                    throw new InventoryException("Qty retur {$item->product->name} melebihi qty yang dapat diretur.");
                }
                $ratio = Dec::div($baseQty, $item->base_qty, 10);
                $lineNet = Dec::mul($item->net_amount, $ratio, 2);
                $lineTax = Dec::mul($item->tax_amount, $ratio, 2);
                $lineCogs = Dec::mul($item->cogs, $ratio, 2);
                $return->items()->create(['sale_item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => $baseQty, 'condition' => $row['condition'],
                    'net_amount' => $lineNet, 'tax_amount' => $lineTax, 'cogs' => $lineCogs]);
                $item->update(['returned_qty' => Dec::add($item->returned_qty, $baseQty)]);
                $net = Dec::add($net, $lineNet, 2);
                $tax = Dec::add($tax, $lineTax, 2);
                $cogs = Dec::add($cogs, $lineCogs, 2);

                if ($row['condition'] === 'good') {
                    foreach ($this->componentsWithCost($sale, $item, $baseQty) as [$pid, $qty, $unitCost]) {
                        $inputs[] = new MovementInput($pid, $sale->warehouse_id, 'in', 'customer_return', $qty, $unitCost, reference: $return, referenceNumber: $return->number, reason: "Retur dari {$sale->number}: {$data['reason']}");
                    }
                }
            }
            if (! Dec::isPositive(Dec::add($net, $tax, 2)) && $inputs === []) {
                throw new InventoryException('Isi qty barang yang diretur.');
            }
            $this->ledger->post($inputs);

            $total = Dec::add($net, $tax, 2);
            if ($data['settlement'] === 'reduce_receivable') {
                if (Dec::cmp($total, $sale->balance_due) > 0) {
                    throw new InventoryException('Nilai retur melebihi sisa piutang. Pilih pengembalian uang.');
                }
                $sale->balance_due = Dec::sub($sale->balance_due, $total, 2);
            } else {
                $refundable = Dec::sub($sale->paid_amount, $sale->returned_amount, 2);
                if (Dec::cmp($total, $refundable) > 0) {
                    throw new InventoryException('Nilai retur melebihi jumlah yang sudah dibayar. Pilih kurangi piutang.');
                }
                $account = $data['cash_account_id'] ?? throw new InventoryException('Pilih akun kas untuk pengembalian uang.');
                $this->cash->record((int) $account, 'out', 'sales_refund', $total, $return, $return->number, "Refund retur {$sale->number}");
            }
            $sale->returned_amount = Dec::add($sale->returned_amount, $total, 2);
            if (Dec::isZero($sale->balance_due)) {
                $sale->payment_status = 'paid';
            }
            $sale->saveQuietly();

            $return->forceFill(['net_amount' => $net, 'tax_amount' => $tax, 'total' => $total, 'cogs_amount' => $cogs])->saveQuietly();
            app(AccountingPoster::class)->salesReturn($return);
            $fully = $sale->items()->whereColumn('returned_qty', '<', 'base_qty')->doesntExist();
            if ($fully) {
                $this->receipts->autoAdvance($sale, 'returned', $data['reason'], force: true);
            }
            AuditLogger::log('posted', $return, "Retur penjualan {$return->number} untuk {$sale->number}", null, ['total' => $total, 'cogs' => $cogs], $data['reason']);

            return $return;
        });
    }

    /** @return list<array{0:int,1:string,2:string}> [produk, qty, HPP/unit asal] */
    private function componentsWithCost(Sale $sale, $item, string $baseQty): array
    {
        $product = $item->product;
        $costOf = fn (int $pid) => (string) (StockMovement::where('reference_type', $sale->getMorphClass())->where('reference_id', $sale->id)
            ->where('product_id', $pid)->where('type', 'sale')->value('unit_cost') ?? $product->current_cost);

        if ($product->type === 'bundle') {
            return $product->bundleItems()->with('component')->get()->filter(fn ($b) => $b->component?->track_stock)
                ->map(fn ($b) => [$b->component_id, Dec::mul($baseQty, $b->qty, 4), $costOf($b->component_id)])->values()->all();
        }
        if (! $product->track_stock || $product->type === 'service') {
            return [];
        }

        return [[$product->id, $baseQty, Dec::div($item->cogs, $item->base_qty, 4)]];
    }
}
