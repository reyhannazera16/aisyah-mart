<?php

namespace App\Domain\Inventory;

use App\Domain\Support\Dec;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\Sale;

/**
 * Barang tukar wadah — gas LPG, air galon, dll.
 *
 *   Produk isi (mis. "Gas LPG 3kg") dihubungkan ke produk wadah kosong ("Tabung LPG 3kg kosong").
 *   Stok produk isi = wadah berisi di toko; stok produk wadah = wadah kosong di toko.
 *   Total wadah milik toko = isi + kosong, dan hanya berubah bila memang ada wadah yang dibeli/dijual/hilang.
 *
 *   Jual (tukar)       : isi −1 (penjualan biasa), kosong +1 (dari pembeli)
 *   Jual tanpa tukar   : isi −1, ditambah baris "harga wadah" — kosong tidak berubah (wadah ikut pembeli)
 *   Terima dari agen   : isi +N (pembelian biasa), kosong −N (diserahkan ke agen)
 *
 * Wadah dihitung jumlahnya saja: pertukaran dicatat bernilai Rp0 sehingga HPP & jurnal tidak terpengaruh.
 * Pembatalan penjualan/penerimaan ikut membalik pertukaran (movement merujuk dokumen yang sama).
 */
class ContainerSwap
{
    public function __construct(private InventoryLedger $ledger) {}

    /** Wadah kosong dari pembeli pada penjualan. $lines = baris hasil SaleService::calculate (sudah ada 'item'). */
    public function fromCustomer(Sale $sale, array $lines, int $warehouseId, \DateTimeInterface $date): void
    {
        $inputs = [];
        $items = [];
        foreach ($lines as $l) {
            if (empty($l['container_id']) || empty($l['swap']) || ! Dec::isPositive($l['base_qty'])) {
                continue;
            }
            $inputs[] = new MovementInput($l['container_id'], $warehouseId, 'in', 'container_in', $l['base_qty'], '0', date: $date, reference: $sale,
                referenceNumber: $sale->number, reason: "Tukar wadah: {$l['name']}", fixedTotalCost: '0');
            $items[] = [$l['item'], $l['base_qty']];
        }
        if ($inputs === []) {
            return;
        }
        $this->ledger->post($inputs);
        foreach ($items as [$item, $qty]) {
            $item->forceFill(['container_swapped' => $qty])->saveQuietly();
        }
    }

    /**
     * Wadah kosong yang diserahkan ke supplier/agen saat barang isi diterima.
     *
     * @param  iterable  $grItems  baris penerimaan (punya container_returned)
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    public function toSupplier(GoodsReceipt $gr, iterable $grItems, $products, string $supplierName, \DateTimeInterface $date): void
    {
        $inputs = [];
        foreach ($grItems as $item) {
            $product = $products[$item->product_id] ?? null;
            if (! $product?->container_product_id || ! Dec::isPositive((string) $item->container_returned)) {
                continue;
            }
            $inputs[] = new MovementInput($product->container_product_id, $gr->warehouse_id, 'out', 'container_out', (string) $item->container_returned, null, date: $date,
                reference: $gr, referenceNumber: $gr->number, reason: "Tukar wadah ke {$supplierName}: {$product->name}", fixedTotalCost: '0');
        }
        if ($inputs === []) {
            return;
        }
        try {
            $this->ledger->post($inputs);
        } catch (InventoryException $e) {
            throw new InventoryException($e->getMessage().' Kurangi isian "Wadah kosong diserahkan" bila sebagian barang diterima tanpa menukar wadah (misalnya membeli tabung baru).');
        }
    }
}
