<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: kas/bank dasar, pembelian (PO → penerimaan → faktur → bayar → retur),
 * penjualan & POS (sesi kasir, promo, pembayaran campuran/kredit), retur jual, resi & pelacakan.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- Kas & bank ----------
        Schema::create('cash_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->enum('type', ['cash', 'bank', 'ewallet']);
            $t->string('bank_name')->nullable();
            $t->string('account_number', 40)->nullable();
            $t->decimal('balance', 18, 2)->default(0); // cache, hanya diubah CashLedger
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'code']);
        });

        Schema::table('payment_methods', function (Blueprint $t) {
            $t->foreignId('cash_account_id')->nullable()->after('type')->constrained()->nullOnDelete();
        });

        Schema::create('cash_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('cash_account_id')->constrained();
            $t->dateTime('date');
            $t->enum('direction', ['in', 'out']);
            $t->string('type', 40); // sale, receivable_payment, purchase_payment, sales_refund, purchase_refund, pos_opening, ...
            $t->decimal('amount', 18, 2);
            $t->decimal('balance_after', 18, 2);
            $t->nullableMorphs('reference');
            $t->string('reference_number', 60)->nullable();
            $t->string('description')->nullable();
            $t->foreignId('reversal_of_id')->nullable()->constrained('cash_transactions');
            $t->boolean('is_reversed')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['cash_account_id', 'id']);
            $t->index(['business_id', 'date']);
        });

        // ---------- Promosi ----------
        Schema::create('promotions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('name');
            $t->enum('type', ['percent', 'amount', 'buy_x_get_y']);
            $t->decimal('value', 18, 2)->default(0);       // % atau Rp per unit
            $t->decimal('buy_qty', 18, 4)->nullable();      // beli X
            $t->decimal('free_qty', 18, 4)->nullable();     // gratis Y
            $t->decimal('min_qty', 18, 4)->default(1);
            $t->enum('scope', ['products', 'categories', 'all'])->default('products');
            $t->json('product_ids')->nullable();
            $t->json('category_ids')->nullable();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->unsignedSmallInteger('priority')->default(1);
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });

        // ---------- POS ----------
        Schema::create('pos_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('user_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('cash_account_id')->constrained();
            $t->dateTime('opened_at');
            $t->decimal('opening_cash', 18, 2)->default(0);
            $t->dateTime('closed_at')->nullable();
            $t->decimal('expected_cash', 18, 2)->nullable();
            $t->decimal('counted_cash', 18, 2)->nullable();
            $t->decimal('difference', 18, 2)->nullable();
            $t->text('closing_note')->nullable();
            $t->enum('status', ['open', 'closed'])->default('open');
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['user_id', 'status']);
        });

        // ---------- Penjualan ----------
        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('source', ['pos', 'invoice']);
            $t->dateTime('date');
            $t->date('due_date')->nullable();
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('pos_session_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('salesman_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('price_level_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('gross_amount', 18, 2)->default(0);    // Σ qty × harga
            $t->decimal('line_discount', 18, 2)->default(0);   // diskon baris + promo
            $t->decimal('discount_amount', 18, 2)->default(0); // diskon transaksi
            $t->decimal('net_amount', 18, 2)->default(0);      // penjualan bersih (DPP, tanpa pajak)
            $t->decimal('tax_amount', 18, 2)->default(0);      // PPN keluaran (kewajiban, bukan pendapatan)
            $t->decimal('rounding', 18, 2)->default(0);
            $t->decimal('total', 18, 2)->default(0);           // tagihan
            $t->decimal('paid_amount', 18, 2)->default(0);
            $t->decimal('change_amount', 18, 2)->default(0);
            $t->decimal('balance_due', 18, 2)->default(0);     // piutang
            $t->decimal('returned_amount', 18, 2)->default(0);
            $t->decimal('cogs_amount', 18, 2)->default(0);     // HPP
            $t->decimal('gross_profit', 18, 2)->default(0);
            $t->boolean('price_includes_tax')->default(false);
            $t->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid');
            $t->enum('status', ['posted', 'void'])->default('posted');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'date', 'status']);
            $t->index(['customer_id', 'payment_status']);
        });

        Schema::create('sale_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->decimal('base_qty', 18, 4);
            $t->decimal('unit_price', 18, 2);
            $t->decimal('discount', 18, 2)->default(0);        // diskon manual baris (Rp)
            $t->decimal('promo_discount', 18, 2)->default(0);
            $t->foreignId('promotion_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('subtotal', 18, 2);                    // setelah diskon, sebelum diskon transaksi
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0);
            $t->decimal('net_amount', 18, 2)->default(0);      // DPP setelah alokasi diskon transaksi
            $t->decimal('cogs', 18, 2)->default(0);
            $t->decimal('returned_qty', 18, 4)->default(0);    // dalam satuan dasar
            $t->timestamps();
        });

        Schema::create('sale_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $t->foreignId('payment_method_id')->constrained();
            $t->foreignId('cash_account_id')->nullable()->constrained()->nullOnDelete();
            $t->dateTime('date');
            $t->decimal('amount', 18, 2);
            $t->string('reference', 100)->nullable();
            $t->enum('kind', ['sale', 'receivable'])->default('sale'); // dibayar saat transaksi / pelunasan piutang
            $t->boolean('is_void')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('sales_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('sale_id')->constrained();
            $t->dateTime('date');
            $t->string('reason');
            $t->enum('settlement', ['refund', 'reduce_receivable']);
            $t->foreignId('cash_account_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('net_amount', 18, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0);
            $t->decimal('total', 18, 2)->default(0);
            $t->decimal('cogs_amount', 18, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('sales_return_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sales_return_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sale_item_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty', 18, 4); // satuan dasar
            $t->enum('condition', ['good', 'damaged']);
            $t->decimal('net_amount', 18, 2);
            $t->decimal('tax_amount', 18, 2);
            $t->decimal('cogs', 18, 2);
            $t->timestamps();
        });

        // ---------- Resi ----------
        Schema::create('receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $t->string('status', 30); // draft, waiting_payment, paid, processing, packed, shipped, completed, cancelled, returned
            $t->string('courier', 60)->nullable();
            $t->string('tracking_number', 80)->nullable();
            $t->string('recipient_name')->nullable();
            $t->string('recipient_phone', 30)->nullable();
            $t->text('shipping_address')->nullable();
            $t->string('token', 40)->unique(); // isi QR, tidak dapat ditebak
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('receipt_status_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receipt_id')->constrained()->cascadeOnDelete();
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->string('note')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        // ---------- Pembelian ----------
        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->date('date');
            $t->date('expected_date')->nullable();
            $t->decimal('subtotal', 18, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0);
            $t->decimal('total', 18, 2)->default(0);
            // draft → approved → partial → received → closed | cancelled
            $t->string('status', 20)->default('draft');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('purchase_order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->decimal('unit_price', 18, 4);
            $t->decimal('discount', 18, 2)->default(0);
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->decimal('subtotal', 18, 2);
            $t->decimal('received_qty', 18, 4)->default(0); // dalam satuan PO
            $t->timestamps();
        });

        Schema::create('goods_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('purchase_order_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->dateTime('date');
            $t->string('supplier_delivery_number', 60)->nullable();
            $t->decimal('extra_cost', 18, 2)->default(0);
            $t->text('notes')->nullable();
            $t->enum('status', ['posted', 'void'])->default('posted');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('goods_receipt_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_order_item_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('qty', 18, 4);
            $t->decimal('conversion', 18, 4)->default(1);
            $t->decimal('base_qty', 18, 4);
            $t->decimal('unit_price', 18, 4);
            $t->decimal('discount', 18, 2)->default(0);
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->decimal('extra_cost', 18, 2)->default(0);
            $t->decimal('unit_cost', 18, 4)->default(0); // HPP per satuan dasar
            $t->decimal('total_cost', 18, 2)->default(0);
            $t->decimal('returned_qty', 18, 4)->default(0); // satuan dasar
            $t->timestamps();
        });

        Schema::create('purchase_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->string('supplier_invoice_number', 60)->nullable();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('goods_receipt_id')->constrained();
            $t->date('date');
            $t->date('due_date')->nullable();
            $t->decimal('subtotal', 18, 2)->default(0);
            $t->decimal('extra_cost', 18, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0); // PPN masukan
            $t->decimal('total', 18, 2)->default(0);
            $t->decimal('paid_amount', 18, 2)->default(0);
            $t->decimal('returned_amount', 18, 2)->default(0);
            $t->decimal('balance_due', 18, 2)->default(0);
            $t->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid');
            $t->enum('status', ['posted', 'void'])->default('posted');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['supplier_id', 'payment_status']);
        });

        Schema::create('purchase_invoice_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_invoice_id')->constrained()->cascadeOnDelete();
            $t->foreignId('goods_receipt_item_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty', 18, 4);
            $t->decimal('unit_price', 18, 4);
            $t->decimal('discount', 18, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0);
            $t->decimal('subtotal', 18, 2);
            $t->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('purchase_invoice_id')->constrained();
            $t->foreignId('cash_account_id')->constrained();
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->string('reference', 100)->nullable();
            $t->string('notes')->nullable();
            $t->boolean('is_void')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('purchase_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->foreignId('purchase_invoice_id')->constrained();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->dateTime('date');
            $t->string('reason');
            $t->enum('settlement', ['reduce_payable', 'refund']);
            $t->foreignId('cash_account_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('subtotal', 18, 2)->default(0);
            $t->decimal('tax_amount', 18, 2)->default(0);
            $t->decimal('total', 18, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });

        Schema::create('purchase_return_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $t->foreignId('goods_receipt_item_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->decimal('qty', 18, 4); // satuan dasar
            $t->decimal('unit_cost', 18, 4);
            $t->decimal('amount', 18, 2);
            $t->decimal('tax_amount', 18, 2);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['purchase_return_items', 'purchase_returns', 'supplier_payments', 'purchase_invoice_items', 'purchase_invoices', 'goods_receipt_items', 'goods_receipts',
            'purchase_order_items', 'purchase_orders', 'receipt_status_logs', 'receipts', 'sales_return_items', 'sales_returns', 'sale_payments', 'sale_items', 'sales',
            'pos_sessions', 'promotions', 'cash_transactions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('payment_methods', fn (Blueprint $t) => $t->dropConstrainedForeignId('cash_account_id'));
        Schema::dropIfExists('cash_accounts');
    }
};
