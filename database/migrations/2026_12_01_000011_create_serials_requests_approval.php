<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor seri per unit, permintaan barang antar gudang, persetujuan Sales Order.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Nomor seri ──
        Schema::create('product_serials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('serial', 100);
            $t->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete(); // gudang saat ini (null = sudah keluar)
            $t->string('status', 20)->default('in_stock'); // in_stock, out
            $t->decimal('unit_cost', 18, 4)->default(0);
            $t->boolean('is_generated')->default(false); // dibuat otomatis oleh sistem
            $t->nullableMorphs('last_reference');
            $t->string('last_reference_number', 60)->nullable();
            $t->string('last_type', 40)->nullable();
            $t->timestamp('first_in_at')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'product_id', 'serial']);
            $t->index(['product_id', 'warehouse_id', 'status']);
            $t->index(['business_id', 'serial']);
        });
        Schema::create('serial_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_serial_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_movement_id')->constrained()->cascadeOnDelete();
            $t->enum('direction', ['in', 'out']);
            $t->foreignId('warehouse_id')->constrained();
            $t->string('type', 40);
            $t->nullableMorphs('reference');
            $t->string('reference_number', 60)->nullable();
            $t->dateTime('date');
            $t->timestamp('created_at')->useCurrent();
            $t->index('stock_movement_id');
        });
        Schema::table('stock_document_items', fn (Blueprint $t) => $t->json('serials')->nullable());

        // ── Permintaan barang antar gudang ──
        Schema::create('stock_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->date('date');
            $t->date('needed_date')->nullable();
            $t->foreignId('warehouse_id')->constrained(); // gudang/cabang yang meminta (tujuan)
            $t->foreignId('source_warehouse_id')->nullable()->constrained('warehouses'); // gudang pemasok (ditetapkan saat disetujui)
            $t->string('status', 20)->default('draft'); // draft, submitted, approved, rejected, fulfilled, cancelled
            $t->string('notes')->nullable();
            $t->string('reject_reason')->nullable();
            $t->foreignId('stock_transfer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'status']);
        });
        Schema::create('stock_request_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_request_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty', 18, 4);
            $t->decimal('approved_qty', 18, 4)->nullable();
            $t->string('notes')->nullable();
        });

        // ── Persetujuan Sales Order ──
        Schema::table('sales_orders', function (Blueprint $t) {
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('approval_reason')->nullable(); // kenapa butuh persetujuan
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('approved_by');
            $t->dropColumn(['approved_at', 'approval_reason']);
        });
        Schema::dropIfExists('stock_request_items');
        Schema::dropIfExists('stock_requests');
        Schema::table('stock_document_items', fn (Blueprint $t) => $t->dropColumn('serials'));
        Schema::dropIfExists('serial_movements');
        Schema::dropIfExists('product_serials');
    }
};
