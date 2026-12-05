<?php

namespace App\Http\Controllers\Sales;

use App\Models\Sale;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * sales.receipt (SCR-PRINT, docs/04 §9.10): the Blade print view of a sale. R1 limits it to the
 * user's outlets; R-VIEW lets a cashier open any sale of the outlet by its exact number; a copy
 * (`copy=1`, marked SALINAN) needs sales.reprint.
 */
class SaleController
{
    public function receipt(Request $request, OutletContext $context, string $number): Response
    {
        $user = $request->user();
        $sale = Sale::query()->with(['lines', 'payments', 'outlet', 'user:id,name'])
            ->where('number', mb_strtoupper(trim($number)))->first();
        abort_if($sale === null || ! $context->allows($sale->outlet_id), 404);

        // Only the selling cashier prints the original; any other view is a copy (SALINAN).
        $copy = $request->boolean('copy') || $sale->user_id !== $user->id;
        abort_if($copy && ! Permissions::allows($user, 'sales.reprint'), 403);

        return response()->view('print.receipt', ['sale' => $sale, 'copy' => $copy, 'paperWidth' => 58])
            ->header('Cache-Control', 'private, no-store');
    }
}
