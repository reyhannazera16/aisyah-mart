<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - realtime_events: jejak perubahan singkat (transaksi, stok, sesi kasir) yang dibaca semua layar
 *   setiap beberapa detik → web, kasir desktop & Android ikut berubah tanpa muat ulang.
 * - QRIS toko: isi (payload) QRIS statis disimpan di business_settings; tidak butuh tabel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('realtime_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('type', 40);
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('payload')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['business_id', 'id']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_events');
    }
};
