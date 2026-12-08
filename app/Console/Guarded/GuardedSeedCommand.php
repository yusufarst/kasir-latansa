<?php

namespace App\Console\Guarded;

use App\Support\Ops\DestructiveGuard;
use Illuminate\Database\Console\Seeds\SeedCommand;

/** db:seed, refused on a production database and on any database that holds a sale (docs/09 §4). */
class GuardedSeedCommand extends SeedCommand
{
    use RefusesOnProtectedDatabase;

    protected function guardRefusal(): ?string
    {
        return app(DestructiveGuard::class)->seedRefusal('db:seed', $this->option('database') ?: null);
    }
}
