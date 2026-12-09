<?php

namespace App\Http\Controllers\Catalog;

use App\Support\Catalog\Import\ImportFileException;
use App\Support\Catalog\Import\ImportReader;
use App\Support\Catalog\Import\ProductImporter;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * SCR-IMPORT (CAP-12, D-07): template, preview and commit of a product import with opening stock. The preview
 * writes nothing; the commit is idempotent by the preview token (ProductImporter). Both are JSON for the page.
 */
class ProductImportController
{
    public function create(Request $request): Response
    {
        return Inertia::render('products/import', [
            'limits' => ['bytes' => ImportReader::MAX_BYTES, 'rows' => ImportReader::MAX_ROWS],
            'costing' => Permissions::flagOn('KASIR_COSTING'),
            'canPrice' => Permissions::has($request->user(), 'products.price'),
            'units' => DB::table('units')->orderBy('id')->pluck('code'),
        ]);
    }

    /** IMP-TEMPLATE: the headers and two synthetic example rows as .xlsx. */
    public function template(): BinaryFileResponse
    {
        $path = sys_get_temp_dir().'/template-impor-'.Str::uuid().'.xlsx';
        $writer = SimpleExcelWriter::create($path, 'xlsx');
        $headers = array_values(ImportReader::HEADERS);
        $writer->addHeader($headers);
        // Text cells (barcode, code) stay text, so leading zeros survive.
        $writer->addRow(['Pulpen gel hitam 0,5 mm', 'ATK-001', '8990000000011', 'Alat tulis', 'pcs', 4500, 12, 48, 3000]);
        $writer->addRow(['Kertas A4 80 gsm', '', '8990000000028|8990000000035', 'Kertas', 'rim', 52000, 5, 20, 45000]);
        $writer->close();

        return response()->download($path, 'template-impor-produk.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    /** IMP-PREVIEW: checks the file, writes nothing. */
    public function preview(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => 'Pilih file .xlsx atau .csv dulu.']);
        }
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['file' => in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'File terlalu besar. Maksimal 2 MB.' : 'File gagal diunggah. Coba lagi.']);
        }

        try {
            $preview = ProductImporter::preview($request->user(), $outlet, $file->getRealPath(), $file->getClientOriginalExtension());
        } catch (ImportFileException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return response()->json($preview)->header('Cache-Control', 'private, no-store');
    }

    /** IMP-COMMIT: the preview token is the idempotency key. */
    public function store(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $data = $request->validate(['client_uuid' => ['required', 'uuid']]);

        try {
            $result = ProductImporter::commit($request->user(), $outlet, $data['client_uuid']);
        } catch (UniqueConstraintViolationException) {
            // Someone saved the same code or barcode between the check and the insert: nothing was written.
            throw ValidationException::withMessages(['file' => 'Ada kode atau barcode yang baru saja dipakai produk lain. Periksa file lagi.']);
        }

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
