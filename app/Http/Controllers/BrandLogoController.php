<?php

namespace App\Http\Controllers;

use App\Support\Brand;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * brand.logo (D-10): serves the owner-provisioned private logo from the files
 * volume. The logo is never in the repository, CI artifacts or the image;
 * when missing the client shows the text wordmark.
 */
class BrandLogoController
{
    public function __invoke(string $variant): BinaryFileResponse
    {
        $file = Brand::file($variant);
        abort_if($file === null, 404);

        $svg = str_ends_with($file, '.svg');
        $response = response()->file($file, [
            'Content-Type' => $svg ? 'image/svg+xml' : 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]);
        if ($svg) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }

        return $response;
    }
}
