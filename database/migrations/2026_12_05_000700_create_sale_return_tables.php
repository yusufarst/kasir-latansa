<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Returns (docs/03 §3.4, BR-11, BR-12, C-03): a return document per refund, its lines with the
 * BR-12 amount and cost portions, executed in the initiator's OPEN shift. Also the expression index
 * that finds a sale by its number typed or scanned without dashes (SALES-LOOKUP, PR-02).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('number', 40)->unique();
            $table->date('business_date');
            $table->string('reason', 20);
            $table->string('note', 200)->nullable();
            $table->foreignId('refund_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->string('refund_method_name', 40);
            $table->string('refund_kind', 10);
            $table->bigInteger('refund_amount');
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['outlet_id', 'business_date']);
            $table->index('sale_id');
            $table->index('shift_id');
        });
        DB::statement("ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_reason_ck CHECK (reason IN ('rusak', 'salah_barang', 'berubah_pikiran', 'kedaluwarsa', 'lainnya'))");
        DB::statement("ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_note_ck CHECK (reason <> 'lainnya' OR note IS NOT NULL)");
        DB::statement("ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_kind_ck CHECK (refund_kind IN ('cash', 'noncash'))");
        DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_amount_ck CHECK (refund_amount >= 0)');

        Schema::create('sale_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_line_id')->constrained()->restrictOnDelete();
            $table->bigInteger('qty_milli');
            $table->bigInteger('amount');
            $table->bigInteger('cost_amount');
            $table->boolean('restock');
            $table->unique(['sale_return_id', 'sale_line_id']);
            $table->index('sale_line_id');
        });
        DB::statement('ALTER TABLE sale_return_lines ADD CONSTRAINT sale_return_lines_ck CHECK (qty_milli > 0 AND amount >= 0 AND cost_amount >= 0)');

        DB::statement("CREATE INDEX sales_number_nodash_ix ON sales (replace(number, '-', ''))");
        DB::statement("CREATE INDEX sale_returns_number_nodash_ix ON sale_returns (replace(number, '-', ''))");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS sales_number_nodash_ix');
        Schema::dropIfExists('sale_return_lines');
        Schema::dropIfExists('sale_returns');
    }
};
