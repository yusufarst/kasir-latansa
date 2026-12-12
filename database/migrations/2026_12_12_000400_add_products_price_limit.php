<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * KASIR-DEF-009 (docs/03 §12). Additive only: a product price is at most Rp 999.999.999, the money limit of every
 * input (App\Support\Money::MAX), so a saved price is always one the cashier screen can sell. Added NOT VALID and
 * validated in a second statement: the check of existing rows takes only a SHARE UPDATE EXCLUSIVE lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_price_max_ck CHECK (price <= 999999999) NOT VALID');
        DB::statement('ALTER TABLE products VALIDATE CONSTRAINT products_price_max_ck');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_price_max_ck');
    }
};
