<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Barang tukar wadah (gas LPG, galon): produk isi dihubungkan ke produk "wadah kosong".
 * Jual dengan tukar → wadah kosong +1; terima dari agen → wadah kosong −(yang ditukar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->foreignId('container_product_id')->nullable()->after('track_stock')->constrained('products')->nullOnDelete();
        });
        Schema::table('sale_items', function (Blueprint $t) {
            // baris "harga tabung/galon" saat pembeli tidak membawa wadah kosong (tidak mengurangi stok wadah kosong)
            $t->foreignId('container_for_id')->nullable()->after('product_id')->constrained('products')->nullOnDelete();
            $t->decimal('container_swapped', 18, 4)->default(0)->after('returned_qty');
        });
        Schema::table('goods_receipt_items', function (Blueprint $t) {
            $t->decimal('container_returned', 18, 4)->default(0)->after('returned_qty');
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipt_items', fn (Blueprint $t) => $t->dropColumn('container_returned'));
        Schema::table('sale_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('container_for_id');
            $t->dropColumn('container_swapped');
        });
        Schema::table('products', fn (Blueprint $t) => $t->dropConstrainedForeignId('container_product_id'));
    }
};
