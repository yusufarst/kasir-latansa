<?php

namespace App\Console\Guarded;

use App\Support\Ops\DestructiveGuard;

/**
 * Adds the database-identity half of docs/09 §4 to a Laravel command that already asks
 * `isProhibited()` (the Prohibitable trait, whose static flag carries the APP_ENV half). The check
 * runs inside the command, so it holds however the command is started: the console, Artisan::call,
 * another command's call(), a test.
 */
trait RefusesOnProtectedDatabase
{
    protected function isProhibited(bool $quiet = false)
    {
        if (parent::isProhibited($quiet)) {
            return true;
        }
        $refusal = $this->guardRefusal();
        if ($refusal === null) {
            return false;
        }
        if (! $quiet) {
            $this->components->error($refusal);
        }

        return true;
    }

    /** Why this run is refused, or null. Commands that guard only some runs override it. */
    protected function guardRefusal(): ?string
    {
        return app(DestructiveGuard::class)->destructiveRefusal((string) $this->getName(), $this->option('database') ?: null);
    }
}
