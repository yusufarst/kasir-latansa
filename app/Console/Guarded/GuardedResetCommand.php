<?php

namespace App\Console\Guarded;

use Illuminate\Database\Console\Migrations\ResetCommand;

/** migrate:reset, refused on a production database (docs/09 §4). */
class GuardedResetCommand extends ResetCommand
{
    use RefusesOnProtectedDatabase;
}
