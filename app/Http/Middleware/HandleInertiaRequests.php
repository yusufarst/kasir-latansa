<?php

namespace App\Http\Middleware;

use App\Models\Shift;
use App\Support\Brand;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Shared props carry the user, effective permissions, flags and scope, so the
 * UI hides what the server would refuse (COMMON-STANDARD §3.6). "routes"
 * lists the registered contract routes so navigation never links to a page
 * that does not exist yet.
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'role' => $user->role,
                    'roleLabel' => $user->roleEnum()->label(),
                    'twoFactor' => $user->two_factor_confirmed_at !== null,
                ] : null,
                'permissions' => Permissions::forUser($user),
            ],
            'flags' => [
                'discount' => Permissions::flagOn('KASIR_DISCOUNT'),
                'costing' => Permissions::flagOn('KASIR_COSTING'),
            ],
            'outlet' => fn () => ($o = app(OutletContext::class)->current()) ? ['id' => $o->id, 'code' => $o->code, 'name' => $o->name] : null,
            // SHELL-SHIFT-MENU (docs/04 §5.2): the user's own OPEN or COUNTED shift at the active outlet, for the chip.
            'ownShift' => fn () => $this->ownShift($request),
            'brand' => Brand::available(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'twoFactorRequired' => EnsureOwnerTwoFactor::pending($user),
        ];
    }

    /** @return array{id: int, status: string, openedAt: string}|null */
    private function ownShift(Request $request): ?array
    {
        $user = $request->user();
        $outlet = app(OutletContext::class)->current();
        if ($user === null || $outlet === null || ! Permissions::has($user, 'shift.own')) {
            return null;
        }
        $shift = Shift::query()->where('user_id', $user->id)->where('outlet_id', $outlet->id)
            ->whereIn('status', ['OPEN', 'COUNTED'])->first(['id', 'status', 'opened_at']);

        return $shift ? ['id' => $shift->id, 'status' => $shift->status, 'openedAt' => $shift->opened_at->toIso8601String()] : null;
    }
}
