<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Count lines of SO documents (docs/03 §3.5, BR-16): the counted quantity with the system quantity
 * at the latest upsert, and the delta and value applied when the count is posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->bigInteger('counted_qty_milli');
            $table->bigInteger('system_qty_milli');
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('counted_at');
            $table->integer('version')->default(1);
            $table->bigInteger('delta_qty_milli')->nullable();
            $table->bigInteger('value_delta')->nullable();
            $table->timestampsTz();
            $table->unique(['stock_document_id', 'product_id']);
        });
        DB::statement('ALTER TABLE stock_count_lines ADD CONSTRAINT stock_count_lines_qty_ck CHECK (counted_qty_milli >= 0 AND version >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
    }
};
