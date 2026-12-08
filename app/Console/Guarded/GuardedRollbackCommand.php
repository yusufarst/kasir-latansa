<?php

namespace App\Console\Guarded;

use Illuminate\Database\Console\Migrations\RollbackCommand;

/** migrate:rollback, refused on a production database (docs/09 §4). */
class GuardedRollbackCommand extends RollbackCommand
{
    use RefusesOnProtectedDatabase;
}
