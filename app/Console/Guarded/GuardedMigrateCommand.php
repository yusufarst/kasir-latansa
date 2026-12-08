<?php

namespace App\Console\Guarded;

use App\Support\Ops\DestructiveGuard;
use Illuminate\Database\Console\Migrations\MigrateCommand;

/**
 * Plain `migrate` on a production database is refused (docs/09 §4): production schema changes run
 * only through kasir:migrate, which checks the pending hash, the backup and the destructive scan and
 * then allows this command inside its own process.
 */
class GuardedMigrateCommand extends MigrateCommand
{
    public function handle()
    {
        $refusal = app(DestructiveGuard::class)->migrateRefusal($this->option('database') ?: null);
        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        return parent::handle();
    }
}
