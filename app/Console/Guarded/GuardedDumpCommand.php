<?php

namespace App\Console\Guarded;

use App\Support\Ops\DestructiveGuard;
use Illuminate\Database\Console\DumpCommand;

/**
 * schema:dump is read-only, but with --prune it deletes the migration files, which the append-only
 * migration history of production never allows (docs/09 §5). Only --prune is guarded.
 */
class GuardedDumpCommand extends DumpCommand
{
    use RefusesOnProtectedDatabase;

    protected function guardRefusal(): ?string
    {
        return $this->option('prune')
            ? app(DestructiveGuard::class)->destructiveRefusal('schema:dump --prune', $this->option('database') ?: null)
            : null;
    }
}
