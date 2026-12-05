<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Approvals (docs/03 §3.6, BR-25, C-17): single-use tokens bound to an action, its binds, the
 * requester and the outlet. Only the SHA-256 of the token is stored; it is consumed with a
 * conditional UPDATE in step (d) of the lock order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->string('action', 40);
            $table->jsonb('binds');
            $table->char('binds_hash', 64);
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['requester_id', 'created_at']);
        });
        DB::statement('ALTER TABLE approvals ADD CONSTRAINT approvals_distinct_ck CHECK (requester_id <> approver_id)');
        DB::statement('ALTER TABLE approvals ADD CONSTRAINT approvals_expiry_ck CHECK (expires_at > created_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('approvals');
    }
};
