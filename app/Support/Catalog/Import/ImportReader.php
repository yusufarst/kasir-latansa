<?php

namespace App\Support\Catalog\Import;

use DateTimeInterface;
use Spatie\SimpleExcel\SimpleExcelReader;
use Throwable;
use ZipArchive;

/**
 * Reads a product import file (CAP-12, D-07, IMP-PREVIEW): the first sheet of an .xlsx or a UTF-8 .csv
 * (BOM allowed, comma or semicolon detected), at most 2 MB and 5,000 product rows. Rows come back as
 * text by field, with their spreadsheet row number; nothing is written anywhere and the file is parsed
 * here and never kept. Blank rows are skipped, so row numbers match what the owner sees in Excel.
 */
final class ImportReader
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    /** Physical rows read before giving up, so a sheet of a million blank rows cannot hold a worker. */
    private const MAX_SCANNED_ROWS = 20_000;

    /** Largest unpacked size of an .xlsx, against zip bombs inside a 2 MB file. */
    private const MAX_UNPACKED_BYTES = 64 * 1024 * 1024;

    private const MAX_COLUMNS = 40;

    /** Template headers by field, in template order. */
    public const HEADERS = [
        'name' => 'Nama produk',
        'code' => 'Kode produk',
        'barcode' => 'Barcode',
        'category' => 'Kategori',
        'unit' => 'Satuan',
        'price' => 'Harga jual',
        'min_stock' => 'Stok minimum',
        'opening' => 'Stok awal',
        'cost' => 'Harga beli',
    ];

    /** The columns a file must have; their cells may stay empty only where the rules say so. */
    public const REQUIRED = ['name', 'price'];

    /** Other spellings of a header, compared after lowercasing and dropping everything but letters and digits. */
    private const SYNONYMS = [
        'namaproduk' => 'name', 'nama' => 'name', 'namabarang' => 'name', 'name' => 'name',
        'kodeproduk' => 'code', 'kode' => 'code', 'sku' => 'code', 'code' => 'code',
        'barcode' => 'barcode', 'barkode' => 'barcode',
        'kategori' => 'category', 'category' => 'category',
        'satuan' => 'unit', 'unit' => 'unit',
        'hargajual' => 'price', 'harga' => 'price', 'price' => 'price',
        'stokminimum' => 'min_stock', 'stokmin' => 'min_stock', 'minimumstok' => 'min_stock',
        'stokawal' => 'opening', 'stok' => 'opening', 'openingstock' => 'opening',
        'hargabeli' => 'cost', 'cost' => 'cost',
    ];

    /**
     * @return array{rows: list<array{row: int, cells: array<string, string>}>, ignored: list<string>}
     *
     * @throws ImportFileException
     */
    public static function read(string $path, string $extension): array
    {
        $extension = strtolower($extension);
        if (! in_array($extension, ['xlsx', 'csv'], true)) {
            throw new ImportFileException('Format file harus .xlsx atau .csv.');
        }
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            throw new ImportFileException('File kosong.');
        }
        if ($size > self::MAX_BYTES) {
            throw new ImportFileException('File terlalu besar. Maksimal 2 MB.');
        }

        try {
            $reader = $extension === 'xlsx' ? self::xlsx($path) : self::csv($path);
            $rows = [];
            $columns = null;
            $ignored = [];
            $scanned = 0;

            foreach ($reader->getRows() as $index => $values) {
                if (++$scanned > self::MAX_SCANNED_ROWS) {
                    throw new ImportFileException('File terlalu besar. Maksimal 5.000 baris.');
                }
                $texts = array_map(self::text(...), array_slice(array_values((array) $values), 0, self::MAX_COLUMNS));
                if (implode('', $texts) === '') {
                    continue;
                }
                if ($columns === null) {
                    [$columns, $ignored] = self::columns($texts);

                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw new ImportFileException('File terlalu besar. Maksimal 5.000 baris.');
                }
                $cells = array_fill_keys(array_keys(self::HEADERS), '');
                foreach ($columns as $position => $field) {
                    $cells[$field] = $texts[$position] ?? '';
                }
                // $index counts physical rows from 0 with the header on row 1 of the sheet.
                $rows[] = ['row' => (int) $index + 1, 'cells' => $cells];
            }
        } catch (ImportFileException $e) {
            throw $e;
        } catch (Throwable) {
            throw new ImportFileException($extension === 'xlsx'
                ? 'File Excel tidak bisa dibaca. Simpan ulang sebagai .xlsx atau pakai template.'
                : 'File CSV tidak bisa dibaca. Simpan ulang sebagai CSV UTF-8 atau pakai template.');
        }

        if ($columns === null) {
            throw new ImportFileException('File kosong.');
        }
        if ($rows === []) {
            throw new ImportFileException('File tidak berisi produk.');
        }

        return ['rows' => $rows, 'ignored' => $ignored];
    }

    private static function xlsx(string $path): SimpleExcelReader
    {
        $head = (string) @file_get_contents($path, false, null, 0, 4);
        $zip = new ZipArchive;
        if (! str_starts_with($head, "PK\x03\x04") || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImportFileException('File ini bukan Excel (.xlsx) yang valid.');
        }
        $unpacked = 0;
        $hasSheets = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $unpacked += (int) ($stat['size'] ?? 0);
            $hasSheets = $hasSheets || str_starts_with((string) ($stat['name'] ?? ''), 'xl/worksheets/');
        }
        $zip->close();
        if ($unpacked > self::MAX_UNPACKED_BYTES) {
            throw new ImportFileException('File terlalu besar. Maksimal 2 MB.');
        }
        if (! $hasSheets) {
            throw new ImportFileException('File ini bukan Excel (.xlsx) yang valid.');
        }

        return SimpleExcelReader::create($path, 'xlsx')->noHeaderRow()->preserveEmptyRows();
    }

    private static function csv(string $path): SimpleExcelReader
    {
        $content = (string) @file_get_contents($path);
        if (str_contains($content, "\0") || ! mb_check_encoding($content, 'UTF-8')) {
            throw new ImportFileException('File CSV harus berformat UTF-8. Di Excel pilih Simpan sebagai "CSV UTF-8".');
        }

        return SimpleExcelReader::create($path, 'csv')->noHeaderRow()->preserveEmptyRows()->useDelimiter(self::delimiter($content));
    }

    /** The delimiter of the first non-empty line: whichever of ; and , appears more outside quotes (a tie is a comma). */
    public static function delimiter(string $content): string
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $commas = $semicolons = 0;
        $quoted = false;
        $length = min(strlen($content), 65_536);
        for ($i = 0; $i < $length; $i++) {
            $c = $content[$i];
            if ($c === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && ($c === "\n" || $c === "\r")) {
                if ($commas + $semicolons > 0 || $i === 0) {
                    break;
                }
            } elseif (! $quoted && $c === ',') {
                $commas++;
            } elseif (! $quoted && $c === ';') {
                $semicolons++;
            }
        }

        return $semicolons > $commas ? ';' : ',';
    }

    /**
     * Maps the header row to fields.
     *
     * @param  list<string>  $headers
     * @return array{0: array<int, string>, 1: list<string>} field by position, and the headers that were not recognised
     *
     * @throws ImportFileException
     */
    private static function columns(array $headers): array
    {
        $fields = [];
        $ignored = [];
        foreach ($headers as $position => $header) {
            if ($header === '') {
                continue;
            }
            $key = preg_replace('/[^a-z0-9]+/', '', mb_strtolower($header)) ?? '';
            $field = self::SYNONYMS[$key] ?? null;
            if ($field === null) {
                $ignored[] = $header;

                continue;
            }
            if (in_array($field, $fields, true)) {
                throw new ImportFileException('Kolom "'.self::HEADERS[$field].'" muncul lebih dari satu kali.');
            }
            $fields[$position] = $field;
        }
        $missing = array_values(array_diff(self::REQUIRED, $fields));
        if ($missing !== []) {
            throw new ImportFileException('Kolom wajib belum ada: '.implode(', ', array_map(fn (string $f) => self::HEADERS[$f], $missing)).'. Pakai template.');
        }

        return [$fields, $ignored];
    }

    /** A cell as trimmed text; whole numbers lose their ".0", other numbers keep at most three decimals. */
    private static function text(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return '';
            }

            return floor($value) === $value && abs($value) < 1.0e15
                ? number_format($value, 0, '', '')
                : rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        }
        $text = is_scalar($value) ? (string) $value : '';

        return trim(preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $text) ?? $text);
    }
}
