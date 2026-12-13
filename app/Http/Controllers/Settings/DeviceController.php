<?php

namespace App\Http\Controllers\Settings;

use App\Support\OutletContext;
use App\Support\PaperWidth;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-DEVICE, Perangkat ini (DEV-*): scanner and printer settings live in this browser only (localStorage
 * `kasir.device.v1`); the server renders the test receipt at the chosen width from the saved outlet text.
 */
class DeviceController
{
    public function edit(): Response
    {
        return Inertia::render('settings/device');
    }

    public function testReceipt(Request $request, OutletContext $context): HttpResponse
    {
        return response()->view('print.test', ['outlet' => $context->current(), 'user' => $request->user(), 'paperWidth' => PaperWidth::of($request)])
            ->header('Cache-Control', 'private, no-store');
    }
}
