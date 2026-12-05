<?php

namespace App\Support\Catalog;

use App\Support\ApiError;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;

/**
 * Product photos (COMMON-STANDARD §3.7, docs/02 §4): typed by content, at most 10 MB and 24 megapixels
 * (read from the header before decoding), EXIF orientation applied, re-encoded without metadata into
 * products/{sha256}.webp (≤ 1600 px), -thumb.webp (320 px square) and -card.webp (640 px square),
 * with intervention/image on gd (COMMON-STANDARD §2).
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
        // Orientation applied on decode, animation reduced to its first frame, metadata stripped on
        // encode, transparency drawn on white as the browser shrink does.
        $manager = ImageManager::usingDriver(GdDriver::class, autoOrientation: true, decodeAnimation: false, strip: true, backgroundColor: 'ffffff');
        try {
            $source = $manager->decodePath($path)->fillTransparentAreas();
        } catch (ImageException) {
            throw ValidationException::withMessages([$field => 'Format foto harus JPG, PNG, atau WebP.']);
        }

        $main = (clone $source)->scaleDown(self::MAIN_EDGE, self::MAIN_EDGE)->encodeUsingFormat(Format::WEBP, quality: self::QUALITY)->toString();
        $sha256 = hash('sha256', $main);
        $disk = Storage::disk('local');
        $disk->put(self::path($sha256), $main);
        foreach (self::VARIANTS as $variant => $size) {
            $disk->put(self::path($sha256, $variant), (clone $source)->cover($size, $size)->encodeUsingFormat(Format::WEBP, quality: self::QUALITY)->toString());
        }

        return $sha256;
    }
}
