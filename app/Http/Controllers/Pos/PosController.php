<?php

namespace App\Http\Controllers\Pos;

use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-POS (docs/04 §9): the Kasir screen. The catalog itself comes from catalog.index (ETag), so the
 * page carries only the shift state, the payment methods and what the cashier may do.
 */
class PosController
{
    public function index(Request $request, OutletContext $context): Response
    {
        $user = $request->user();
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        $shift = DB::table('shifts')->where('user_id', $user->id)->where('outlet_id', $outlet->id)
            ->whereIn('status', ['OPEN', 'COUNTED'])->first(['id', 'status', 'opening_float', 'opened_at', 'business_date']);
        // BR-09: the opening float is suggested from the cashier's previous shift at this outlet.
        $previousFloat = $shift ? null : DB::table('shifts')->where('user_id', $user->id)->where('outlet_id', $outlet->id)
            ->orderByDesc('id')->value('opening_float');

        return Inertia::render('pos/index', [
            'outlet' => ['id' => $outlet->id, 'code' => $outlet->code, 'name' => $outlet->name],
            'shift' => $shift ? [
                'id' => $shift->id,
                'status' => $shift->status,
                'openingFloat' => (int) $shift->opening_float,
                'openedAt' => $shift->opened_at,
                'businessDate' => $shift->business_date,
            ] : null,
            'suggestedFloat' => (int) ($previousFloat ?? 0),
            'paymentMethods' => DB::table('payment_methods')->where('is_active', true)->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'name', 'kind', 'requires_reference'])
                ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'kind' => $m->kind, 'requiresReference' => (bool) $m->requires_reference])->all(),
            // Category chips of the catalog grid (POS-CATEGORY); products come from catalog.index.
            'categories' => DB::table('categories')->where('is_active', true)->orderByRaw('lower(name)')->get(['id', 'name'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all(),
            'can' => ['reprint' => Permissions::allows($user, 'sales.reprint')],
        ]);
    }
}
