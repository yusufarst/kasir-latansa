<?php

namespace App\Http\Controllers\Admin;

use Inertia\Inertia;
use Inertia\Response;

/** SCR-ADMIN: the settings hub; each section link appears once its slice is built and permitted. */
class AdminController
{
    public function __invoke(): Response
    {
        return Inertia::render('admin/index');
    }
}
