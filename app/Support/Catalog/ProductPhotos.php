<?php

namespace App\Support\Catalog;

use App\Support\ApiError;
use GdImage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Product photos (COMMON-STANDARD §3.7, docs/02 §4): typed by content, at most 10 MB and 24 megapixels
 * (read from the header before decoding), EXIF orientation applied, re-encoded without metadata into
 * products/{sha256}.webp (≤ 1600 px), -thumb.webp (320 px square) and -card.webp (640 px square).
 *
 * Interim implementation on PHP's gd functions: COMMON-STANDARD §2 names intervention/image on gd,
 * which could not be installed while GitHub downloads were blocked in this session (docs/08 §8).
 * The behaviour and the files are the same; swapping the encoder is local to this class.
 */
final class ProductPhotos
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_PIXELS = 24_000_000;

    private const TYPES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    private const MAIN_EDGE = 1600;

    private const VARIANTS = ['thumb' => 320, 'card' => 640];

    private const QUALITY = 82;

    public const NAME_PATTERN = '/^[0-9a-f]{64}(-thumb|-card)?\.webp$/';

    /** Checks the upload before anything is decoded; field errors follow RC-02. */
    public static function validate(UploadedFile $file, string $field = 'photo'): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$field => $message]);
        if (! $file->isValid()) {
            $fail('Foto gagal diunggah. Coba lagi.');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            $fail('Ukuran foto maksimal 10 MB. Pilih foto lain.');
        }
        $path = (string) $file->getRealPath();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $info = @getimagesize($path);
        if (! isset(self::TYPES[$mime]) || $info === false || $info[2] !== self::TYPES[$mime]) {
            $fail('Format foto harus JPG, PNG, atau WebP.');
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            $fail('Foto terlalu besar. Maksimal 24 megapiksel.');
        }
    }

    /** Validates, processes under the single slot and writes the files; returns the photo hash. */
    public static function store(UploadedFile $file, string $field = 'photo'): string
    {
        self::validate($file, $field);

        try {
            return Cache::lock('product-photo', 60)->block((int) config('kasir.photo_lock_wait', 10), fn () => self::process((string) $file->getRealPath(), $field));
        } catch (LockTimeoutException) {
            throw new ApiError('BUSY');
        }
    }

    public static function exists(string $sha256): bool
    {
        return Storage::disk('local')->exists(self::path($sha256));
    }

    public static function path(string $sha256, ?string $variant = null): string
    {
        return 'products/'.$sha256.($variant ? "-{$variant}" : '').'.webp';
    }

    /** Restarts the 24-hour clock of app:prune for a photo that a save just unreferenced. */
    public static function release(?string $sha256): void
    {
        if ($sha256 === null) {
            return;
        }
        foreach ([null, ...array_keys(self::VARIANTS)] as $variant) {
            $full = Storage::disk('local')->path(self::path($sha256, $variant));
            if (is_file($full)) {
                @touch($full);
            }
        }
    }

    private static function process(string $path, string $field): string
    {
        $source = @imagecreatefromstring((string) file_get_contents($path));
        if (! $source instanceof GdImage) {
            throw ValidationException::withMessages([$field => 'Format foto harus JPG, PNG, atau WebP.']);
        }
        $source = self::flatten(self::orient($source, $path));

        $main = self::encode(self::fit($source, self::MAIN_EDGE));
        $sha256 = hash('sha256', $main);
        $disk = Storage::disk('local');
        $disk->put(self::path($sha256), $main);
        foreach (self::VARIANTS as $variant => $size) {
            $disk->put(self::path($sha256, $variant), self::encode(self::cover($source, $size)));
        }

        return $sha256;
    }

    /** Applies the EXIF orientation of a JPEG (other formats are stored as drawn). */
    private static function orient(GdImage $image, string $path): GdImage
    {
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };
    }

    /** Draws the photo on white, as the browser shrink does, so transparency never shows as black. */
    private static function flatten(GdImage $image): GdImage
    {
        $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return $canvas;
    }

    private static function fit(GdImage $image, int $edge): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, $edge / max($w, $h));
        if ($scale === 1) {
            return $image;
        }
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    /** A centred square crop scaled to the size. */
    private static function cover(GdImage $image, int $size): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $side = min($w, $h);
        $out = imagecreatetruecolor($size, $size);
        imagecopyresampled($out, $image, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $size, $size, $side, $side);

        return $out;
    }

    private static function encode(GdImage $image): string
    {
        ob_start();
        imagewebp($image, null, self::QUALITY);

        return (string) ob_get_clean();
    }
}
