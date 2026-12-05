<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * docs/03-DATABASE.md §3.1. E-mail columns and password_reset_tokens are
 * removed from the starter kit: sign-in is by username and only an Owner
 * resets passwords.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->text('name');
            $table->text('username');
            $table->text('password');
            $table->text('role');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(true);
            $table->text('pin_hash')->nullable();
            $table->smallInteger('pin_failed_attempts')->default(0);
            $table->timestampTz('pin_locked_until')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestampTz('two_factor_confirmed_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestampTz('last_login_at')->nullable();
            $table->integer('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });

        DB::statement('CREATE UNIQUE INDEX users_username_lower_uq ON users (lower(username))');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_ck CHECK (role IN ('owner', 'admin', 'cashier'))");
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_username_ck CHECK (username ~ '^[a-z0-9._-]{3,30}$')");
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_name_ck CHECK (char_length(name) BETWEEN 1 AND 80)');

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
