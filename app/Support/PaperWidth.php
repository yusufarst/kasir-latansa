<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The roll width of a print view (docs/04 PR-01, KASIR-DEF-002): `?width=80` from the device settings of
 * Perangkat ini (`kasir.device.v1`), else the 58 mm default. Any other value falls back to 58.
 */
final class PaperWidth
{
    public const DEFAULT = 58;

    public static function of(Request $request): int
    {
        return (int) $request->query('width') === 80 ? 80 : self::DEFAULT;
    }
}
