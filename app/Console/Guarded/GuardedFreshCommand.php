<?php

namespace App\Console\Guarded;

use Illuminate\Database\Console\Migrations\FreshCommand;

/** migrate:fresh, refused on a production database (docs/09 §4). */
class GuardedFreshCommand extends FreshCommand
{
    use RefusesOnProtectedDatabase;
}
