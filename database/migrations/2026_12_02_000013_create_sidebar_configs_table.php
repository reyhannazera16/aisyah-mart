<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pengaturan sidebar oleh admin: area kerja tiap peran (kasir / back office) dan
 * menu yang disembunyikan / ditampilkan per peran, termasuk isi sidebar kasir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $t) {
            $t->string('area', 10)->default('admin')->after('description'); // admin (back office) | kasir
        });
        // nilai awal dari config/rbac.php
        foreach (config('rbac.roles', []) as $name => $def) {
            DB::table('roles')->where('name', $name)->update(['area' => $def['area'] ?? 'admin']);
        }

        Schema::create('sidebar_configs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->json('hidden')->nullable(); // kunci menu back office yang disembunyikan
            $t->json('kasir')->nullable();  // urutan menu sidebar kasir (null = bawaan)
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['business_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sidebar_configs');
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('area'));
    }
};
