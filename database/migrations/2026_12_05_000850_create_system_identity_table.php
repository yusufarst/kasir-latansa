<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database identity (docs/09 §4): one row saying which app and instance this database belongs to and
 * whether it is `production` or `disposable`. Inserted by kasir:install, DemoSeeder and the test
 * harness, never by a migration, and never changed by the app: the trigger refuses any change of
 * app, instance_id, environment or created_at, and every DELETE and TRUNCATE. Only numbering_blocked
 * (the restore guard of docs/09 §8) may be updated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_identity', function (Blueprint $table) {
            $table->text('app')->default('kasir-latansa');
            $table->uuid('instance_id');
            $table->text('environment');
            $table->boolean('numbering_blocked')->default(false);
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE system_identity ADD CONSTRAINT system_identity_app_ck CHECK (app = 'kasir-latansa')");
        DB::statement("ALTER TABLE system_identity ADD CONSTRAINT system_identity_environment_ck CHECK (environment IN ('production', 'disposable'))");
        // A constant expression index: every row has the same key, so a second row is refused.
        DB::statement('CREATE UNIQUE INDEX system_identity_single_row ON system_identity ((true))');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION system_identity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.app IS DISTINCT FROM OLD.app
                        OR NEW.instance_id IS DISTINCT FROM OLD.instance_id
                        OR NEW.environment IS DISTINCT FROM OLD.environment
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                        RAISE EXCEPTION 'system_identity: app, instance_id, environment and created_at never change'
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'system_identity: % is not allowed', TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER system_identity_guard BEFORE UPDATE OR DELETE ON system_identity
                FOR EACH ROW EXECUTE FUNCTION system_identity_guard();
            CREATE TRIGGER system_identity_guard_truncate BEFORE TRUNCATE ON system_identity
                FOR EACH STATEMENT EXECUTE FUNCTION system_identity_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS system_identity; DROP FUNCTION IF EXISTS system_identity_guard();');
    }
};
