<?php

namespace App\Support\Barcode;

/**
 * The receipt code (CAP-25, docs/04 PR-02): the sale number without dashes as Code 128, module 0.25 mm
 * (two dots at 203 dpi), bars 10 mm high (at least 8 mm), quiet zones of 10 modules, so it fits 58 mm paper.
 * Scanning it gives the number without dashes, which the sale lookup accepts (SaleController::find).
 */
final class ReceiptCode
{
    public const MODULE_UM = 250;

    public const HEIGHT_UM = 10_000;

    /** LTS1-261205-0007 becomes LTS12612050007. */
    public static function fromNumber(string $number): string
    {
        return str_replace('-', '', mb_strtoupper(trim($number)));
    }

    /** The inline SVG of a sale number, or an empty string when the number cannot be written as Code 128. */
    public static function svg(string $number): string
    {
        $code = self::fromNumber($number);
        if (! Code128::supports($code)) {
            return '';
        }

        return SvgBarcode::render(Code128::bits($code), self::MODULE_UM, self::HEIGHT_UM, 10, 'Kode struk '.$number);
    }
}
