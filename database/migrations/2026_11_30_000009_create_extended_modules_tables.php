<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul lanjutan (setara Beecloud): uang muka, penawaran → sales order → pengiriman (DO),
 * permintaan pembelian, produksi/BOM, aset tetap & penyusutan, konsinyasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Uang muka pelanggan & supplier ──
        Schema::create('down_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('party_type', ['customer', 'supplier']);
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->decimal('applied_amount', 18, 2)->default(0);
            $t->foreignId('cash_account_id')->constrained();
            $t->string('reference', 100)->nullable();
            $t->string('notes')->nullable();
            $t->string('status', 20)->default('open'); // open, used, void
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'party_type', 'status']);
        });
        Schema::create('down_payment_applications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('down_payment_id')->constrained()->cascadeOnDelete();
            $t->morphs('applicable'); // Sale / PurchaseInvoice
            $t->decimal('amount', 18, 2);
            $t->date('date');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // ── Penawaran & Sales Order ──
        Schema::create('sales_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('kind', ['quotation', 'order']);
            $t->foreignId('quotation_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('salesman_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->date('date');
            $t->date('valid_until')->nullable();   // penawaran
            $t->date('expected_date')->nullable(); // sales order: rencana kirim
            $t->decimal('subtotal', 18, 2)->default(0);
            $t->decimal('discount_amount', 18, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0);
            $t->decimal('total', 18, 2)->default(0);
            // penawaran: draft, sent, accepted, rejected · SO: open, partial, delivered, closed, cancelled
            $t->string('status', 20);
            $t->text('notes')->nullable();
            $t->text('terms')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'kind', 'status']);
        });
        Schema::create('sales_order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sales_order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->decimal('unit_price', 18, 2);
            $t->decimal('discount', 18, 2)->default(0);
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->decimal('subtotal', 18, 2);
            $t->decimal('delivered_qty', 18, 4)->default(0); // dalam satuan baris
            $t->timestamps();
        });

        // ── Pengiriman (Delivery Order) ──
        Schema::create('deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('sales_order_id')->constrained();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->dateTime('date');
            $t->string('ship_to')->nullable();
            $t->string('courier', 60)->nullable();
            $t->string('tracking_number', 80)->nullable();
            $t->decimal('cost_amount', 18, 2)->default(0); // HPP barang terkirim
            $t->string('status', 20)->default('posted'); // posted, invoiced, void
            $t->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });
        Schema::create('delivery_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sales_order_item_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->decimal('base_qty', 18, 4);
            $t->decimal('cogs', 18, 2)->default(0);
            $t->timestamps();
        });
        Schema::table('sales', function (Blueprint $t) {
            $t->foreignId('delivery_id')->nullable()->after('pos_session_id')->constrained()->nullOnDelete();
            $t->foreignId('sales_order_id')->nullable()->after('delivery_id')->constrained()->nullOnDelete();
        });

        // ── Permintaan Pembelian ──
        Schema::create('purchase_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->date('date');
            $t->date('needed_date')->nullable();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('status', 20)->default('draft'); // draft, submitted, approved, ordered, partial, rejected, cancelled
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('reject_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });
        Schema::create('purchase_request_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_request_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete(); // saran supplier
            $t->decimal('ordered_qty', 18, 4)->default(0);
            $t->string('notes')->nullable();
            $t->timestamps();
        });
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->foreignId('purchase_request_id')->nullable()->after('warehouse_id')->constrained()->nullOnDelete());

        // ── Produksi / BOM ──
        Schema::create('boms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('name');
            $t->foreignId('product_id')->constrained(); // barang jadi
            $t->decimal('output_qty', 18, 4)->default(1); // hasil per 1 resep (satuan dasar)
            $t->decimal('overhead_cost', 18, 2)->default(0); // biaya tenaga/overhead per resep
            $t->text('notes')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });
        Schema::create('bom_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained(); // bahan
            $t->decimal('qty', 18, 4); // per resep, satuan dasar
            $t->timestamps();
        });
        Schema::create('productions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('bom_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->dateTime('date');
            $t->decimal('batches', 18, 4); // jumlah resep
            $t->decimal('output_qty', 18, 4); // hasil (satuan dasar)
            $t->decimal('material_cost', 18, 2)->default(0);
            $t->decimal('overhead_cost', 18, 2)->default(0);
            $t->decimal('total_cost', 18, 2)->default(0);
            $t->decimal('unit_cost', 18, 4)->default(0);
            $t->string('status', 20)->default('draft'); // draft, posted, void
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });
        Schema::create('production_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('production_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty', 18, 4); // satuan dasar
            $t->decimal('cost', 18, 2)->default(0);
            $t->timestamps();
        });

        // ── Aset tetap ──
        Schema::create('fixed_assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('name');
            $t->string('category', 60)->nullable();
            $t->string('location', 100)->nullable();
            $t->date('acquisition_date');
            $t->decimal('cost', 18, 2);
            $t->decimal('residual_value', 18, 2)->default(0);
            $t->unsignedSmallInteger('useful_life_months');
            $t->date('depreciation_start');
            $t->decimal('accumulated_depreciation', 18, 2)->default(0);
            $t->string('acquisition', 20)->default('cash'); // cash (dibeli & dibayar), payable (hutang), opening (saldo awal, jurnal baru), existing (sudah ada di saldo awal impor)
            $t->foreignId('cash_account_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('active'); // active, disposed
            $t->date('disposed_at')->nullable();
            $t->decimal('disposal_proceeds', 18, 2)->nullable();
            $t->string('disposal_note')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });
        Schema::create('fixed_asset_depreciations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fixed_asset_id')->constrained()->cascadeOnDelete();
            $t->char('period', 7); // YYYY-MM
            $t->decimal('amount', 18, 2);
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['fixed_asset_id', 'period']);
        });

        // ── Konsinyasi (barang titipan dari supplier) ──
        Schema::table('products', fn (Blueprint $t) => $t->foreignId('consignor_id')->nullable()->after('brand_id')->constrained('suppliers')->nullOnDelete());
        Schema::create('consignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('type', ['receipt', 'return', 'settlement']);
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('warehouse_id')->nullable()->constrained();
            $t->date('date');
            $t->date('period_from')->nullable(); // settlement
            $t->date('period_to')->nullable();
            $t->decimal('total', 18, 2)->default(0);
            $t->foreignId('purchase_invoice_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('posted'); // posted, void
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });
        Schema::create('consignment_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('consignment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty', 18, 4); // satuan dasar
            $t->decimal('unit_cost', 18, 4); // harga titip
            $t->decimal('total', 18, 2);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consignment_items');
        Schema::dropIfExists('consignments');
        Schema::table('products', fn (Blueprint $t) => $t->dropConstrainedForeignId('consignor_id'));
        Schema::dropIfExists('fixed_asset_depreciations');
        Schema::dropIfExists('fixed_assets');
        Schema::dropIfExists('production_items');
        Schema::dropIfExists('productions');
        Schema::dropIfExists('bom_items');
        Schema::dropIfExists('boms');
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropConstrainedForeignId('purchase_request_id'));
        Schema::dropIfExists('purchase_request_items');
        Schema::dropIfExists('purchase_requests');
        Schema::table('sales', function (Blueprint $t) {
            $t->dropConstrainedForeignId('sales_order_id');
            $t->dropConstrainedForeignId('delivery_id');
        });
        Schema::dropIfExists('delivery_items');
        Schema::dropIfExists('deliveries');
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('down_payment_applications');
        Schema::dropIfExists('down_payments');
    }
};
