<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KASIR-GAP-002 (docs/03 stock_documents, BR-18). Additive only: an issue document (BK) can point at the
 * receipt (TB) it reverses (`batal_penerimaan`, a whole receipt cancelled at its own values) or returns
 * goods of (`retur_pemasok`). The reason check is widened by replacing the constraint with a larger one;
 * no row changes. A receipt is cancelled at most once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_documents', function (Blueprint $table) {
            $table->foreignId('source_document_id')->nullable()->constrained('stock_documents')->restrictOnDelete();
            $table->index('source_document_id');
        });
        DB::statement('ALTER TABLE stock_documents DROP CONSTRAINT stock_documents_reason_ck');
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_reason_ck CHECK (reason IS NULL OR reason IN ('dipakai', 'rusak', 'kedaluwarsa', 'hilang', 'sampel', 'lainnya', 'retur_pemasok', 'batal_penerimaan'))");
        // Only a BK of these two reasons names a source document, and both always do.
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_source_document_ck CHECK (
            CASE WHEN reason IN ('retur_pemasok', 'batal_penerimaan') THEN type = 'BK' AND source_document_id IS NOT NULL ELSE source_document_id IS NULL END)");
        DB::statement("CREATE UNIQUE INDEX stock_documents_receipt_cancel_uq ON stock_documents (source_document_id) WHERE reason = 'batal_penerimaan'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_documents_receipt_cancel_uq');
        DB::statement('ALTER TABLE stock_documents DROP CONSTRAINT IF EXISTS stock_documents_source_document_ck');
        DB::statement('ALTER TABLE stock_documents DROP CONSTRAINT stock_documents_reason_ck');
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_reason_ck CHECK (reason IS NULL OR reason IN ('dipakai', 'rusak', 'kedaluwarsa', 'hilang', 'sampel', 'lainnya'))");
        Schema::table('stock_documents', function (Blueprint $table) {
            $table->dropForeign(['source_document_id']);
            $table->dropColumn('source_document_id');
        });
    }
};
