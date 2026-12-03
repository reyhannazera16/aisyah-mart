<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saldo awal migrasi (mis. dari Beecloud): faktur piutang/hutang yang belum lunas dibawa sebagai dokumen "saldo awal".
 * Dokumen ini bisa dibayar & muncul di umur piutang/hutang, tetapi tidak dihitung sebagai penjualan/pembelian periode berjalan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->boolean('is_opening')->default(false)->after('status'));
        Schema::table('purchase_invoices', function (Blueprint $t) {
            $t->boolean('is_opening')->default(false)->after('status');
            $t->foreignId('goods_receipt_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $t) {
            $t->dropColumn('is_opening');
            $t->foreignId('goods_receipt_id')->nullable(false)->change();
        });
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('is_opening'));
    }
};
