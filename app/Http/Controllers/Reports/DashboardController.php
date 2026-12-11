<?php

namespace App\Http\Controllers\Reports;

use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Reports\Dashboard;
use App\Support\Reports\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** dashboard (SCR-HOME): composed by role per permissions.json start_pages (W-12, W-12A); period per DateRange (VS16-B). */
class DashboardController
{
    public function __invoke(Request $request, OutletContext $outlet): Response
    {
        abort_if($outlet->id() === null, 404);
        $user = $request->user();
        $now = CarbonImmutable::now('Asia/Jakarta');
        // VS16-B (REV-12): a preset or a custom WIB range; an invalid one shows today with the reason (`range.error`).
        [$range, $error] = DateRange::resolve($this->text($request, 'period'), $this->text($request, 'from'), $this->text($request, 'to'), $now);
        $dashboard = new Dashboard($user, [$outlet->id()], $now);
        $composition = Permissions::contract()['start_pages'][$user->role]['composition'] ?? 'executive';

        return Inertia::render('dashboard', ($composition === 'operational' ? $dashboard->operational() : $dashboard->executive($range, $error))
            + ['outlet' => ['id' => $outlet->id(), 'name' => $outlet->current()->name]]);
    }

    /** A query value as a short string, or null (arrays and long values are not a period). */
    private function text(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && strlen($value) <= 20 ? $value : null;
    }
}
