<?php

namespace App\Support;

/** Locates the private logo files branding/{lockup|mark}.{svg|png} on the files volume (D-10). */
final class Brand
{
    public const VARIANTS = ['lockup', 'mark'];

    public static function file(string $variant): ?string
    {
        if (! in_array($variant, self::VARIANTS, true)) {
            return null;
        }
        foreach (['svg', 'png'] as $ext) {
            $path = storage_path("app/private/branding/{$variant}.{$ext}");
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return array{lockup: bool, mark: bool} */
    public static function available(): array
    {
        return ['lockup' => self::file('lockup') !== null, 'mark' => self::file('mark') !== null];
    }
}
