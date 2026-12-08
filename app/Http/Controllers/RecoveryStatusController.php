<?php

namespace App\Http\Controllers;

use App\Support\Backup\Recovery\RecoveryControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * SCR-MAINTENANCE (`recovery.status`, /pemulihan): the public progress page of a recovery (docs/09 §9
 * step 6). It carries no business data and touches neither the database nor the session, because a
 * recovery replaces the database underneath it: the progress comes from `control/recovery.json`. A
 * JSON request (the page polls itself) gets the same state as data.
 */
class RecoveryStatusController
{
    public function __invoke(Request $request): Response|JsonResponse
    {
        $status = RecoveryControl::publicView(RecoveryControl::read());

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['status' => $status])->header('Cache-Control', 'no-store');
        }

        return Inertia::render('recovery/status', ['status' => $status])->toResponse($request)->header('Cache-Control', 'no-store');
    }
}
