<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VS3 selling tables (docs/03 §3.2, §3.4, §3.5): document numbering, shifts, sales with their lines
 * and payments, and the append-only stock ledger. Money is bigint rupiah and quantities bigint
 * thousandths; every rule the database can hold is a check here, the rest is the checkout service
 * under the locks of docs/03 §5. Cash movements, shift counts and returns join with VS6 and VS7.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->string('doc_type', 4);
            $table->date('business_date');
            $table->integer('last_no');
            $table->primary(['outlet_id', 'doc_type', 'business_date']);
        });
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_type_ck CHECK (doc_type IN ('SALE', 'RT', 'TB', 'BK', 'SO'))");
        DB::statement('ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_no_ck CHECK (last_no >= 1)');

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('OPEN');
            $table->bigInteger('opening_float');
            $table->timestampTz('opened_at');
            $table->date('business_date');
            $table->bigInteger('first_counted_cash')->nullable();
            $table->bigInteger('counted_cash')->nullable();
            $table->timestampTz('counted_at')->nullable();
            foreach (['cash_sales', 'cash_refunds', 'cash_in', 'cash_out', 'expected_cash', 'difference'] as $frozen) {
                $table->bigInteger($frozen)->nullable();
            }
            $table->text('close_note')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['outlet_id', 'status']);
            $table->index(['outlet_id', 'business_date']);
        });
        DB::statement("ALTER TABLE shifts ADD CONSTRAINT shifts_status_ck CHECK (status IN ('OPEN', 'COUNTED', 'CLOSED'))");
        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_float_ck CHECK (opening_float >= 0 AND opening_float <= 999999999)');
        DB::statement("ALTER TABLE shifts ADD CONSTRAINT shifts_note_ck CHECK (status <> 'CLOSED' OR difference = 0 OR close_note IS NOT NULL)");
        // INV-05 (BR-09): one OPEN or COUNTED shift per user and outlet; a concurrent second open
        // waits for the first and fails here (SHIFT_ALREADY_OPEN).
        DB::statement("CREATE UNIQUE INDEX shifts_one_open_uq ON shifts (user_id, outlet_id) WHERE status IN ('OPEN', 'COUNTED')");

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('number', 40)->unique();
            $table->date('business_date');
            $table->string('status', 10)->default('COMPLETED');
            $table->bigInteger('subtotal');
            $table->string('discount_type', 10)->nullable();
            $table->bigInteger('discount_input')->nullable();
            $table->bigInteger('discount_amount')->default(0);
            $table->foreignId('discount_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->bigInteger('grand_total');
            $table->bigInteger('cash_tendered')->nullable();
            $table->bigInteger('change_amount')->default(0);
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('void_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_note')->nullable();
            $table->string('void_reason', 20)->nullable();
            $table->timestampsTz();
            $table->index(['outlet_id', 'business_date']);
            $table->index('shift_id');
            $table->index(['user_id', 'business_date']);
        });
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_status_ck CHECK (status IN ('COMPLETED', 'VOIDED'))");
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_subtotal_ck CHECK (subtotal >= 0)');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_discount_type_ck CHECK (discount_type IS NULL OR discount_type IN ('amount', 'percent'))");
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_discount_ck CHECK (discount_amount >= 0 AND discount_amount <= subtotal)');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_total_ck CHECK (grand_total = subtotal - discount_amount)');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_change_ck CHECK (change_amount >= 0 AND (cash_tendered IS NULL OR cash_tendered >= change_amount))');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_void_ck CHECK ((status = 'VOIDED') = (voided_at IS NOT NULL))");
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_void_reason_ck CHECK (void_reason IS NULL OR void_reason IN ('salah_input', 'pelanggan_batal', 'pembayaran_gagal', 'lainnya'))");

        Schema::create('sale_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->smallInteger('line_no');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('product_code', 40);
            $table->string('product_name', 120);
            $table->string('unit_code', 10);
            $table->boolean('track_stock');
            $table->bigInteger('qty_milli');
            $table->bigInteger('unit_price');
            $table->bigInteger('line_amount');
            $table->bigInteger('discount_amount')->default(0);
            $table->bigInteger('net_amount');
            $table->bigInteger('cost_amount')->default(0);
            $table->boolean('cost_missing')->default(false);
            $table->bigInteger('returned_qty_milli')->default(0);
            $table->unique(['sale_id', 'line_no']);
            $table->unique(['sale_id', 'product_id']);
            $table->index('product_id');
        });
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_qty_ck CHECK (qty_milli > 0)');
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_price_ck CHECK (unit_price > 0)');
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_discount_ck CHECK (discount_amount >= 0)');
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_net_ck CHECK (net_amount = line_amount - discount_amount)');
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_cost_ck CHECK (cost_amount >= 0 AND (track_stock OR (cost_amount = 0 AND NOT cost_missing)))');
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_returned_ck CHECK (returned_qty_milli >= 0 AND returned_qty_milli <= qty_milli)');

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->string('method_name', 40);
            $table->string('kind', 10);
            $table->bigInteger('amount');
            $table->string('reference', 60)->nullable();
        });
        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_kind_ck CHECK (kind IN ('cash', 'noncash'))");
        DB::statement('ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_amount_ck CHECK (amount > 0)');
        DB::statement('CREATE INDEX sale_payments_sale_ix ON sale_payments (sale_id)');
        // INV-08 (BR-07): at most one cash payment per sale.
        DB::statement("CREATE UNIQUE INDEX sale_payments_one_cash_uq ON sale_payments (sale_id) WHERE kind = 'cash'");

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('type', 10);
            $table->bigInteger('qty_milli');
            $table->bigInteger('value');
            $table->bigInteger('qty_after_milli');
            $table->bigInteger('value_after');
            $table->string('source_type', 30);
            $table->bigInteger('source_id');
            $table->string('document_number', 40);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['outlet_id', 'product_id', 'id']);
            $table->index(['source_type', 'source_id']);
            $table->index(['outlet_id', 'business_date']);
        });
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_ck CHECK (type IN ('SALE', 'SALE_VOID', 'RETURN', 'RECEIVE', 'ISSUE', 'COUNT'))");
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_qty_ck CHECK (qty_milli <> 0)');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_source_ck CHECK (source_type IN ('sale_line', 'sale_return_line', 'stock_document_line', 'stock_count_line'))");
        // INV-10: the ledger never changes.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_movements_forbid_change BEFORE UPDATE OR DELETE ON stock_movements
                FOR EACH ROW EXECUTE FUNCTION forbid_change();
            CREATE TRIGGER stock_movements_forbid_truncate BEFORE TRUNCATE ON stock_movements
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_change();
            SQL);
    }

    public function down(): void
    {
        foreach (['stock_movements', 'sale_payments', 'sale_lines', 'sales', 'shifts', 'document_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
