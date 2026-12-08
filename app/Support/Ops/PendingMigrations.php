<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The migration files this image carries that the database has not run (docs/09 §5). kasir:migrate
 * prints and hashes them, and /up answers 503 while any exist, so a release merged before its
 * migration was authorized never becomes healthy and the previous container keeps serving.
 */
class PendingMigrations
{
    public const CACHE_KEY = 'kasir.schema_current';

    /** Seconds /up remembers that the schema is current. */
    public const CACHE_SECONDS = 60;

    /**
     * Pending migrations, name => file path, in run order.
     *
     * @return array<string, string>
     */
    public function pending(?string $connection = null): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);
        $ran = $connection === null
            ? $this->ran($migrator)
            : $migrator->usingConnection($connection, fn () => $this->ran($migrator));

        return array_diff_key($files, array_flip($ran));
    }

    /** SHA-256 of the sorted names joined by a line feed: what a release pull request lists and --expect checks. */
    public static function hash(array $names): string
    {
        sort($names, SORT_STRING);

        return hash('sha256', implode("\n", $names));
    }

    /**
     * True when no migration file is missing from the database. A true answer is cached for 60 seconds;
     * a database error answers false and is not cached.
     */
    public function isCurrent(): bool
    {
        try {
            if (Cache::get(self::CACHE_KEY) === true) {
                return true;
            }
            $current = $this->pending() === [];
            if ($current) {
                Cache::put(self::CACHE_KEY, true, self::CACHE_SECONDS);
            }

            return $current;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function ran($migrator): array
    {
        return $migrator->repositoryExists() ? array_values($migrator->getRepository()->getRan()) : [];
    }
}
