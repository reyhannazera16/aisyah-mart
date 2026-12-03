<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pelengkap keuangan (setara Beecloud): proyek, departemen & tag pada transaksi; transaksi berulang;
 * cek/giro masuk & keluar; rekonsiliasi bank; nota potong (kredit/debit) pelanggan & supplier.
 */
return new class extends Migration
{
    private const TAGGABLE = ['sales', 'sales_orders', 'cash_vouchers', 'journal_entries', 'purchase_orders'];

    public function up(): void
    {
        // ── Proyek, departemen, tag ──
        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->decimal('budget', 18, 2)->default(0);
            $t->string('status', 20)->default('active'); // active, done, cancelled
            $t->string('description')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->timestamps();
            $t->unique(['business_id', 'name']);
        });
        foreach (self::TAGGABLE as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
                $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
                $t->json('tags')->nullable();
            });
        }

        // ── Transaksi berulang ──
        Schema::create('recurring_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('kind', 20); // voucher (biaya/pendapatan/transfer), journal (jurnal umum)
            $t->json('template');
            $t->string('frequency', 20); // daily, weekly, monthly, yearly
            $t->unsignedSmallInteger('interval')->default(1);
            $t->date('start_date');
            $t->date('next_run');
            $t->date('end_date')->nullable();
            $t->unsignedInteger('max_runs')->nullable();
            $t->unsignedInteger('run_count')->default(0);
            $t->boolean('is_active')->default(true);
            $t->string('last_error')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['business_id', 'is_active', 'next_run']);
        });
        Schema::create('recurring_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('recurring_transaction_id')->constrained()->cascadeOnDelete();
            $t->date('scheduled_for');
            $t->string('status', 20); // success, failed
            $t->nullableMorphs('document');
            $t->string('document_number', 60)->nullable();
            $t->string('message')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['recurring_transaction_id', 'scheduled_for'], 'recurring_runs_sched_idx');
        });

        // ── Cek / giro ──
        Schema::create('giros', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('direction', ['in', 'out']); // in = diterima dari pelanggan, out = diberikan ke supplier
            $t->string('instrument', 10)->default('giro'); // giro, cek
            $t->string('giro_number', 60);
            $t->string('bank_name', 100)->nullable();
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->nullableMorphs('invoice'); // Sale / PurchaseInvoice yang dilunasi (opsional)
            $t->date('date');
            $t->date('due_date');
            $t->decimal('amount', 18, 2);
            $t->foreignId('cash_account_id')->nullable()->constrained(); // akun bank saat dicairkan
            $t->string('status', 20)->default('pending'); // pending, cleared, bounced, void
            $t->date('settled_date')->nullable();
            $t->string('notes')->nullable();
            $t->string('status_reason')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'status', 'due_date']);
        });

        // ── Rekonsiliasi bank ──
        Schema::create('bank_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('cash_account_id')->constrained();
            $t->date('statement_date');
            $t->decimal('statement_balance', 18, 2);
            $t->decimal('opening_balance', 18, 2)->default(0); // saldo rekonsiliasi sebelumnya
            $t->decimal('cleared_balance', 18, 2)->default(0);
            $t->string('status', 20)->default('draft'); // draft, completed
            $t->string('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->index(['business_id', 'cash_account_id', 'statement_date'], 'bank_recon_account_date_idx');
        });
        Schema::table('cash_transactions', function (Blueprint $t) {
            $t->foreignId('bank_reconciliation_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('reconciled_at')->nullable();
        });

        // ── Nota potong (kredit untuk pelanggan, debit untuk supplier) ──
        Schema::create('adjustment_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('party_type', ['customer', 'supplier']);
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->morphs('invoice');
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->foreignId('account_id')->constrained('accounts'); // lawan piutang/hutang
            $t->string('reason');
            $t->string('status', 20)->default('posted'); // posted, void
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
        });
        foreach (['sales', 'purchase_invoices'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('adjusted_amount', 18, 2)->default(0)->after('balance_due'));
        }
    }

    public function down(): void
    {
        foreach (['sales', 'purchase_invoices'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('adjusted_amount'));
        }
        Schema::dropIfExists('adjustment_notes');
        Schema::table('cash_transactions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('bank_reconciliation_id');
            $t->dropColumn('reconciled_at');
        });
        Schema::dropIfExists('bank_reconciliations');
        Schema::dropIfExists('giros');
        Schema::dropIfExists('recurring_runs');
        Schema::dropIfExists('recurring_transactions');
        foreach (self::TAGGABLE as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('project_id');
                $t->dropConstrainedForeignId('department_id');
                $t->dropColumn('tags');
            });
        }
        Schema::dropIfExists('tags');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('projects');
    }
};
