<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bukti transaksi (foto/gambar nota, struk, bukti transfer, dll.) beserta hasil deteksi otomatis,
 * pemeriksaan konsistensi, konfirmasi manusia, dan tautan ke transaksi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_proofs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('number', 40);
            $t->string('original_name');
            $t->string('original_path');
            $t->string('original_mime', 100);
            $t->unsignedBigInteger('original_size');
            $t->string('image_path')->nullable();        // JPEG ternormalisasi (orientasi benar, diperkecil) untuk tampilan & AI
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->char('sha256', 64);                         // file asli → deteksi upload ganda
            $t->char('dhash', 16)->nullable();              // hash visual → deteksi foto ulang nota yang sama
            $t->string('status', 20)->default('pending');   // pending, processing, needs_review, detected, confirmed, manual, failed, rejected
            // hasil deteksi (setelah konfirmasi berisi nilai final)
            $t->string('doc_type', 30)->nullable();
            $t->string('merchant')->nullable();             // toko/supplier/pengirim/penerima
            $t->date('doc_date')->nullable();
            $t->string('doc_time', 8)->nullable();
            $t->string('reference', 100)->nullable();       // no. nota/faktur/referensi transfer
            $t->decimal('subtotal', 18, 2)->nullable();
            $t->decimal('discount', 18, 2)->nullable();
            $t->decimal('tax', 18, 2)->nullable();
            $t->decimal('total', 18, 2)->nullable();
            $t->string('payment_method', 40)->nullable();
            $t->string('direction', 10)->nullable();        // in (uang masuk) / out (uang keluar)
            $t->json('items')->nullable();
            $t->unsignedTinyInteger('confidence')->nullable();
            $t->json('issues')->nullable();                 // hasil pemeriksaan: [{code, level, message}]
            $t->json('raw')->nullable();                    // jawaban AI apa adanya (untuk audit)
            $t->string('model', 60)->nullable();
            $t->timestamp('detected_at')->nullable();
            $t->text('error')->nullable();
            $t->date('proof_date');                         // tanggal untuk rekap harian (tanggal dokumen, atau tanggal upload)
            $t->nullableMorphs('proofable');                // transaksi yang dibuktikan
            $t->timestamp('linked_at')->nullable();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->string('notes')->nullable();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'number']);
            $t->index(['business_id', 'proof_date']);
            $t->index(['business_id', 'status']);
            $t->index(['business_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_proofs');
    }
};
