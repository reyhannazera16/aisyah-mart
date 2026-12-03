<?php

namespace App\Domain\Inventory;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\Bom;
use App\Models\Product;
use App\Models\Production;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Produksi berbasis resep (BOM): bahan keluar dari stok (HPP rata-rata), barang jadi masuk dengan
 * HPP per unit = (nilai bahan + biaya overhead) ÷ jumlah hasil.
 */
class ProductionService
{
    public function __construct(private InventoryLedger $ledger, private JournalService $journal) {}

    public function saveBom(array $data, ?Bom $bom = null): Bom
    {
        return DB::transaction(function () use ($data, $bom) {
            $product = Product::findOrFail($data['product_id']);
            if (! $product->track_stock || $product->has_variants) {
                throw new InventoryException('Barang jadi harus produk yang dilacak stoknya.');
            }
            if (empty($data['items'])) {
                throw new InventoryException('Tambahkan bahan resep.');
            }
            $bom ??= new Bom(['code' => NumberSequence::next('bom', periodic: false)]);
            $bom->fill(['name' => $data['name'], 'product_id' => $product->id, 'output_qty' => Dec::round($data['output_qty'], 4),
                'overhead_cost' => Dec::round($data['overhead_cost'] ?? 0, 2), 'notes' => $data['notes'] ?? null, 'is_active' => $data['is_active'] ?? true]);
            if (! Dec::isPositive($bom->output_qty)) {
                throw new InventoryException('Jumlah hasil per resep harus lebih dari 0.');
            }
            $bom->save();
            $bom->items()->delete();
            foreach ($data['items'] as $row) {
                if ((int) $row['product_id'] === $product->id) {
                    throw new InventoryException('Barang jadi tidak boleh menjadi bahannya sendiri.');
                }
                if (! Dec::isPositive((string) $row['qty'])) {
                    throw new InventoryException('Qty bahan harus lebih dari 0.');
                }
                $bom->items()->create(['product_id' => $row['product_id'], 'qty' => Dec::round($row['qty'], 4)]);
            }
            AuditLogger::log('updated', $bom, "Resep {$bom->code} {$bom->name} disimpan");

            return $bom->fresh('items');
        });
    }

    public function create(array $data): Production
    {
        return DB::transaction(function () use ($data) {
            $bom = Bom::with('items')->findOrFail($data['bom_id']);
            if (! $bom->is_active) {
                throw new InventoryException('Resep ini nonaktif.');
            }
            $batches = Dec::round($data['batches'], 4);
            if (! Dec::isPositive($batches)) {
                throw new InventoryException('Jumlah resep harus lebih dari 0.');
            }
            $p = Production::create([
                'number' => NumberSequence::next('production'), 'bom_id' => $bom->id, 'product_id' => $bom->product_id, 'warehouse_id' => $data['warehouse_id'],
                'date' => TxDate::parse($data['date']), 'batches' => $batches, 'output_qty' => Dec::mul($bom->output_qty, $batches, 4),
                'overhead_cost' => Dec::mul($bom->overhead_cost, $batches, 2), 'status' => 'draft', 'notes' => $data['notes'] ?? null,
            ]);
            foreach ($bom->items as $i) {
                $p->items()->create(['product_id' => $i->product_id, 'qty' => Dec::mul($i->qty, $batches, 4)]);
            }
            AuditLogger::log('created', $p, "Produksi {$p->number} dibuat ({$bom->name} × ".rtrim(rtrim($batches, '0'), '.').')');

            return empty($data['post']) ? $p->fresh('items') : $this->post($p);
        });
    }

    public function post(Production $p): Production
    {
        return DB::transaction(function () use ($p) {
            $p = Production::whereKey($p->id)->lockForUpdate()->with(['items.product', 'product'])->firstOrFail();
            if ($p->status !== 'draft') {
                throw new InventoryException('Produksi ini sudah diproses.');
            }
            $inputs = $p->items->map(fn ($i) => new MovementInput($i->product_id, $p->warehouse_id, 'out', 'production_use', (string) $i->qty, null,
                date: $p->date, reference: $p, referenceNumber: $p->number, reason: "Bahan untuk {$p->product->name}"))->all();
            $material = '0';
            foreach ($this->ledger->post($inputs) as $k => $m) {
                $p->items[$k]->update(['cost' => $m->total_cost]);
                $material = Dec::add($material, $m->total_cost, 2);
            }
            $total = Dec::add($material, $p->overhead_cost, 2);
            $unit = Dec::div($total, $p->output_qty, 4);
            $this->ledger->post([new MovementInput($p->product_id, $p->warehouse_id, 'in', 'production', (string) $p->output_qty, $unit,
                date: $p->date, reference: $p, referenceNumber: $p->number, reason: 'Hasil produksi')]);
            $p->forceFill(['material_cost' => $material, 'total_cost' => $total, 'unit_cost' => $unit, 'status' => 'posted'])->saveQuietly();
            app(AccountingPoster::class)->production($p);
            AuditLogger::log('posted', $p, "Produksi {$p->number} selesai: ".rtrim(rtrim((string) $p->output_qty, '0'), '.')." {$p->product->name}, HPP/unit Rp".number_format((float) $unit, 0, ',', '.'));

            return $p->fresh('items');
        });
    }

    public function void(Production $p, string $reason): Production
    {
        return DB::transaction(function () use ($p, $reason) {
            $p = Production::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if ($p->status === 'void') {
                throw new InventoryException('Produksi ini sudah dibatalkan.');
            }
            if ($p->status === 'posted') {
                // balik hasil dulu (stok barang jadi harus masih ada), lalu kembalikan bahan
                foreach (StockMovement::where('reference_type', $p->getMorphClass())->where('reference_id', $p->id)->whereNull('reversal_of_id')->where('is_reversed', false)->orderByDesc('id')->get() as $m) {
                    $this->ledger->reverse($m, "Batal {$p->number}: {$reason}");
                }
                $this->journal->reverseFor($p, $reason);
            }
            $p->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            AuditLogger::log('voided', $p, "Produksi {$p->number} dibatalkan", null, null, $reason);

            return $p;
        });
    }
}
