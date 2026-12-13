<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KASIR-DEF-006 (docs/03 stock_count_lines, BR-16). Additive only: `basis_movement_id` is the id of the
 * latest stock movement of the product at the outlet that the line's system quantity already includes (0
 * when there was none), read under a share lock on the balance when the count is saved. Posting refuses a
 * line whose product got a COUNT movement after that basis, so one physical difference is never adjusted
 * twice by two counts or by a count and a one-line correction. Lines saved before this column existed keep
 * NULL and are checked by their counted_at instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_count_lines', function (Blueprint $table) {
            $table->bigInteger('basis_movement_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_count_lines', fn (Blueprint $table) => $table->dropColumn('basis_movement_id'));
    }
};
