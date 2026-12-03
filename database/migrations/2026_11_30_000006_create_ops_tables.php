<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 — operasional: log backup (terenkripsi, retensi, uji restore) dan indeks tambahan untuk laporan.
 * Tabel backups bersifat sistem (seluruh database), tidak per bisnis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backups', function (Blueprint $t) {
            $t->id();
            $t->string('filename');
            $t->string('disk', 40)->default('local');
            $t->unsignedBigInteger('size')->default(0);
            $t->string('checksum', 64)->nullable(); // sha256 file terenkripsi
            $t->string('status', 20)->default('running'); // running, success, failed, pruned
            $t->string('trigger', 20)->default('manual'); // manual, scheduled, pre_restore
            $t->unsignedInteger('tables')->default(0);
            $t->unsignedBigInteger('rows')->default(0);
            $t->json('manifest')->nullable(); // jumlah baris per tabel → pembanding saat uji restore
            $t->unsignedInteger('duration_ms')->default(0);
            $t->text('error')->nullable();
            $t->string('verify_status', 20)->nullable(); // passed, failed
            $t->text('verify_message')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });

        Schema::table('sale_payments', fn (Blueprint $t) => $t->index(['business_id', 'date'], 'sp_business_date'));
        Schema::table('purchase_invoices', fn (Blueprint $t) => $t->index(['business_id', 'date', 'status'], 'pi_business_date'));
        Schema::table('sales_returns', fn (Blueprint $t) => $t->index(['business_id', 'date'], 'sr_business_date'));
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->index(['business_id', 'date', 'status'], 'gr_business_date'));
        Schema::table('audit_logs', fn (Blueprint $t) => $t->index(['event', 'created_at'], 'audit_event_created'));
    }

    public function down(): void
    {
        Schema::table('audit_logs', fn (Blueprint $t) => $t->dropIndex('audit_event_created'));
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->dropIndex('gr_business_date'));
        Schema::table('sales_returns', fn (Blueprint $t) => $t->dropIndex('sr_business_date'));
        Schema::table('purchase_invoices', fn (Blueprint $t) => $t->dropIndex('pi_business_date'));
        Schema::table('sale_payments', fn (Blueprint $t) => $t->dropIndex('sp_business_date'));
        Schema::dropIfExists('backups');
    }
};
