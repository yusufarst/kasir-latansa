<?php

namespace App\Console\Guarded;

use Illuminate\Database\Console\WipeCommand;

/** db:wipe, refused on a production database (docs/09 §4). */
class GuardedWipeCommand extends WipeCommand
{
    use RefusesOnProtectedDatabase;
}
