<?php

namespace App\Http\Middleware;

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
            'brand' => Brand::available(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
