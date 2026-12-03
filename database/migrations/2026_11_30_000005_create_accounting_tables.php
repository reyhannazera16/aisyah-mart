<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: bagan akun, jurnal double-entry (append-only, koreksi via jurnal pembalik),
 * kategori biaya, dan voucher kas (biaya, pendapatan lain, transfer kas, saldo awal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('code', 20);
            $t->string('name');
            // asset, liability, equity, revenue, contra_revenue, cogs, expense, other_income, other_expense
            $t->string('type', 20);
            $t->enum('normal_balance', ['debit', 'credit']);
            $t->string('system_key', 40)->nullable(); // dipakai posting otomatis (cash, receivable, inventory, ...)
            $t->boolean('is_postable')->default(true); // false = akun induk/kelompok
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
            $t->unique(['business_id', 'system_key']);
        });

        Schema::table('cash_accounts', function (Blueprint $t) {
            $t->foreignId('account_id')->nullable()->after('type')->constrained('accounts')->nullOnDelete();
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->date('date');
            $t->string('description');
            $t->string('source', 40); // sale, sale_payment, sales_return, goods_receipt, supplier_payment, purchase_return, stock, pos, voucher, manual, reversal
            $t->nullableMorphs('reference');
            $t->string('reference_number', 60)->nullable();
            $t->decimal('total', 18, 2);
            $t->foreignId('reversal_of_id')->nullable()->constrained('journal_entries');
            $t->boolean('is_reversed')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'date']);
        });

        Schema::create('journal_entry_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained();
            $t->date('date');
            $t->decimal('debit', 18, 2)->default(0);
            $t->decimal('credit', 18, 2)->default(0);
            $t->string('memo')->nullable();
            $t->index(['account_id', 'date']);
            $t->index(['business_id', 'date']);
        });

        Schema::create('expense_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->foreignId('account_id')->constrained('accounts');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'name']);
        });

        Schema::create('cash_vouchers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('type', ['expense', 'income', 'transfer', 'opening']);
            $t->date('date');
            $t->foreignId('cash_account_id')->constrained();
            $t->foreignId('to_cash_account_id')->nullable()->constrained('cash_accounts');
            $t->foreignId('expense_category_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('account_id')->nullable()->constrained('accounts'); // akun lawan (biaya/pendapatan)
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('description');
            $t->string('reference', 100)->nullable();
            $t->string('status', 20)->default('posted'); // pending, posted, rejected, void
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('reject_reason')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'type', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_vouchers');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::table('cash_accounts', fn (Blueprint $t) => $t->dropConstrainedForeignId('account_id'));
        Schema::dropIfExists('accounts');
    }
};
