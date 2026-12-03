<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pelengkap kasir (setara Bee POS): terminal kasir per cabang, transaksi tertunda (antrian),
 * kas masuk/keluar selama shift, poin member, transaksi offline yang disinkronkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Terminal kasir (perangkat/meja kasir per cabang) ──
        Schema::create('pos_terminals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('cash_account_id')->constrained();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });
        Schema::table('pos_sessions', function (Blueprint $t) {
            $t->foreignId('pos_terminal_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });

        // ── Transaksi ditunda (antrian) ──
        Schema::create('pos_held_carts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pos_session_id')->constrained()->cascadeOnDelete();
            $t->string('label', 60);
            $t->json('cart');
            $t->decimal('total', 18, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // ── Kas masuk / keluar selama shift (lewat voucher kas yang ditandai sesi) ──
        Schema::table('cash_vouchers', function (Blueprint $t) {
            $t->foreignId('pos_session_id')->nullable()->constrained()->nullOnDelete();
        });

        // ── Poin member ──
        Schema::table('customers', function (Blueprint $t) {
            $t->integer('points')->default(0);
        });
        Schema::table('sales', function (Blueprint $t) {
            $t->integer('points_earned')->default(0);
            $t->integer('points_redeemed')->default(0);
            $t->decimal('points_value', 18, 2)->default(0); // nilai rupiah poin yang dipakai (masuk diskon transaksi)
            $t->string('offline_id', 64)->nullable(); // transaksi dari mode offline kasir
            $t->timestamp('offline_at')->nullable();
            $t->unique(['business_id', 'offline_id']);
        });
        Schema::create('loyalty_points', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 20); // earn, redeem, reverse, adjust
            $t->integer('points'); // + bertambah, − berkurang
            $t->integer('balance_after');
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['customer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_points');
        Schema::table('sales', function (Blueprint $t) {
            $t->dropUnique(['business_id', 'offline_id']);
            $t->dropColumn(['points_earned', 'points_redeemed', 'points_value', 'offline_id', 'offline_at']);
        });
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('points'));
        Schema::table('cash_vouchers', fn (Blueprint $t) => $t->dropConstrainedForeignId('pos_session_id'));
        Schema::dropIfExists('pos_held_carts');
        Schema::table('pos_sessions', fn (Blueprint $t) => $t->dropConstrainedForeignId('pos_terminal_id'));
        Schema::dropIfExists('pos_terminals');
    }
};
