<?php

namespace App\Http\Controllers\Catalog;

use App\Support\Catalog\ProductWriter;
use App\Support\Catalog\QuickRegistration;
use App\Support\OutletContext;
use App\Support\Stock\StockCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * products.quick-store (SCR-QREG: QREG-NEW, QREG-ATTACH, QREG-PRICE, C-16): the JSON command of the quick
 * registration dialog on Kasir, Terima and Hitung. The route lets through holders of products.manage and
 * of pos.sell (the approval path); QuickRegistration decides, per mode, who needs a products.quick_register
 * token (BR-32, R6) and which fields each screen requires. The number, the user, the outlet and every
 * stock figure are the server's.
 */
class ProductQuickController
{
    public function __invoke(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        // BR-19: barcodes are stored as scanned after trimming.
        $request->merge(['code' => trim((string) $request->input('code')), 'name' => trim((string) $request->input('name'))]);
        $in = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(QuickRegistration::MODES)],
            'context' => ['required', Rule::in(array_keys(QuickRegistration::CONTEXTS))],
            'code' => ['required', 'string', 'max:64'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'pack_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:120'],
            'unit_id' => ['nullable', 'integer', Rule::exists('units', 'id')],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'price' => ['nullable', 'integer', 'min:0', 'max:'.QuickRegistration::MAX_PRICE],
            'opening_qty_milli' => ['nullable', 'integer', 'min:1', 'max:'.StockCount::MAX_QTY_MILLI],
            'approval_token' => ['nullable', 'string', 'max:128'],
        ], [
            'code.required' => 'Barcode wajib diisi.',
            'code.max' => 'Kode terlalu panjang (maks. 64 karakter).',
            'name.max' => 'Nama produk maksimal 120 karakter.',
            'unit_id.exists' => 'Pilih satuan.',
            'category_id.exists' => 'Kategori tidak ditemukan.',
            'price.*' => 'Harga jual tidak valid.',
            'opening_qty_milli.*' => 'Jumlah tidak valid.',
        ]);
        if ($in['mode'] !== 'price' && ! preg_match(ProductWriter::BARCODE_PATTERN, $in['code'])) {
            throw ValidationException::withMessages(['code' => 'Barcode 1–64 karakter tanpa spasi di awal atau akhir.']);
        }

        $result = QuickRegistration::commit($request->user(), $outlet, $in + [
            'product_id' => null, 'pack_id' => null, 'name' => null, 'unit_id' => null, 'category_id' => null,
            'price' => null, 'opening_qty_milli' => null, 'approval_token' => null,
        ]);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
