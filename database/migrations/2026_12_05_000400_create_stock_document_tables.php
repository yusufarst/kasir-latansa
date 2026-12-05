<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock documents (docs/03 §3.5): receiving (TB), issue (BK) and count (SO) headers with their
 * receiving and issue lines. VS3 posts opening stock through receiving; the screens and the routes
 * arrive with VS4 and VS8, count lines with VS8.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->string('type', 2);
            $table->string('number', 40)->unique();
            $table->date('business_date');
            $table->string('status', 10);
            $table->string('source', 20)->default('manual');
            $table->string('supplier_name', 80)->nullable();
            $table->string('reference_no', 40)->nullable();
            $table->string('reason', 20)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('scope_category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();
            $table->index(['outlet_id', 'type', 'business_date']);
            $table->index(['outlet_id', 'status']);
        });
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_type_ck CHECK (type IN ('TB', 'BK', 'SO'))");
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_status_ck CHECK (status IN ('DRAFT', 'POSTED', 'CANCELLED'))");
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_source_ck CHECK (source IN ('manual', 'import', 'correction', 'quick_register'))");
        DB::statement("ALTER TABLE stock_documents ADD CONSTRAINT stock_documents_reason_ck CHECK (reason IS NULL OR reason IN ('dipakai', 'rusak', 'kedaluwarsa', 'hilang', 'sampel', 'lainnya'))");

        Schema::create('stock_document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_document_id')->constrained()->restrictOnDelete();
            $table->smallInteger('line_no');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('pack_id')->nullable()->constrained('product_packs')->restrictOnDelete();
            $table->string('pack_name', 20)->nullable();
            $table->bigInteger('factor_milli')->default(1000);
            $table->bigInteger('entered_qty_milli');
            $table->bigInteger('qty_milli');
            $table->bigInteger('unit_cost')->nullable();
            $table->bigInteger('value');
            $table->boolean('cost_missing')->default(false);
            $table->unique(['stock_document_id', 'line_no']);
        });
        DB::statement('ALTER TABLE stock_document_lines ADD CONSTRAINT stock_document_lines_qty_ck CHECK (entered_qty_milli > 0 AND qty_milli > 0 AND factor_milli >= 1000)');
        DB::statement('ALTER TABLE stock_document_lines ADD CONSTRAINT stock_document_lines_cost_ck CHECK (unit_cost IS NULL OR unit_cost >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_document_lines');
        Schema::dropIfExists('stock_documents');
    }
};
