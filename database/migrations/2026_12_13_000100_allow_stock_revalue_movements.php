<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * KASIR-DEF-005 option A (docs/01 BR-15, docs/03 §12). Widens two checks of the stock ledger, nothing else: a
 * REVALUE movement changes only the value of a balance (quantity 0), so the value left behind by stock sold below
 * zero is cleared by an explicit, traceable ledger row instead of staying on the balance. Every other type still
 * needs a quantity. No row is changed: the new checks accept every existing row, are added NOT VALID and validated
 * in a second statement, and only then are the narrower old checks dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_v2_ck CHECK (type IN ('SALE', 'SALE_VOID', 'RETURN', 'RECEIVE', 'ISSUE', 'COUNT', 'REVALUE')) NOT VALID");
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_qty_v2_ck CHECK ((type = 'REVALUE') = (qty_milli = 0)) NOT VALID");
        DB::statement('ALTER TABLE stock_movements VALIDATE CONSTRAINT stock_movements_type_v2_ck');
        DB::statement('ALTER TABLE stock_movements VALIDATE CONSTRAINT stock_movements_qty_v2_ck');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_ck');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_qty_ck');
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_ck CHECK (type IN ('SALE', 'SALE_VOID', 'RETURN', 'RECEIVE', 'ISSUE', 'COUNT'))");
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_qty_ck CHECK (qty_milli <> 0)');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_v2_ck');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_qty_v2_ck');
    }
};
