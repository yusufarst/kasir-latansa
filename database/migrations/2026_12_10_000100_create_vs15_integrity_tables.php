<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VS15 data integrity (docs/03 §3.9, §7; docs/09 §8, §9). Additive only:
 *
 * - `number_floors`: the highest document number known to be issued per printed prefix (type, outlet
 *   CODE, business date). document_sequences counts per outlet id; a number is printed with the outlet
 *   code, so an outlet re-created with the same code (a new id) or a changed code must never print a
 *   number again. Every allocation raises the floor in the same transaction and starts above it. Filled
 *   from document_sequences for the outlets that exist.
 * - `system_identity.generation`: a random id of this copy of the data. A recovery gives the database it
 *   restores a new one before the switch, so the switch and its undo can prove which database is live (the
 *   restored copy and the previous one share the instance id). The app role cannot write it (its UPDATE
 *   right is numbering_blocked only).
 * - `product_imports`: one row per successful product import with the SHA-256 of its normalized rows; the
 *   unique fingerprint refuses the same content twice, also between two imports racing each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_floors', function (Blueprint $table) {
            $table->string('doc_type', 4);
            $table->text('outlet_code');
            $table->date('business_date');
            $table->integer('last_no');
            $table->timestampTz('updated_at')->useCurrent();
            $table->primary(['doc_type', 'outlet_code', 'business_date']);
        });
        DB::statement("ALTER TABLE number_floors ADD CONSTRAINT number_floors_type_ck CHECK (doc_type IN ('SALE', 'RT', 'TB', 'BK', 'SO'))");
        // 0: the row exists (an allocation holds it locked) and nothing was printed yet.
        DB::statement('ALTER TABLE number_floors ADD CONSTRAINT number_floors_no_ck CHECK (last_no >= 0)');
        DB::statement('ALTER TABLE number_floors ADD CONSTRAINT number_floors_code_ck CHECK (outlet_code = upper(outlet_code) AND char_length(outlet_code) BETWEEN 1 AND 16)');
        DB::statement(<<<'SQL'
            INSERT INTO number_floors (doc_type, outlet_code, business_date, last_no)
            SELECT s.doc_type, upper(o.code), s.business_date, max(s.last_no)
            FROM document_sequences s JOIN outlets o ON o.id = s.outlet_id
            GROUP BY s.doc_type, upper(o.code), s.business_date
            ON CONFLICT (doc_type, outlet_code, business_date) DO UPDATE SET last_no = GREATEST(number_floors.last_no, EXCLUDED.last_no)
            SQL);

        // Every database gets a generation of its own now; a recovery gives the database it restores a new one.
        DB::statement('ALTER TABLE system_identity ADD COLUMN generation uuid NOT NULL DEFAULT gen_random_uuid()');

        Schema::create('product_imports', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64)->unique();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->integer('rows');
            $table->integer('products');
            $table->string('document_number', 40)->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE product_imports ADD CONSTRAINT product_imports_fingerprint_ck CHECK (fingerprint ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('product_imports');
        Schema::dropIfExists('number_floors');
        Schema::table('system_identity', fn (Blueprint $table) => $table->dropColumn('generation'));
    }
};
