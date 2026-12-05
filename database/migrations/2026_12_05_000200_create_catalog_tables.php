<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * VS2 catalog (docs/03 §3.2, §3.3, §3.5): units, payment methods, the catalog version counter,
 * categories, products with their code sequence, packs, barcodes, and stock balances (filled by the
 * stock commits from VS3; the product list sorts by them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->text('code');
            $table->text('name');
            $table->boolean('allows_decimal')->default(false);
            $table->integer('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX units_code_uq ON units (lower(code))');
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_code_ck CHECK (char_length(code) BETWEEN 1 AND 10), ADD CONSTRAINT units_name_ck CHECK (char_length(name) BETWEEN 1 AND 30)');

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->text('name');
            $table->text('kind');
            $table->boolean('requires_reference')->default(false);
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX payment_methods_name_uq ON payment_methods (lower(name))');
        DB::statement("CREATE UNIQUE INDEX payment_methods_cash_uq ON payment_methods (kind) WHERE kind = 'cash'");
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_kind_ck CHECK (kind IN ('cash', 'noncash')), ADD CONSTRAINT payment_methods_name_ck CHECK (char_length(name) BETWEEN 1 AND 40), ADD CONSTRAINT payment_methods_cash_active_ck CHECK (kind <> 'cash' OR is_active)");

        Schema::create('system_counters', function (Blueprint $table) {
            $table->text('name')->primary();
            $table->bigInteger('value');
        });
        DB::table('system_counters')->insert(['name' => 'catalog', 'value' => 1]);

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->text('name');
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX categories_name_uq ON categories (lower(name))');
        DB::statement('ALTER TABLE categories ADD CONSTRAINT categories_name_ck CHECK (char_length(name) BETWEEN 1 AND 60)');

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->text('code');
            $table->text('name');
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->bigInteger('price')->default(0);
            $table->bigInteger('min_stock_milli')->default(0);
            $table->boolean('track_stock')->default(true);
            $table->boolean('is_sellable')->default(true);
            $table->char('photo_sha256', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index('price');
            $table->index('category_id');
        });
        // Owned by the table, so dropping products (migrate:fresh) drops the sequence too.
        DB::statement('CREATE SEQUENCE product_code_seq START 1 OWNED BY products.code');
        DB::statement('CREATE UNIQUE INDEX products_code_uq ON products (lower(code))');
        DB::statement('CREATE INDEX products_name_ix ON products (lower(name))');
        DB::statement(<<<'SQL'
            ALTER TABLE products
                ADD CONSTRAINT products_code_ck CHECK (char_length(code) BETWEEN 1 AND 30),
                ADD CONSTRAINT products_name_ck CHECK (char_length(name) BETWEEN 1 AND 120),
                ADD CONSTRAINT products_price_ck CHECK (price >= 0),
                ADD CONSTRAINT products_min_stock_ck CHECK (min_stock_milli >= 0),
                ADD CONSTRAINT products_photo_ck CHECK (photo_sha256 IS NULL OR photo_sha256 ~ '^[0-9a-f]{64}$')
            SQL);

        Schema::create('product_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->text('name');
            $table->bigInteger('factor_milli');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX product_packs_name_uq ON product_packs (product_id, lower(name))');
        DB::statement('ALTER TABLE product_packs ADD CONSTRAINT product_packs_name_ck CHECK (char_length(name) BETWEEN 1 AND 20), ADD CONSTRAINT product_packs_factor_ck CHECK (factor_milli > 1000)');

        Schema::create('product_barcodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('pack_id')->nullable()->constrained('product_packs')->restrictOnDelete();
            $table->text('code')->unique();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('product_id');
        });
        DB::statement("ALTER TABLE product_barcodes ADD CONSTRAINT product_barcodes_code_ck CHECK (code ~ '^[\\x21-\\x7E]([\\x20-\\x7E]{0,62}[\\x21-\\x7E])?$')");

        Schema::create('stock_balances', function (Blueprint $table) {
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->bigInteger('qty_milli')->default(0);
            $table->bigInteger('value')->default(0);
            $table->bigInteger('last_cost_value')->nullable();
            $table->bigInteger('last_cost_qty_milli')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
            $table->primary(['outlet_id', 'product_id']);
            $table->index(['outlet_id', 'qty_milli']);
        });
    }

    public function down(): void
    {
        foreach (['stock_balances', 'product_barcodes', 'product_packs', 'products', 'categories', 'system_counters', 'payment_methods', 'units'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP SEQUENCE IF EXISTS product_code_seq');
    }
};
