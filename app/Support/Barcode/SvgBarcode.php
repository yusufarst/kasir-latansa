<?php

namespace App\Support\Barcode;

/**
 * Renders a module string as an inline SVG sized in millimetres, so a print at 100 % scale puts every
 * module at its physical width (COMMON-STANDARD §8 IS-21, docs/04 PR-02). The bars are one path with
 * crisp edges; black only. Sizes are whole micrometres (no floating point).
 */
final class SvgBarcode
{
    /**
     * @param  string  $bits  '1' bar, '0' space, quiet zones excluded
     * @param  int  $moduleUm  module width in micrometres (250 = 0.25 mm)
     * @param  int  $heightUm  bar height in micrometres
     * @param  int  $quiet  quiet zone in modules on each side
     */
    public static function render(string $bits, int $moduleUm, int $heightUm, int $quiet = 10, string $label = ''): string
    {
        $total = strlen($bits) + 2 * $quiet;
        $path = '';
        $length = strlen($bits);
        for ($i = 0; $i < $length;) {
            if ($bits[$i] !== '1') {
                $i++;

                continue;
            }
            $start = $i;
            while ($i < $length && $bits[$i] === '1') {
                $i++;
            }
            $path .= 'M'.($quiet + $start).' 0h'.($i - $start).'v1h-'.($i - $start).'z';
        }

        $aria = $label === '' ? 'aria-hidden="true"' : 'role="img" aria-label="'.e($label).'"';

        return '<svg xmlns="http://www.w3.org/2000/svg" class="barcode" '.$aria
            .' width="'.self::mm($total * $moduleUm).'mm" height="'.self::mm($heightUm).'mm"'
            .' viewBox="0 0 '.$total.' 1" preserveAspectRatio="none" shape-rendering="crispEdges">'
            .'<path fill="#000" d="'.$path.'"/></svg>';
    }

    /** Total width in micrometres including both quiet zones. */
    public static function widthUm(string $bits, int $moduleUm, int $quiet = 10): int
    {
        return (strlen($bits) + 2 * $quiet) * $moduleUm;
    }

    /** 12345 µm becomes "12.345" (trailing zeros dropped). */
    public static function mm(int $um): string
    {
        $text = intdiv($um, 1000).'.'.str_pad((string) ($um % 1000), 3, '0', STR_PAD_LEFT);

        return rtrim(rtrim($text, '0'), '.');
    }
}
