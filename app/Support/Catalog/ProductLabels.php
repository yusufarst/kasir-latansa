<?php

namespace App\Support\Catalog;

use App\Support\Barcode\Code128;
use App\Support\Barcode\Ean13;
use App\Support\Barcode\SvgBarcode;
use Illuminate\Validation\ValidationException;

/**
 * Product label geometry and barcode choice (CAP-16, docs/04 PR-07, COMMON-STANDARD §8 IS-21):
 * Code 128 for the internal code and for other barcodes, EAN-13 or UPC-A for manufacturer codes with a
 * valid check digit. Modules are 0.375 mm (three dots at 203 dpi, above the 0.33 mm minimum), falling back
 * to 0.33 mm when a code does not fit; bars are 12 mm high (minimum 10 mm) and each side has a quiet zone
 * of 10 modules. A code that does not fit at 0.33 mm is refused, never shrunk below the minimum.
 */
final class ProductLabels
{
    public const MIN_QTY = 1;

    public const MAX_QTY = 200;

    public const SIZES = ['58', '80', 'a4'];

    /** Labels per A4 sheet: 3 columns of 70 mm by 8 rows of 37 mm. */
    public const PER_SHEET = 24;

    public const HEIGHT_UM = 12_000;

    private const MODULES_UM = [375, 330];

    /** Space for the bars and quiet zones in micrometres: the printable roll width, or a 70 mm cell minus its padding. */
    private const CONTENT_UM = ['58' => 48_000, '80' => 72_000, 'a4' => 66_000];

    /** Page or cell width in millimetres, for the print stylesheet. */
    private const PAGE_MM = ['58' => 58, '80' => 80, 'a4' => 70];

    public static function pageMm(string $size): int
    {
        return self::PAGE_MM[$size];
    }

    public static function contentMm(string $size): string
    {
        return SvgBarcode::mm(self::CONTENT_UM[$size]);
    }

    /**
     * The barcode of a code at a label size.
     *
     * @return array{type: string, caption: string, svg: string}
     *
     * @throws ValidationException when the code cannot be written or does not fit
     */
    public static function barcode(string $code, string $size): array
    {
        if (Ean13::isEan13($code)) {
            $type = 'ean13';
            $bits = Ean13::bits($code);
        } elseif (Ean13::isUpcA($code)) {
            // The same bars as the EAN-13 with a leading zero.
            $type = 'upca';
            $bits = Ean13::bits('0'.$code);
        } elseif (Code128::supports($code)) {
            $type = 'code128';
            $bits = Code128::bits($code);
        } else {
            throw ValidationException::withMessages(['code' => 'Kode ini tidak bisa dibuat menjadi barcode.']);
        }

        foreach (self::MODULES_UM as $moduleUm) {
            if (SvgBarcode::widthUm($bits, $moduleUm) <= self::CONTENT_UM[$size]) {
                return [
                    'type' => $type,
                    'caption' => $code,
                    'svg' => SvgBarcode::render($bits, $moduleUm, self::HEIGHT_UM, 10),
                ];
            }
        }

        throw ValidationException::withMessages(['code' => 'Kode terlalu panjang untuk label ini.']);
    }
}
