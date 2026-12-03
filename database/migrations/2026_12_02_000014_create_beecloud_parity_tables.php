<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penyelarasan dengan Beecloud (cek langsung app.bee.id 2 Des 2026):
 *  - shift sesi kasir & status terminal (terakhir download/upload) → Monitor & Rekap Kasir;
 *  - penerimaan/pembayaran banyak faktur sekaligus (payment_batches);
 *  - ukuran kertas label barcode/rak;
 *  - query data tersimpan (Query Lain-lain versi aman).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_sessions', function (Blueprint $t) {
            $t->unsignedTinyInteger('shift')->nullable()->after('number');
        });
        Schema::table('pos_terminals', function (Blueprint $t) {
            $t->dateTime('last_download_at')->nullable();
            $t->dateTime('last_upload_at')->nullable();
        });

        // shift lama: urutan sesi per terminal (atau per kasir bila tanpa terminal) dalam satu hari
        $counter = [];
        foreach (DB::table('pos_sessions')->orderBy('opened_at')->orderBy('id')->get(['id', 'business_id', 'pos_terminal_id', 'user_id', 'opened_at']) as $s) {
            $key = $s->business_id.'|'.($s->pos_terminal_id ? 't'.$s->pos_terminal_id : 'u'.$s->user_id).'|'.substr((string) $s->opened_at, 0, 10);
            $counter[$key] = ($counter[$key] ?? 0) + 1;
            DB::table('pos_sessions')->where('id', $s->id)->update(['shift' => min($counter[$key], 255)]);
        }

        Schema::create('payment_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->enum('type', ['receivable', 'payable']); // penerimaan piutang / pembayaran hutang
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('cash_account_id')->constrained();
            $t->date('date');
            $t->decimal('total', 18, 2)->default(0);
            $t->unsignedSmallInteger('invoice_count')->default(0);
            $t->string('reference', 100)->nullable();
            $t->string('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'type', 'date']);
        });
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->foreignId('payment_batch_id')->nullable()->after('sale_id')->constrained()->nullOnDelete();
        });
        Schema::table('supplier_payments', function (Blueprint $t) {
            $t->foreignId('payment_batch_id')->nullable()->after('purchase_invoice_id')->constrained()->nullOnDelete();
        });

        Schema::create('label_papers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 100);
            $t->enum('type', ['barcode', 'shelf'])->default('barcode'); // label barcode / label rak (harga)
            $t->decimal('label_width', 6, 1);  // mm per label
            $t->decimal('label_height', 6, 1); // mm per label
            $t->unsignedTinyInteger('columns')->default(1);
            $t->decimal('gap', 4, 1)->default(1);    // jarak antar label (mm)
            $t->decimal('margin', 4, 1)->default(1); // margin halaman (mm)
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('saved_queries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('dataset', 40);
            $t->json('definition');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_queries');
        Schema::dropIfExists('label_papers');
        Schema::table('supplier_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('payment_batch_id'));
        Schema::table('sale_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('payment_batch_id'));
        Schema::dropIfExists('payment_batches');
        Schema::table('pos_terminals', fn (Blueprint $t) => $t->dropColumn(['last_download_at', 'last_upload_at']));
        Schema::table('pos_sessions', fn (Blueprint $t) => $t->dropColumn('shift'));
    }
};
