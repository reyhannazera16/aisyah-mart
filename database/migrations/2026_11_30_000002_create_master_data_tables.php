<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 60);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('product_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('product_categories')->nullOnDelete();
            $t->string('code', 30)->nullable();
            $t->string('name');
            $t->string('description')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'name']);
        });

        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'name']);
        });

        Schema::create('price_levels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 60);
            $t->boolean('is_default')->default(false);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('channels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->string('phone', 30)->nullable();
            $t->string('address')->nullable();
            $t->boolean('is_salesman')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('payment_methods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->enum('type', ['cash', 'bank_transfer', 'qris', 'card', 'ewallet', 'credit', 'other']);
            $t->boolean('requires_reference')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });

        foreach (['suppliers', 'customers'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->foreignId('business_id')->constrained()->cascadeOnDelete();
                $t->string('code', 30);
                $t->string('name');
                $t->string('contact_person')->nullable();
                $t->string('phone', 30)->nullable();
                $t->string('email')->nullable();
                $t->string('address')->nullable();
                $t->string('city')->nullable();
                $t->string('tax_number', 40)->nullable();
                $t->enum('term_type', ['cash', 'credit'])->default('cash');
                $t->unsignedSmallInteger('term_days')->default(0);
                $t->decimal('credit_limit', 18, 2)->default(0);
                $t->boolean('is_taxable')->default(false);
                $t->boolean('price_includes_tax')->default(false);
                if ($table === 'customers') {
                    $t->foreignId('price_level_id')->nullable()->constrained()->nullOnDelete();
                    $t->foreignId('salesman_id')->nullable()->constrained('employees')->nullOnDelete();
                } else {
                    $t->string('bank_name')->nullable();
                    $t->string('bank_account_number', 40)->nullable();
                    $t->string('bank_account_name')->nullable();
                }
                $t->text('notes')->nullable();
                $t->boolean('is_active')->default(true);
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->softDeletes();
                $t->unique(['business_id', 'code']);
                $t->index(['business_id', 'name']);
            });
        }

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('products')->cascadeOnDelete();
            $t->string('sku', 60);
            $t->string('name');
            $t->string('variant_name')->nullable();
            $t->enum('type', ['goods', 'service', 'bundle', 'raw_material'])->default('goods');
            $t->foreignId('category_id')->nullable()->constrained('product_categories')->nullOnDelete();
            $t->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('base_unit_id')->constrained('units');
            $t->text('description')->nullable();
            $t->string('image_path')->nullable();
            $t->decimal('last_purchase_price', 18, 4)->default(0);
            $t->decimal('current_cost', 18, 4)->default(0);
            $t->decimal('selling_price', 18, 2)->default(0);
            $t->decimal('min_stock', 18, 4)->default(0);
            $t->decimal('max_stock', 18, 4)->default(0);
            $t->string('rack_location', 60)->nullable();
            $t->boolean('track_stock')->default(true);
            $t->boolean('is_purchasable')->default(true);
            $t->boolean('is_sellable')->default(true);
            $t->boolean('show_in_pos')->default(true);
            $t->boolean('use_serial')->default(false);
            $t->boolean('has_variants')->default(false);
            $t->decimal('purchase_tax_rate', 5, 2)->default(0);
            $t->decimal('sales_tax_rate', 5, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'sku']);
            $t->index(['business_id', 'name']);
            $t->index(['business_id', 'category_id']);
        });

        // Multi satuan: setiap baris = 1 satuan dengan konversi ke satuan dasar dan barcode sendiri
        Schema::create('product_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('unit_id')->constrained('units');
            $t->decimal('conversion', 18, 4)->default(1);
            $t->string('barcode', 60)->nullable();
            $t->decimal('selling_price', 18, 2)->default(0);
            $t->boolean('is_base')->default(false);
            $t->boolean('is_default_purchase')->default(false);
            $t->boolean('is_default_sale')->default(false);
            $t->timestamps();
            $t->unique(['product_id', 'unit_id']);
            $t->index('barcode');
        });

        Schema::create('product_prices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_unit_id')->constrained()->cascadeOnDelete();
            $t->foreignId('price_level_id')->constrained()->cascadeOnDelete();
            $t->decimal('min_qty', 18, 4)->default(1);
            $t->decimal('price', 18, 2);
            $t->decimal('discount', 18, 2)->default(0);
            $t->timestamps();
            $t->unique(['product_unit_id', 'price_level_id', 'min_qty'], 'product_prices_unique');
        });

        Schema::create('product_bundle_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bundle_id')->constrained('products')->cascadeOnDelete();
            $t->foreignId('component_id')->constrained('products');
            $t->decimal('qty', 18, 4);
            $t->timestamps();
            $t->unique(['bundle_id', 'component_id']);
        });

        Schema::create('product_suppliers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $t->string('supplier_sku', 60)->nullable();
            $t->decimal('last_price', 18, 4)->default(0);
            $t->unsignedSmallInteger('lead_time_days')->default(0);
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
            $t->unique(['product_id', 'supplier_id']);
        });

        Schema::create('product_price_histories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->enum('type', ['purchase', 'selling']);
            $t->decimal('old_price', 18, 4)->nullable();
            $t->decimal('new_price', 18, 4);
            $t->string('source')->nullable();
            $t->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['product_id', 'type', 'created_at']);
        });

        Schema::create('attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->morphs('attachable');
            $t->string('original_name');
            $t->string('path');
            $t->string('mime', 100);
            $t->unsignedBigInteger('size');
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['attachments', 'product_price_histories', 'product_suppliers', 'product_bundle_items', 'product_prices', 'product_units', 'products', 'customers', 'suppliers', 'payment_methods', 'employees', 'channels', 'price_levels', 'brands', 'product_categories', 'units'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
