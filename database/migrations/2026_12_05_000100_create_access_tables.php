<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VS1 access (docs/03 §3.1, §3.2, §3.6): outlets and assignments, the append-only audit log,
 * idempotency keys, and the database-level timeouts of docs/03 §10.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlets', function (Blueprint $table) {
            $table->id();
            $table->text('code')->unique();
            $table->text('name');
            $table->text('address')->nullable();
            $table->text('phone')->nullable();
            $table->text('receipt_header')->nullable();
            $table->text('receipt_footer')->nullable();
            $table->boolean('allow_negative_stock')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE outlets ADD CONSTRAINT outlets_code_ck CHECK (code ~ '^[A-Z0-9]{2,6}$')");
        DB::statement('ALTER TABLE outlets ADD CONSTRAINT outlets_name_ck CHECK (char_length(name) BETWEEN 1 AND 80)');
        DB::statement('ALTER TABLE outlets ADD CONSTRAINT outlets_receipt_ck CHECK (char_length(coalesce(receipt_header, \'\')) <= 200 AND char_length(coalesce(receipt_footer, \'\')) <= 200)');

        Schema::create('user_outlets', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->primary(['user_id', 'outlet_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('last_outlet_id')->nullable()->after('remember_token')->constrained('outlets')->restrictOnDelete();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->text('event');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('approver_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('subject_label')->nullable();
            $table->jsonb('data')->default('{}');
            $table->ipAddress('ip')->nullable();
            $table->text('user_agent')->nullable();
            $table->index('occurred_at');
            $table->index(['event', 'occurred_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['user_id', 'occurred_at']);
        });
        DB::statement('ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_ua_ck CHECK (char_length(coalesce(user_agent, \'\')) <= 200)');

        // Append-only tables (INV-10): UPDATE, DELETE and TRUNCATE raise. Later slices attach the same
        // function to stock_movements, cash_movements and shift_counts.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'append-only table %: % is not allowed', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER audit_logs_forbid_change BEFORE UPDATE OR DELETE ON audit_logs
                FOR EACH ROW EXECUTE FUNCTION forbid_change();
            CREATE TRIGGER audit_logs_forbid_truncate BEFORE TRUNCATE ON audit_logs
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_change();
            SQL);

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->uuid('key')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('action');
            $table->char('payload_hash', 64);
            $table->text('result_type')->nullable();
            $table->unsignedBigInteger('result_id')->nullable();
            $table->jsonb('response')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['user_id', 'created_at']);
        });

        // Safety net under the per-transaction limits of docs/03 §5 (applies to new connections). Only the
        // database owner may set them: under the production roles (docs/09 §2) the owner is kasir_recovery,
        // not kasir_owner, so this is skipped there and DatabaseRoles::bootstrapSql() sets the same values.
        DB::unprepared(<<<'SQL'
            DO $$ BEGIN
                IF pg_has_role(current_user, (SELECT datdba FROM pg_database WHERE datname = current_database()), 'USAGE') THEN
                    EXECUTE format('ALTER DATABASE %I SET statement_timeout = %L', current_database(), '30s');
                    EXECUTE format('ALTER DATABASE %I SET idle_in_transaction_session_timeout = %L', current_database(), '60s');
                END IF;
            END $$;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        DB::unprepared('DROP TABLE IF EXISTS audit_logs; DROP FUNCTION IF EXISTS forbid_change();');
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_outlet_id'));
        Schema::dropIfExists('user_outlets');
        Schema::dropIfExists('outlets');
    }
};
