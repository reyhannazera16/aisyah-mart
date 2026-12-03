<?php

namespace App\Domain\Inventory;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu baris pergerakan stok yang akan diposting ke ledger. qty selalu positif dalam satuan dasar.
 */
final class MovementInput
{
    public function __construct(
        public int $productId,
        public int $warehouseId,
        public string $direction,          // in | out
        public string $type,               // lihat StockMovement::TYPES
        public string $qty,
        public ?string $unitCost = null,   // wajib untuk 'in' yang memengaruhi HPP
        public bool $affectsCost = true,   // false = perpindahan antar gudang (HPP tetap)
        public ?\DateTimeInterface $date = null,
        public ?Model $reference = null,
        public ?string $referenceNumber = null,
        public ?string $reason = null,
        public ?string $fixedTotalCost = null, // keluar dengan nilai tertentu (mis. retur beli di harga asal)
        /** @internal dipakai reversal */
        public ?int $reversalOfId = null,
        /** nomor seri yang diisi pengguna (hanya untuk produk ber-nomor seri) */
        public ?array $serials = null,
    ) {}

    public static function in(int $productId, int $warehouseId, string $type, string $qty, string $unitCost, array $extra = []): self
    {
        return new self($productId, $warehouseId, 'in', $type, $qty, $unitCost, ...$extra);
    }

    public static function out(int $productId, int $warehouseId, string $type, string $qty, array $extra = []): self
    {
        return new self($productId, $warehouseId, 'out', $type, $qty, null, ...$extra);
    }
}
