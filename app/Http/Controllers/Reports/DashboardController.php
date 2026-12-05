<?php

namespace App\Http\Controllers\Reports;

use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Reports\Dashboard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** dashboard (SCR-HOME): composed by role per permissions.json start_pages (W-12, W-12A). */
class DashboardController
{
    public function __invoke(Request $request, OutletContext $outlet): Response
    {
        abort_if($outlet->id() === null, 404);
        $user = $request->user();
        $period = array_key_exists((string) $request->query('period'), Dashboard::PERIODS) ? (string) $request->query('period') : 'today';
        $dashboard = new Dashboard($user, [$outlet->id()], CarbonImmutable::now('Asia/Jakarta'));
        $composition = Permissions::contract()['start_pages'][$user->role]['composition'] ?? 'executive';

        return Inertia::render('dashboard', ($composition === 'operational' ? $dashboard->operational() : $dashboard->executive($period))
            + ['outlet' => ['id' => $outlet->id(), 'name' => $outlet->current()->name]]);
    }
}
