<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('legal_name')->nullable();
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('tax_number', 40)->nullable();
            $t->string('logo_path')->nullable();
            $t->string('currency', 3)->default('IDR');
            $t->enum('costing_method', ['moving_average', 'fifo'])->default('moving_average');
            $t->timestamp('costing_locked_at')->nullable();
            $t->date('locked_until')->nullable();
            $t->timestamps();
        });

        Schema::create('business_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('key', 100);
            $t->json('value')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'key']);
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->string('address')->nullable();
            $t->string('phone', 30)->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->string('address')->nullable();
            $t->string('pic_name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_default')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['business_id', 'code']);
        });

        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('business_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $t->foreignId('branch_id')->nullable()->after('business_id')->constrained()->nullOnDelete();
            $t->string('phone', 30)->nullable()->after('email');
            $t->boolean('is_active')->default(true)->after('password');
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->text('two_factor_recovery_codes')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->unsignedInteger('failed_login_count')->default(0);
            $t->timestamp('locked_until')->nullable();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name', 50)->unique();
            $t->string('label');
            $t->string('description')->nullable();
            $t->boolean('is_system')->default(true);
            $t->timestamps();
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->string('module', 50);
            $t->string('label');
            $t->timestamps();
        });

        Schema::create('role_user', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'user_id']);
        });

        Schema::create('permission_role', function (Blueprint $t) {
            $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->primary(['permission_id', 'role_id']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('event', 60);
            $t->string('auditable_type')->nullable();
            $t->unsignedBigInteger('auditable_id')->nullable();
            $t->string('description')->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('reason')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 500)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['auditable_type', 'auditable_id']);
            $t->index(['business_id', 'created_at']);
            $t->index(['event']);
        });

        Schema::create('number_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('type', 40);
            $t->string('prefix', 20);
            $t->string('period', 10)->default('');
            $t->unsignedInteger('last_number')->default(0);
            $t->timestamps();
            $t->unique(['business_id', 'type', 'period']);
        });

        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('key', 100);
            $t->string('route', 191);
            $t->string('request_hash', 64);
            $t->unsignedSmallInteger('response_status')->nullable();
            $t->longText('response_body')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('number_sequences');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('business_id');
            $t->dropConstrainedForeignId('branch_id');
            $t->dropColumn(['phone', 'is_active', 'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_recovery_codes', 'last_login_at', 'last_login_ip', 'failed_login_count', 'locked_until']);
        });
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('business_settings');
        Schema::dropIfExists('businesses');
    }
};
