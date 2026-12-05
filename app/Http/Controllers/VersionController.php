<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** Release smoke check: returns the build SHA only (COMMON-STANDARD §3.6). */
class VersionController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['version' => (string) config('kasir.version')])
            ->header('Cache-Control', 'no-store');
    }
}
