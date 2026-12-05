<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shift cash (docs/03 §3.4, BR-09, VS6): append-only cash movements and blind counts, and a trigger
 * that keeps a CLOSED shift immutable (INV-06).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->smallInteger('seq');
            $table->bigInteger('counted_cash');
            $table->bigInteger('expected_cash');
            $table->jsonb('denominations')->nullable();
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shift_id', 'seq']);
        });
        DB::statement('ALTER TABLE shift_counts ADD CONSTRAINT shift_counts_cash_ck CHECK (counted_cash >= 0 AND counted_cash <= 999999999999 AND seq >= 1)');

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('direction', 3);
            $table->bigInteger('amount');
            $table->string('reason', 20);
            $table->string('note', 200)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('shift_id');
        });
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_direction_ck CHECK (direction IN ('in', 'out'))");
        DB::statement('ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_amount_ck CHECK (amount > 0 AND amount <= 999999999)');
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_reason_ck CHECK (reason IN ('tambah_modal', 'setor_owner', 'beli_keperluan', 'lainnya'))");
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_note_ck CHECK (reason <> 'lainnya' OR note IS NOT NULL)");

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER shift_counts_forbid_change BEFORE UPDATE OR DELETE ON shift_counts FOR EACH ROW EXECUTE FUNCTION forbid_change();
            CREATE TRIGGER shift_counts_forbid_truncate BEFORE TRUNCATE ON shift_counts FOR EACH STATEMENT EXECUTE FUNCTION forbid_change();
            CREATE TRIGGER cash_movements_forbid_change BEFORE UPDATE OR DELETE ON cash_movements FOR EACH ROW EXECUTE FUNCTION forbid_change();
            CREATE TRIGGER cash_movements_forbid_truncate BEFORE TRUNCATE ON cash_movements FOR EACH STATEMENT EXECUTE FUNCTION forbid_change();

            -- INV-06: a CLOSED shift never changes and is never deleted.
            CREATE OR REPLACE FUNCTION shifts_closed_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'CLOSED' THEN
                    RAISE EXCEPTION 'closed shift % is immutable', OLD.id USING ERRCODE = 'P0001';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;
            CREATE TRIGGER shifts_closed_immutable BEFORE UPDATE OR DELETE ON shifts FOR EACH ROW EXECUTE FUNCTION shifts_closed_immutable();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS shifts_closed_immutable ON shifts; DROP FUNCTION IF EXISTS shifts_closed_immutable();');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('shift_counts');
    }
};
