<?php

namespace App\Http\Controllers;

use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/** Redirects to the role's start page (permissions.json start_pages). */
class LandingController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $route = Permissions::startRoute($request->user()->role);

        return redirect()->route(Route::has($route) ? $route : 'profile.edit');
    }
}
