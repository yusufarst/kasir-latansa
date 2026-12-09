<?php

namespace App\Http\Controllers\Catalog;

use App\Models\Product;
use App\Support\Catalog\ProductLabels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * products.labels (PROD-LABELS, CAP-16, docs/04 PR-07): the print view of N labels of one product, loaded in
 * the hidden print iframe (PR-03). Nothing is saved. With Accept: application/json it only checks the query (the
 * dialog's preflight). A bad query is a 422 envelope for that check and a 422 page with the message otherwise,
 * never a redirect, so the print iframe cannot end up printing another page.
 */
class ProductLabelController
{
    public function show(Request $request, Product $product): Response|JsonResponse
    {
        $allowed = $product->barcodes()->pluck('code')->all();
        $input = Validator::make($request->query(), [
            'qty' => ['nullable', 'integer', 'between:'.ProductLabels::MIN_QTY.','.ProductLabels::MAX_QTY],
            'size' => ['nullable', Rule::in(ProductLabels::SIZES)],
            'code' => ['nullable', 'string', 'max:64', fn (string $attribute, mixed $value, \Closure $fail) => in_array($value, [$product->code, ...$allowed], true) ?: $fail('Pilih kode produk atau salah satu barcodenya.')],
        ], [
            'qty.integer' => 'Jumlah label 1 sampai 200.',
            'qty.between' => 'Jumlah label 1 sampai 200.',
            'size.in' => 'Pilih ukuran 58 mm, 80 mm, atau A4.',
            'code.string' => 'Pilih kode produk atau salah satu barcodenya.',
            'code.max' => 'Pilih kode produk atau salah satu barcodenya.',
        ]);

        try {
            if ($input->fails()) {
                throw new ValidationException($input);
            }
            $data = $input->validated();
            $qty = filled($data['qty'] ?? null) ? (int) $data['qty'] : 1;
            $size = filled($data['size'] ?? null) ? (string) $data['size'] : '58';
            $code = filled($data['code'] ?? null) ? (string) $data['code'] : $product->code;
            $barcode = ProductLabels::barcode($code, $size);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }

            return response()->view('print.labels', [
                'product' => $product, 'size' => '58', 'labels' => 0, 'barcode' => null,
                'error' => collect($e->errors())->flatten()->first(),
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        // The dialog asks first with Accept: application/json, so a refusal shows in the dialog and not on paper.
        if ($request->expectsJson()) {
            return response()->json(['labels' => $qty, 'size' => $size, 'code' => $code, 'type' => $barcode['type']]);
        }

        return response()->view('print.labels', [
            'product' => $product, 'size' => $size, 'labels' => $qty, 'barcode' => $barcode, 'error' => null,
        ])->header('Cache-Control', 'private, no-store');
    }
}
