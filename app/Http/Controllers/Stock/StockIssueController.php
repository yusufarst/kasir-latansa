<?php

namespace App\Http\Controllers\Stock;

use App\Support\OutletContext;
use App\Support\Stock\Issue;
use App\Support\Stock\Receiving;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * stock.issue.create and stock.issue.store (SCR-ISSUE, C-05, BR-18). The draft lives in the browser;
 * the store endpoint reads only the reason, the note and the lines.
 */
class StockIssueController
{
    public function create(Request $request, OutletContext $outlet): Response
    {
        abort_if($outlet->current() === null, 404);
        $first = $request->integer('product') ?: null;
        // DOC-SUPPLIER-RETURN: a posted receipt of this outlet presets the reason and its number (KASIR-GAP-002).
        $receipt = is_string($request->query('receipt')) ? DB::table('stock_documents')->where('outlet_id', $outlet->id())->where('type', 'TB')
            ->where('status', 'POSTED')->where('number', $request->query('receipt'))->value('number') : null;

        return Inertia::render('stock/issue', [
            'outlet' => ['id' => $outlet->id(), 'name' => $outlet->current()->name, 'allowNegativeStock' => (bool) $outlet->current()->allow_negative_stock],
            'reasons' => Issue::REASONS,
            'receipt' => $receipt,
            // ITEM-ISSUE: the stock card opens this page with its product as the first line.
            'product' => $first === null ? null : DB::table('products as p')->join('units as u', 'u.id', '=', 'p.unit_id')
                ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.outlet_id', $outlet->id()))
                ->where('p.id', $first)->where('p.track_stock', true)
                ->first(['p.id', 'p.code', 'p.name', 'p.photo_sha256 as photo', 'u.code as unit', 'u.allows_decimal as allowsDecimal', DB::raw('coalesce(b.qty_milli, 0) AS "stockMilli"')]),
        ]);
    }

    public function store(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'reason' => ['required', Rule::in(Issue::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
            'receipt_number' => ['nullable', 'string', 'max:40'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.pack_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.entered_qty_milli' => ['required', 'integer', 'min:1', 'max:'.Receiving::MAX_QTY_MILLI],
        ], [
            'reason.*' => 'Pilih alasan pengeluaran.',
            'lines.required' => 'Tambahkan minimal satu produk.',
            'lines.*.entered_qty_milli.*' => 'Jumlah tidak valid.',
        ]);

        $result = Issue::commit($request->user(), $outlet, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
