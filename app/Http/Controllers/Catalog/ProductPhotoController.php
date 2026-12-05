<?php

namespace App\Http\Controllers\Catalog;

use App\Support\Catalog\ProductPhotos;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** products.photo: private, immutable photo files named by their hash (COMMON-STANDARD §3.7, §11). */
class ProductPhotoController
{
    public function __invoke(string $file): BinaryFileResponse
    {
        abort_unless(preg_match(ProductPhotos::NAME_PATTERN, $file) === 1, 404);
        $path = Storage::disk('local')->path('products/'.$file);
        abort_unless(is_file($path), 404);

        // BinaryFileResponse defaults to public caching; these photos are private to signed-in users.
        $response = response()->file($path, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(31536000);
        $response->setImmutable();

        return $response;
    }
}
