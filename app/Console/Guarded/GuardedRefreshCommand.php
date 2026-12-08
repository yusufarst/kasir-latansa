<?php

namespace App\Console\Guarded;

use Illuminate\Database\Console\Migrations\RefreshCommand;

/** migrate:refresh, refused on a production database (docs/09 §4). */
class GuardedRefreshCommand extends RefreshCommand
{
    use RefusesOnProtectedDatabase;
}
