<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recovery bookkeeping (docs/09 §9): packages uploaded from a drive and the recovery requests the
 * ops worker validates and runs. Additive only; nothing here is read by the sale path.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per chunked upload into incoming/ (BKP-UPLOAD). The file's name on the server comes from
        // the uuid, never from the client; original_name is only shown. Chunks arrive in order, so the
        // server hashes as it goes and `complete` has nothing left to read.
        Schema::create('backup_uploads', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->uuid('client_uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('original_name', 120);
            $table->bigInteger('size');
            $table->integer('chunk_bytes');
            $table->integer('chunks_total');
            $table->integer('chunks_received')->default(0);
            $table->string('status', 10)->default('UPLOADING');
            $table->string('failure_reason', 30)->nullable();
            $table->jsonb('header')->nullable(); // the plain package header once checked: no business data
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('expires_at');
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("ALTER TABLE backup_uploads ADD CONSTRAINT backup_uploads_status_ck CHECK (status IN ('UPLOADING', 'COMPLETE', 'FAILED'))");
        DB::statement('ALTER TABLE backup_uploads ADD CONSTRAINT backup_uploads_size_ck CHECK (size > 0 AND chunk_bytes > 0 AND chunks_total > 0 AND chunks_received BETWEEN 0 AND chunks_total)');
        DB::statement("ALTER TABLE backup_uploads ADD CONSTRAINT backup_uploads_complete_ck CHECK (status <> 'COMPLETE' OR (chunks_received = chunks_total AND completed_at IS NOT NULL))");

        // One row per recovery request. `sealed_key` holds the package key pair sealed to the worker's own
        // public key for this one request (docs/09 §9 step 2); the worker clears it as soon as it is used,
        // and the check below keeps it from surviving any finished state.
        Schema::create('recovery_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('mode', 7);
            $table->string('status', 10)->default('QUEUED');
            $table->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('backup_run_id')->nullable()->constrained('backup_runs')->restrictOnDelete();
            $table->foreignId('backup_upload_id')->nullable()->constrained('backup_uploads')->restrictOnDelete();
            $table->char('key_id', 16)->nullable();
            $table->char('seal_id', 16)->nullable(); // which worker key the sealed key is for
            $table->binary('sealed_key')->nullable();
            $table->jsonb('summary')->nullable(); // what the package holds and what would be lost (docs/09 §9 step 3)
            $table->jsonb('result')->nullable();
            $table->string('step', 24)->nullable();
            $table->timestampTz('step_at')->nullable();
            $table->string('failure_reason', 30)->nullable();
            $table->string('failure_detail', 300)->nullable(); // short and sanitized
            $table->string('previous_database', 63)->nullable(); // kept after a restore, never dropped by the app
            $table->string('previous_files', 120)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('validated_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('expires_at');
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE recovery_requests ADD CONSTRAINT recovery_requests_mode_ck CHECK (mode IN ('drill', 'restore'))");
        DB::statement("ALTER TABLE recovery_requests ADD CONSTRAINT recovery_requests_status_ck CHECK (status IN ('QUEUED', 'VALIDATING', 'VALIDATED', 'CONFIRMED', 'RUNNING', 'COMPLETED', 'FAILED', 'CANCELLED', 'EXPIRED'))");
        DB::statement('ALTER TABLE recovery_requests ADD CONSTRAINT recovery_requests_source_ck CHECK (backup_run_id IS NULL OR backup_upload_id IS NULL)');
        DB::statement("ALTER TABLE recovery_requests ADD CONSTRAINT recovery_requests_key_ck CHECK (sealed_key IS NULL OR (status IN ('QUEUED', 'VALIDATING', 'VALIDATED', 'CONFIRMED', 'RUNNING') AND seal_id IS NOT NULL))");
        DB::statement("ALTER TABLE recovery_requests ADD CONSTRAINT recovery_requests_confirmed_ck CHECK (status NOT IN ('CONFIRMED', 'RUNNING') OR (confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL))");
        // One recovery request at a time: the second insert fails and the web app answers BACKUP_RUNNING.
        DB::statement("CREATE UNIQUE INDEX recovery_requests_one_active_uq ON recovery_requests ((true)) WHERE status IN ('QUEUED', 'VALIDATING', 'VALIDATED', 'CONFIRMED', 'RUNNING')");
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_requests');
        Schema::dropIfExists('backup_uploads');
    }
};
