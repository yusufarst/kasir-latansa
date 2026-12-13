<?php

namespace App\Http\Controllers\Sales;

use App\Support\Approvals\Approvals;
use App\Support\OutletContext;
use App\Support\PaperWidth;
use App\Support\Permissions;
use App\Support\Sales\SaleReturn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * SCR-RETURN (sales.returns.create, sales.returns.store, C-03) and the return receipt
 * (returns.receipt, PR-02 "RETUR" with the original number).
 */
class SaleReturnController
{
    public function create(Request $request, OutletContext $context, string $number): InertiaResponse
    {
        $user = $request->user();
        $sale = SaleController::find($number, $context->id());
        abort_if($sale === null, 404);
        $sale->load('lines');
        // What earlier returns already took per line, so the screen shows the exact remainder of BR-12 (display only).
        $taken = DB::table('sale_return_lines')->whereIn('sale_line_id', $sale->lines->pluck('id'))
            ->groupBy('sale_line_id')->selectRaw('sale_line_id, sum(amount) AS amount')->pluck('amount', 'sale_line_id');

        return Inertia::render('sales/return', [
            'sale' => [
                'id' => $sale->id,
                'number' => $sale->number,
                'status' => $sale->status,
                'total' => $sale->grand_total,
                'lines' => $sale->lines->sortBy('line_no')->values()->map(fn ($l) => [
                    'id' => $l->id, 'name' => $l->product_name, 'unit' => $l->unit_code, 'trackStock' => $l->track_stock,
                    'qtyMilli' => $l->qty_milli, 'returnedMilli' => $l->returned_qty_milli, 'price' => $l->unit_price, 'amount' => $l->net_amount,
                    'returnedAmount' => (int) ($taken[$l->id] ?? 0),
                    'allowsDecimal' => (bool) DB::table('products as p')->join('units as u', 'u.id', '=', 'p.unit_id')->where('p.id', $l->product_id)->value('u.allows_decimal'),
                ])->all(),
            ],
            'reasons' => SaleReturn::REASONS,
            'refundMethods' => DB::table('payment_methods')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'kind'])
                ->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name, 'kind' => $m->kind])->all(),
            'defaultRefundMethod' => SaleReturn::defaultRefundMethod($sale->id),
            'shiftOpen' => DB::table('shifts')->where('user_id', $user->id)->where('outlet_id', $context->id())->where('status', 'OPEN')->exists(),
            'approvers' => Permissions::has($user, 'sales.return') ? [] : Approvals::approversFor('sales.return', $context->current(), $user),
        ]);
    }

    public function store(Request $request, OutletContext $context, string $number): JsonResponse
    {
        $sale = SaleController::find($number, $context->id());
        abort_if($sale === null, 404);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.sale_line_id' => ['required', 'integer', 'min:1'],
            'lines.*.qty_milli' => ['required', 'integer', 'min:0', 'max:99999000'],
            'lines.*.restock' => ['sometimes', 'boolean'],
            'reason' => ['required', Rule::in(SaleReturn::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
            'refund_method_id' => ['required', 'integer', 'min:1'],
            'approval_token' => ['nullable', 'string', 'max:128'],
        ], [
            'reason.*' => 'Pilih alasan retur.',
            'lines.*.qty_milli.*' => 'Jumlah tidak valid.',
            'refund_method_id.*' => 'Pilih metode pengembalian.',
        ]);

        $result = SaleReturn::run($request->user(), $context->current(), $sale, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function receipt(Request $request, OutletContext $context, string $number): Response
    {
        $key = str_replace('-', '', mb_strtoupper(trim($number)));
        $return = DB::table('sale_returns')->whereRaw("replace(number, '-', '') = ?", [$key])->first();
        abort_if($return === null || ! $context->allows((int) $return->outlet_id), 404);
        $sale = DB::table('sales')->where('id', $return->sale_id)->first(['number', 'user_id']);
        // R-VIEW: without sales.view_all a cashier prints returns of the outlet by exact number, like receipts.
        $lines = DB::table('sale_return_lines as r')->join('sale_lines as l', 'l.id', '=', 'r.sale_line_id')
            ->where('r.sale_return_id', $return->id)->orderBy('l.line_no')
            ->get(['l.product_name', 'l.unit_code', 'l.unit_price', 'r.qty_milli', 'r.amount']);

        return response()->view('print.return', [
            'return' => $return,
            'saleNumber' => $sale->number,
            'lines' => $lines,
            'outlet' => DB::table('outlets')->where('id', $return->outlet_id)->first(),
            'cashier' => DB::table('users')->where('id', $return->user_id)->value('name'),
            'paperWidth' => PaperWidth::of($request),
        ])->header('Cache-Control', 'private, no-store');
    }
}
