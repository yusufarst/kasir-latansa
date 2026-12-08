<?php

namespace App\Support\Ops;

use Closure;
use Throwable;

/**
 * The code layer of docs/09 §4. Decides whether a destructive artisan command or a seeder may run
 * against a database. The guarded commands (App\Console\Guarded) and DemoSeeder ask it at run time, so
 * the answer follows the database actually connected, never only APP_ENV.
 *
 * - fresh, refresh, reset, rollback, wipe and `schema:dump --prune` are refused when APP_ENV is
 *   production, or the database identity says production, or the identity is missing and the database
 *   holds sales.
 * - db:seed and DemoSeeder are refused on any of those, and also on a database with any sale whatever
 *   its identity says.
 * - plain `migrate` is refused on those same databases unless it was started by kasir:migrate, which
 *   runs as the migrator role after the hash, backup and destructive-migration checks.
 *
 * When the identity cannot be read at all the answer is a refusal: an unreadable database is never
 * assumed disposable.
 */
final class DestructiveGuard
{
    /** Depth of kasir:migrate calls in this process; plain `migrate` is allowed while it is above zero. */
    private static int $migrateDepth = 0;

    public function __construct(private readonly SystemIdentity $identity) {}

    /** Why fresh, refresh, reset, rollback, wipe or schema:dump --prune must not run, or null. */
    public function destructiveRefusal(string $command, ?string $connection = null): ?string
    {
        $why = $this->protectedBecause($connection);

        return $why === null ? null : "Refused: {$command} would destroy data and {$why} (docs/09 §4). Production is fixed forward, never reset.";
    }

    /** Why db:seed or DemoSeeder must not run, or null. */
    public function seedRefusal(string $command = 'db:seed', ?string $connection = null): ?string
    {
        $why = $this->protectedBecause($connection);
        if ($why === null) {
            try {
                $why = $this->identity->hasSales($connection) ? 'the database already holds sales' : null;
            } catch (Throwable $e) {
                $why = 'the database cannot be read ('.class_basename($e).')';
            }
        }

        return $why === null ? null : "Refused: {$command} writes synthetic data and {$why} (docs/09 §4).";
    }

    /** Why plain `migrate` must not run, or null. kasir:migrate is the only way on a production database. */
    public function migrateRefusal(?string $connection = null): ?string
    {
        if (self::$migrateDepth > 0) {
            return null;
        }
        $why = $this->protectedBecause($connection);

        return $why === null ? null : "Refused: migrate cannot run directly because {$why}. Use kasir:migrate (docs/09 §5).";
    }

    /** Runs the callback with plain `migrate` allowed; only kasir:migrate calls this. */
    public static function allowingMigrate(Closure $callback): mixed
    {
        self::$migrateDepth++;
        try {
            return $callback();
        } finally {
            self::$migrateDepth--;
        }
    }

    /** The reason the database counts as production, or null when it may be treated as disposable. */
    private function protectedBecause(?string $connection): ?string
    {
        if (app()->isProduction()) {
            return 'APP_ENV is production';
        }
        try {
            $state = $this->identity->state($connection, fresh: true);
            if ($state === SystemIdentity::PRODUCTION) {
                return 'the database identity says production';
            }
            if ($state === SystemIdentity::UNKNOWN && $this->identity->hasSales($connection)) {
                return 'the database has no identity row but holds sales';
            }
        } catch (Throwable $e) {
            return 'the database identity cannot be read ('.class_basename($e).')';
        }

        return null;
    }
}
