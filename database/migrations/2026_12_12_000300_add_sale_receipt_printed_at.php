<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KASIR-DEF-003 (docs/03 sales, BR-27). Additive only: `receipt_printed_at` is set, once, when the selling
 * cashier's first receipt of a completed sale is rendered. From then on the server renders every receipt of the
 * sale as SALINAN, so a sale has one original whatever the client asks. Sales before this column existed keep
 * NULL; their next print by the selling cashier is the original.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->timestampTz('receipt_printed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('receipt_printed_at'));
    }
};
