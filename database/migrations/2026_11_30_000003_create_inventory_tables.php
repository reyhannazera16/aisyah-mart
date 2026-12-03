<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory ledger & HPP engine.
 * - stock_movements: satu-satunya sumber perubahan stok (append-only; koreksi = movement pembalik).
 * - warehouse_stocks & products.stock_qty/stock_value: cache yang hanya diperbarui InventoryLedger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $t) {
            $t->boolean('is_transit')->default(false)->after('is_default'); // gudang virtual "dalam perjalanan" untuk transfer
        });

        Schema::table('products', function (Blueprint $t) {
            $t->decimal('stock_qty', 18, 4)->default(0)->after('current_cost');
            $t->decimal('stock_value', 18, 2)->default(0)->after('stock_qty');
        });

        Schema::create('warehouse_stocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->decimal('qty', 18, 4)->default(0);
            $t->decimal('min_stock', 18, 4)->default(0);
            $t->string('rack_location', 60)->nullable();
            $t->timestamp('last_movement_at')->nullable();
            $t->timestamps();
            $t->unique(['product_id', 'warehouse_id']);
            $t->index(['business_id', 'warehouse_id']);
        });

        // Dokumen barang masuk / keluar manual
        Schema::create('stock_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('direction', ['in', 'out']);
            $t->string('source', 30); // opening, purchase, customer_return, adjustment, production | internal_use, damaged, lost, supplier_return, adjustment
            $t->dateTime('date');
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->string('reference', 100)->nullable(); // no. faktur/surat jalan/dokumen asal
            $t->decimal('extra_cost', 18, 2)->default(0); // ongkir dll. dialokasikan ke HPP (barang masuk)
            $t->decimal('total', 18, 2)->default(0);
            $t->text('notes')->nullable();
            $t->enum('status', ['draft', 'posted', 'void'])->default('draft');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'direction', 'date']);
        });

        Schema::create('stock_document_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->decimal('base_qty', 18, 4);
            $t->decimal('unit_price', 18, 4)->default(0); // harga per satuan transaksi (barang masuk)
            $t->decimal('discount', 18, 2)->default(0);
            $t->decimal('extra_cost', 18, 2)->default(0); // alokasi biaya tambahan
            $t->decimal('unit_cost', 18, 4)->default(0); // HPP per satuan dasar (diisi saat posting)
            $t->decimal('total_cost', 18, 2)->default(0);
            $t->string('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->dateTime('date');
            $t->foreignId('from_warehouse_id')->constrained('warehouses');
            $t->foreignId('to_warehouse_id')->constrained('warehouses');
            // draft → requested → approved → in_transit → received → completed | rejected | cancelled
            $t->string('status', 20)->default('draft');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            foreach (['requested', 'approved', 'shipped', 'received', 'completed', 'cancelled'] as $step) {
                $t->foreignId("{$step}_by")->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp("{$step}_at")->nullable();
            }
            $t->string('cancel_reason')->nullable();
            $t->string('reconcile_note')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'status']);
        });

        Schema::create('stock_transfer_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty_requested', 18, 4);
            $t->decimal('qty_sent', 18, 4)->nullable();
            $t->decimal('qty_received', 18, 4)->nullable();
            $t->enum('discrepancy_action', ['none', 'write_off', 'return_to_source'])->default('none');
            $t->string('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('stock_opnames', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->dateTime('date');
            $t->foreignId('warehouse_id')->constrained();
            $t->string('status', 20)->default('draft'); // draft → submitted → approved | rejected
            $t->text('notes')->nullable();
            $t->decimal('total_difference_value', 18, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('reject_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('stock_opname_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_opname_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->decimal('system_qty', 18, 4); // snapshot stok sistem saat opname dibuat
            $t->decimal('physical_qty', 18, 4)->nullable();
            $t->decimal('difference', 18, 4)->default(0);
            $t->decimal('unit_cost', 18, 4)->default(0);
            $t->decimal('difference_value', 18, 2)->default(0);
            $t->string('notes')->nullable();
            $t->timestamps();
            $t->unique(['stock_opname_id', 'product_id']);
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->dateTime('date');
            $t->enum('direction', ['in', 'out']);
            $t->string('type', 30);
            $t->decimal('qty', 18, 4); // selalu positif, dalam satuan dasar
            $t->decimal('unit_cost', 18, 4)->default(0);
            $t->decimal('total_cost', 18, 2)->default(0);
            $t->boolean('affects_cost')->default(true); // false untuk perpindahan antar gudang
            $t->decimal('warehouse_qty_before', 18, 4);
            $t->decimal('warehouse_qty_after', 18, 4);
            $t->decimal('product_qty_after', 18, 4);
            $t->decimal('product_value_after', 18, 2);
            $t->decimal('avg_cost_after', 18, 4);
            $t->nullableMorphs('reference'); // dokumen sumber
            $t->string('reference_number', 60)->nullable();
            $t->foreignId('reversal_of_id')->nullable()->constrained('stock_movements');
            $t->boolean('is_reversed')->default(false);
            $t->string('reason')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['product_id', 'warehouse_id', 'id']);
            $t->index(['business_id', 'date']);
            $t->index(['business_id', 'type', 'date']);
        });

        Schema::create('inventory_cost_layers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('stock_movement_id')->constrained();
            $t->dateTime('date');
            $t->decimal('qty_in', 18, 4);
            $t->decimal('qty_remaining', 18, 4);
            $t->decimal('unit_cost', 18, 4);
            $t->timestamps();
            $t->index(['product_id', 'qty_remaining', 'date', 'id'], 'cost_layers_fifo');
        });

        Schema::create('stock_movement_layer_consumptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_movement_id')->constrained(indexName: 'smlc_movement_fk');
            $t->foreignId('inventory_cost_layer_id')->constrained(indexName: 'smlc_layer_fk');
            $t->decimal('qty', 18, 4);
            $t->decimal('unit_cost', 18, 4);
        });

        Schema::create('product_cost_histories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('stock_movement_id')->constrained();
            $t->string('method', 20);
            $t->decimal('qty_before', 18, 4);
            $t->decimal('cost_before', 18, 4);
            $t->decimal('qty_after', 18, 4);
            $t->decimal('cost_after', 18, 4);
            $t->decimal('value_after', 18, 2);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['product_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['product_cost_histories', 'stock_movement_layer_consumptions', 'inventory_cost_layers', 'stock_movements', 'stock_opname_items', 'stock_opnames',
            'stock_transfer_items', 'stock_transfers', 'stock_document_items', 'stock_documents', 'warehouse_stocks'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['stock_qty', 'stock_value']));
        Schema::table('warehouses', fn (Blueprint $t) => $t->dropColumn('is_transit'));
    }
};
