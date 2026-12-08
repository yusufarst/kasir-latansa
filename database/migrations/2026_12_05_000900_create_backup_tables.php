<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backup and recovery bookkeeping (docs/09 §6, §7, §11): the owner's public backup key, one row per
 * backup run, the browser-side transfer stages, the ops worker's event log and its heartbeat.
 * Additive only; nothing here is read by the sale path.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Only the public half of the key pair is kept (docs/09 §6.2): never the code or secret key.
        Schema::create('backup_keys', function (Blueprint $table) {
            $table->id();
            $table->char('key_id', 16)->unique();
            $table->binary('public_key');
            $table->binary('salt');
            $table->integer('opslimit');
            $table->bigInteger('memlimit');
            $table->boolean('active')->default(false);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('CREATE UNIQUE INDEX backup_keys_one_active_uq ON backup_keys (active) WHERE active');

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 16);
            $table->string('status', 10)->default('QUEUED');
            $table->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->char('key_id', 16)->nullable(); // set when the run starts; a NO_KEY failure has none
            $table->string('file_name', 120)->nullable();
            $table->bigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->jsonb('info')->nullable(); // counts, numbering high-water marks, versions (docs/09 §9 step 3)
            $table->string('failure_reason', 30)->nullable();
            $table->string('failure_detail', 300)->nullable(); // short and sanitized: no password, no credentials
            $table->timestampTz('queued_at')->useCurrent();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('pruned_at')->nullable();
            $table->index(['status', 'kind', 'finished_at']);
        });
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_kind_ck CHECK (kind IN ('daily', 'manual', 'pre-migration', 'pre-recovery'))");
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_status_ck CHECK (status IN ('QUEUED', 'RUNNING', 'VERIFIED', 'FAILED', 'PRUNED'))");
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_sha_ck CHECK (sha256 IS NULL OR sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_verified_ck CHECK (status NOT IN ('VERIFIED', 'PRUNED') OR (file_name IS NOT NULL AND size IS NOT NULL AND sha256 IS NOT NULL))");

        // Written by the web app (docs/09 §7); one row per stage of one transfer attempt.
        Schema::create('backup_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_run_id')->constrained('backup_runs')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('method', 8);
            $table->string('stage', 20);
            $table->char('sha256', 64)->nullable();
            $table->string('drive_label', 60)->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['backup_run_id', 'id']);
            $table->index(['stage', 'created_at']);
        });
        DB::statement("ALTER TABLE backup_transfers ADD CONSTRAINT backup_transfers_method_ck CHECK (method IN ('FSA', 'DOWNLOAD', 'CHECK'))");
        DB::statement("ALTER TABLE backup_transfers ADD CONSTRAINT backup_transfers_stage_ck CHECK (stage IN ('STARTED', 'FILE_VERIFIED', 'TRANSFER_FAILED', 'EXTERNAL_CONFIRMED'))");

        // The ops worker's event log: what happened and when, never a secret.
        Schema::create('ops_events', function (Blueprint $table) {
            $table->id();
            $table->timestampTz('at')->useCurrent();
            $table->string('kind', 40);
            $table->foreignId('backup_run_id')->nullable()->constrained('backup_runs')->restrictOnDelete();
            $table->jsonb('detail')->nullable();
            $table->index(['kind', 'at']);
        });

        Schema::create('ops_status', function (Blueprint $table) {
            $table->smallInteger('id')->primary();
            $table->timestampTz('last_heartbeat_at')->nullable();
            $table->string('worker_version', 40)->nullable();
            $table->bigInteger('backups_free_bytes')->nullable();
            $table->bigInteger('backups_total_bytes')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
        });
        DB::statement('ALTER TABLE ops_status ADD CONSTRAINT ops_status_single_ck CHECK (id = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_status');
        Schema::dropIfExists('ops_events');
        Schema::dropIfExists('backup_transfers');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_keys');
    }
};
