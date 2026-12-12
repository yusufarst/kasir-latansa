<?php

namespace App\Http\Controllers\Stock;

use App\Support\Catalog\QuickRegistration;
use App\Support\Money;
use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Stock\Receiving;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * stock.receive.create and stock.receive.store (SCR-RECEIVE, W-10, C-04). The draft lives in the
 * browser (autosave); the store endpoint is the JSON command of useCommit() and reads only the
 * fields below: values, base quantities, the number, the user and the outlet come from the server.
 */
class StockReceiveController
{
    public function create(Request $request, OutletContext $outlet): Response
    {
        abort_if($outlet->current() === null, 404);

        return Inertia::render('stock/receive', [
            'outlet' => ['id' => $outlet->id(), 'name' => $outlet->current()->name],
            // RCV-REGISTER (CAP-11): the lists of the quick registration dialog, for those who may register.
            'qreg' => Permissions::has($request->user(), 'products.manage') ? QuickRegistration::options() : null,
            // Supplier suggestions from earlier receipts of this outlet (BR-17), most recent first.
            'suppliers' => DB::table('stock_documents')
                ->where('outlet_id', $outlet->id())->where('type', 'TB')->whereNotNull('supplier_name')
                ->groupBy('supplier_name')->orderByRaw('max(id) desc')->limit(30)->pluck('supplier_name'),
        ]);
    }

    public function store(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'supplier_name' => ['nullable', 'string', 'max:80'],
            'reference_no' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:200'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.pack_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.entered_qty_milli' => ['required', 'integer', 'min:1', 'max:'.Receiving::MAX_QTY_MILLI],
            'lines.*.unit_cost' => ['nullable', 'integer', 'min:0', 'max:'.Money::MAX],
        ], [
            'lines.required' => 'Tambahkan minimal satu produk.',
            'lines.*.entered_qty_milli.*' => 'Jumlah tidak valid.',
            'lines.*.unit_cost.*' => 'Harga beli tidak valid.',
        ]);

        $result = Receiving::commit($request->user(), $outlet, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
