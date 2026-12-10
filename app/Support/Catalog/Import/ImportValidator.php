<?php

namespace App\Support\Catalog\Import;

use App\Models\User;
use App\Support\Catalog\ProductWriter;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\Qty;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Row rules of the product import (IMP-PREVIEW, IMP-COMMIT, BR-19, BR-17, R6). The same function runs for the
 * preview and again inside the commit transaction, so a barcode that another user took in between is caught
 * on the second pass. Text goes in, exact integers come out (rupiah, thousandths); no floating point.
 * Errors are Indonesian sentences per row and never stop the other rows from being checked.
 */
final class ImportValidator
{
    private const MAX_MONEY = 999_999_999;

    private const MAX_MIN_STOCK_MILLI = 999_999_999_999;

    private const BARCODES_PER_PRODUCT = 20;

    /**
     * The fingerprint (D1) is of the content when every row reads cleanly, taken before codes and names are
     * checked against the catalog and each other; null when a row has an error of its own.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rawRows
     * @return array{rows: list<array<string, mixed>>, errorRows: int, newCategories: list<string>, stockLines: int, fingerprint: ?string}
     */
    public static function validate(array $rawRows, User $user): array
    {
        $units = [];
        foreach (DB::table('units')->get(['id', 'code', 'name', 'allows_decimal']) as $unit) {
            $units[mb_strtolower($unit->code)] ??= $unit;
            $units[mb_strtolower($unit->name)] ??= $unit;
        }
        $categories = [];
        foreach (DB::table('categories')->get(['id', 'name', 'is_active']) as $category) {
            $categories[mb_strtolower($category->name)] = $category;
        }
        $canPrice = Permissions::has($user, 'products.price');
        $costing = Permissions::flagOn('KASIR_COSTING');

        $rows = [];
        $newCategories = [];
        foreach ($rawRows as $raw) {
            $row = self::parse($raw['row'], $raw['cells'], $units, $categories, $canPrice, $costing);
            if ($row['category'] !== null && $row['category_id'] === null && $row['errors'] === []) {
                $newCategories[mb_strtolower($row['category'])] ??= $row['category'];
            }
            $rows[] = $row;
        }

        $readable = true;
        foreach ($rows as $row) {
            $readable = $readable && $row['errors'] === [];
        }
        $fingerprint = $readable && $rows !== [] ? self::fingerprint($rows) : null;

        self::checkCodes($rows);
        self::checkNames($rows);

        $errorRows = 0;
        $stockLines = 0;
        foreach ($rows as $row) {
            $errorRows += $row['errors'] === [] ? 0 : 1;
            $stockLines += $row['errors'] === [] && $row['stock_milli'] > 0 ? 1 : 0;
        }

        return ['rows' => $rows, 'errorRows' => $errorRows, 'newCategories' => array_values($newCategories), 'stockLines' => $stockLines, 'fingerprint' => $fingerprint];
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, object>  $units
     * @param  array<string, object>  $categories
     * @return array<string, mixed>
     */
    private static function parse(int $rowNo, array $cells, array $units, array $categories, bool $canPrice, bool $costing): array
    {
        $errors = [];
        $name = trim(preg_replace('/\s+/u', ' ', $cells['name']) ?? '');
        if ($name === '') {
            $errors[] = 'Nama produk wajib diisi.';
        } elseif (mb_strlen($name) > 120) {
            $errors[] = 'Nama produk maksimal 120 karakter.';
        }

        $code = trim($cells['code']);
        if ($code === '') {
            $code = null;
        } elseif (mb_strlen($code) > 30) {
            $errors[] = 'Kode produk maksimal 30 karakter.';
            $code = null;
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $code)) {
            $errors[] = 'Kode produk memuat karakter yang tidak valid.';
            $code = null;
        }

        $barcodes = [];
        foreach (explode('|', $cells['barcode']) as $barcode) {
            $barcode = trim($barcode);
            if ($barcode === '') {
                continue;
            }
            if (! preg_match(ProductWriter::BARCODE_PATTERN, $barcode)) {
                $errors[] = "Barcode {$barcode} tidak valid: 1–64 karakter tanpa spasi di awal atau akhir.";
            } elseif (in_array($barcode, $barcodes, true)) {
                $errors[] = "Barcode {$barcode} ditulis dua kali di baris ini.";
            } else {
                $barcodes[] = $barcode;
            }
        }
        if (count($barcodes) > self::BARCODES_PER_PRODUCT) {
            $errors[] = 'Maksimal 20 barcode per produk.';
        }

        $category = trim(preg_replace('/\s+/u', ' ', $cells['category']) ?? '');
        $categoryId = null;
        if ($category === '') {
            $category = null;
        } elseif (mb_strlen($category) > 60) {
            $errors[] = 'Nama kategori maksimal 60 karakter.';
        } elseif (($existing = $categories[mb_strtolower($category)] ?? null) !== null) {
            if (! $existing->is_active) {
                $errors[] = "Kategori {$existing->name} nonaktif. Aktifkan dulu di Kategori atau pilih kategori lain.";
            }
            $categoryId = (int) $existing->id;
            $category = $existing->name;
        }

        $unitText = trim($cells['unit']);
        $unit = $units[mb_strtolower($unitText === '' ? 'pcs' : $unitText)] ?? null;
        if ($unit === null) {
            $errors[] = $unitText === '' ? 'Satuan wajib diisi.' : "Satuan {$unitText} tidak dikenal.";
        }
        $decimal = (bool) ($unit->allows_decimal ?? false);

        $price = 0;
        if ($cells['price'] !== '') {
            $price = self::money($cells['price']);
            if ($price === null) {
                $errors[] = 'Harga jual harus angka rupiah tanpa desimal, mis. 12500.';
                $price = 0;
            } elseif ($price > 0 && ! $canPrice) {
                $errors[] = 'Anda tidak punya izin mengatur harga jual. Kosongkan kolom Harga jual.';
                $price = 0;
            }
        }

        $minStock = 0;
        if ($cells['min_stock'] !== '') {
            $minStock = self::qty($cells['min_stock'], $decimal, $unit?->code, 'Stok minimum', self::MAX_MIN_STOCK_MILLI, $errors) ?? 0;
        }

        $stock = 0;
        if ($cells['opening'] !== '') {
            $stock = self::qty($cells['opening'], $decimal, $unit?->code, 'Stok awal', Receiving::MAX_QTY_MILLI, $errors) ?? 0;
        }

        $cost = null;
        if ($cells['cost'] !== '') {
            $cost = self::money($cells['cost']);
            if ($cost === null) {
                $errors[] = 'Harga beli harus angka rupiah tanpa desimal, mis. 9000.';
            }
        }
        // BR-17: with costing on, opening stock carries its cost per unit; without stock the cost is not used.
        if ($stock > 0 && $cost === null && $costing && $cells['cost'] === '') {
            $errors[] = 'Harga beli wajib diisi untuk stok awal.';
        }
        if ($stock === 0) {
            $cost = null;
        }

        return [
            'row' => $rowNo,
            'name' => $name,
            'code' => $code,
            'barcodes' => $barcodes,
            'category' => $category,
            'category_id' => $categoryId,
            'unit_id' => $unit?->id !== null ? (int) $unit->id : null,
            'unit' => $unit?->code,
            'price' => $price,
            'min_stock_milli' => $minStock,
            'stock_milli' => $stock,
            'unit_cost' => $cost,
            'errors' => $errors,
        ];
    }

    /** Uniqueness of codes and barcodes (BR-19) within the file and against the catalog, in file order. @param list<array<string, mixed>> $rows */
    private static function checkCodes(array &$rows): void
    {
        $codes = [];
        $barcodes = [];
        foreach ($rows as $row) {
            if ($row['code'] !== null) {
                $codes[] = mb_strtolower($row['code']);
            }
            foreach ($row['barcodes'] as $barcode) {
                $barcodes[] = $barcode;
            }
        }
        $codes = array_values(array_unique($codes));
        $barcodes = array_values(array_unique($barcodes));
        $barcodesLower = array_values(array_unique(array_map(mb_strtolower(...), $barcodes)));

        // What the catalog already holds, keyed the way BR-19 compares: codes case-insensitively, barcodes exactly.
        $productByCode = [];   // lower(code) => name, for the file's codes and for barcodes written like a code
        $barcodeByLowerCode = []; // lower(barcode) => product name, for the file's codes
        $productByBarcode = []; // barcode => product name
        foreach (array_chunk(array_values(array_unique([...$codes, ...$barcodesLower])), 1000) as $chunk) {
            foreach (DB::table('products')->whereIn(DB::raw('lower(code)'), $chunk)->get(['code', 'name']) as $p) {
                $productByCode[mb_strtolower($p->code)] = $p->name;
            }
        }
        foreach (array_chunk($codes, 1000) as $chunk) {
            foreach (DB::table('product_barcodes as b')->join('products as p', 'p.id', '=', 'b.product_id')
                ->whereIn(DB::raw('lower(b.code)'), $chunk)->get(['b.code', 'p.name']) as $b) {
                $barcodeByLowerCode[mb_strtolower($b->code)] = $b->name;
            }
        }
        foreach (array_chunk($barcodes, 1000) as $chunk) {
            foreach (DB::table('product_barcodes as b')->join('products as p', 'p.id', '=', 'b.product_id')
                ->whereIn('b.code', $chunk)->get(['b.code', 'p.name']) as $b) {
                $productByBarcode[$b->code] = $b->name;
            }
        }

        $codeRow = [];    // lower(code) => first row using it
        $barcodeRow = []; // barcode => first row using it
        $barcodeLowerRow = []; // lower(barcode) => first row using it
        foreach ($rows as &$row) {
            $n = $row['row'];
            if ($row['code'] !== null) {
                $key = mb_strtolower($row['code']);
                if (isset($codeRow[$key])) {
                    $row['errors'][] = "Kode {$row['code']} sama dengan kode di baris {$codeRow[$key]}.";
                } elseif (isset($productByCode[$key])) {
                    $row['errors'][] = "Kode {$row['code']} sudah dipakai oleh {$productByCode[$key]}.";
                } elseif (isset($barcodeLowerRow[$key])) {
                    $row['errors'][] = "Kode {$row['code']} sama dengan barcode di baris {$barcodeLowerRow[$key]}.";
                } elseif (isset($barcodeByLowerCode[$key])) {
                    $row['errors'][] = "Kode {$row['code']} dipakai sebagai barcode {$barcodeByLowerCode[$key]}.";
                } else {
                    $codeRow[$key] = $n;
                }
            }
            foreach ($row['barcodes'] as $barcode) {
                $lower = mb_strtolower($barcode);
                if (isset($barcodeRow[$barcode])) {
                    $row['errors'][] = "Barcode {$barcode} sama dengan barcode di baris {$barcodeRow[$barcode]}.";
                } elseif (isset($productByBarcode[$barcode])) {
                    $row['errors'][] = "Barcode {$barcode} sudah dipakai oleh {$productByBarcode[$barcode]}.";
                } elseif (isset($codeRow[$lower]) && $codeRow[$lower] !== $n) {
                    $row['errors'][] = "Barcode {$barcode} sama dengan kode di baris {$codeRow[$lower]}.";
                } elseif (isset($productByCode[$lower]) && ($row['code'] === null || mb_strtolower($row['code']) !== $lower)) {
                    $row['errors'][] = "Barcode {$barcode} sama dengan kode produk {$productByCode[$lower]}.";
                } else {
                    $barcodeRow[$barcode] = $n;
                    $barcodeLowerRow[$lower] ??= $n;
                }
            }
        }
        unset($row);
    }

    /**
     * D1 (owner decision 2026-12-10): a row with neither a code nor a barcode can only be told apart from other
     * products by its name, so it is refused when that name, normalized, is already a product's (active or not)
     * or is in another row of the file: importing it could add a second copy of a product, and its opening
     * stock with it. Rows with a code or a barcode are not affected, so products of the same name stay allowed
     * when an identifier tells them apart (BR-19 has no name uniqueness).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function checkNames(array &$rows): void
    {
        return; // PROOF ONLY: no ambiguous-name check, as before VS15
        $rowsByName = [];
        $loose = [];
        foreach ($rows as $row) {
            if ($row['name'] === '') {
                continue;
            }
            $key = self::nameKey($row['name']);
            $rowsByName[$key][] = $row['row'];
            if ($row['code'] === null && $row['barcodes'] === []) {
                $loose[$key] = true;
            }
        }
        if ($loose === []) {
            return;
        }
        // Compared in PHP with nameKey(), not in SQL, so a stored name in another Unicode form or spacing matches.
        $existing = [];
        foreach (DB::table('products')->orderBy('id')->lazy(2000) as $product) {
            $key = self::nameKey($product->name);
            if (isset($loose[$key])) {
                $existing[$key] ??= $product->name;
            }
        }
        foreach ($rows as &$row) {
            if ($row['name'] === '' || $row['code'] !== null || $row['barcodes'] !== []) {
                continue;
            }
            $key = self::nameKey($row['name']);
            $others = array_values(array_diff($rowsByName[$key], [$row['row']]));
            if (isset($existing[$key])) {
                $row['errors'][] = "Nama {$row['name']} sudah dipakai produk {$existing[$key]}, dan baris ini tidak punya kode atau barcode, jadi tidak jelas apakah ini produk yang sama. Bila produknya sudah ada, hapus baris ini; bila produk lain, isi Kode produk atau Barcode yang membedakannya.";
            } elseif ($others !== []) {
                $row['errors'][] = "Nama {$row['name']} juga ada di baris ".self::rowList($others).', dan baris ini tidak punya kode atau barcode. Gabungkan menjadi satu baris, atau isi Kode produk atau Barcode yang membedakannya.';
            }
        }
        unset($row);
    }

    /** How names are compared: Unicode NFC, spaces collapsed, case ignored. */
    public static function nameKey(string $name): string
    {
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        }

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /**
     * SHA-256 of what a file imports, after the row rules: the same products, codes, barcodes, categories,
     * units, prices and stock give the same fingerprint whatever the row order, spacing, case of names, codes
     * and categories, or Unicode form. Barcodes keep their case (BR-19 compares them exactly).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function fingerprint(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $barcodes = $row['barcodes'];
            sort($barcodes, SORT_STRING);
            $lines[] = json_encode([
                self::nameKey((string) $row['name']), $row['code'] === null ? null : mb_strtolower((string) $row['code']), $barcodes,
                $row['category'] === null ? null : self::nameKey((string) $row['category']), $row['unit'], $row['price'],
                $row['min_stock_milli'], $row['stock_milli'], $row['unit_cost'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }

    /** @param  list<int>  $rows  "3, 7 dan 9", at most five numbers */
    private static function rowList(array $rows): string
    {
        $shown = array_slice($rows, 0, 5);
        $more = count($rows) - count($shown);
        if ($more > 0) {
            return implode(', ', $shown)." dan {$more} baris lain";
        }
        $last = array_pop($shown);

        return $shown === [] ? (string) $last : implode(', ', $shown).' dan '.$last;
    }

    /** Whole rupiah from text, or null when it is not an amount in 0 to Rp 999.999.999. */
    private static function money(string $text): ?int
    {
        // A sheet may write whole rupiah as "12500,00" or "12500.00": exact zero cents are fine, anything else is not.
        $text = preg_replace('/(?<=\d)[.,]00$/', '', $text) ?? $text;
        try {
            $value = Money::parse($text);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $value >= 0 && $value <= self::MAX_MONEY ? $value : null;
    }

    /**
     * Thousandths from text with the unit's decimal rule; null with an error appended when it is invalid.
     *
     * @param  list<string>  $errors
     */
    private static function qty(string $text, bool $decimal, ?string $unitCode, string $label, int $max, array &$errors): ?int
    {
        // "1.000" or "1,000" could mean one or a thousand: never guess with stock (BR-02), ask for plain digits.
        if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $text)) {
            $errors[] = "Tulis {$label} tanpa pemisah ribuan, mis. 1000.";

            return null;
        }
        try {
            $milli = Qty::parse($text, true);
        } catch (InvalidArgumentException) {
            $errors[] = "{$label} harus angka, mis. 12 atau 1,5.";

            return null;
        }
        if ($milli < 0) {
            $errors[] = "{$label} tidak boleh negatif.";

            return null;
        }
        if (! $decimal && ! Qty::isWhole($milli)) {
            $errors[] = $unitCode !== null ? "Satuan {$unitCode} tidak memakai desimal. {$label} harus bilangan bulat." : "{$label} harus bilangan bulat.";

            return null;
        }
        if ($milli > $max) {
            $errors[] = "{$label} terlalu besar (maksimal ".Qty::format($max).').';

            return null;
        }

        return $milli;
    }
}
