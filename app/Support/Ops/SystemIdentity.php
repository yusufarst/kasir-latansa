<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;

/**
 * Reads and, once, writes the one-row `system_identity` table (docs/09 §4): which app and instance a
 * database belongs to and whether it says `production` or `disposable`. The row is inserted by
 * kasir:install, DemoSeeder and the test harness and never changed by the app (a trigger refuses it).
 *
 * A missing table or row is "unknown", not "disposable": the destructive guards then treat a database
 * that holds any sale as production. Reads use `to_regclass` first so that no failed statement ever
 * aborts a surrounding transaction.
 */
final class SystemIdentity
{
    public const APP = 'kasir-latansa';

    public const PRODUCTION = 'production';

    public const DISPOSABLE = 'disposable';

    public const UNKNOWN = 'unknown';

    /** @var array<string, object|null> */
    private array $rows = [];

    /**
     * The identity row, or null when the table or the row is missing. Cached per instance (one request);
     * pass $fresh to read again, which the destructive guards always do.
     */
    public function row(?string $connection = null, bool $fresh = false): ?object
    {
        $key = $connection ?? '';
        if (! $fresh && array_key_exists($key, $this->rows)) {
            return $this->rows[$key];
        }
        $db = DB::connection($connection);
        $row = null;
        if ($db->selectOne("SELECT to_regclass('system_identity') IS NOT NULL AS present")->present) {
            $row = $db->selectOne('SELECT app, instance_id, environment, numbering_blocked, created_at FROM system_identity LIMIT 1');
        }

        return $this->rows[$key] = $row;
    }

    /** production, disposable or unknown (no table or no row). */
    public function state(?string $connection = null, bool $fresh = false): string
    {
        return $this->row($connection, $fresh)?->environment ?? self::UNKNOWN;
    }

    /** True when the connected database's row says production. */
    public function isProduction(?string $connection = null, bool $fresh = false): bool
    {
        return $this->state($connection, $fresh) === self::PRODUCTION;
    }

    /** True when the database holds at least one sale (its business data). Always read fresh. */
    public function hasSales(?string $connection = null): bool
    {
        $db = DB::connection($connection);

        return $db->selectOne("SELECT to_regclass('sales') IS NOT NULL AS present")->present
            && $db->selectOne('SELECT EXISTS (SELECT 1 FROM sales) AS found')->found;
    }

    /** True when the database has ever been migrated (the migrations table exists). */
    public function hasBeenMigrated(?string $connection = null): bool
    {
        return (bool) DB::connection($connection)->selectOne("SELECT to_regclass('migrations') IS NOT NULL AS present")->present;
    }

    /**
     * Inserts the identity row when there is none and returns whether it did. An existing row is never
     * touched, whatever $environment says.
     */
    public function ensure(string $environment, ?string $connection = null): bool
    {
        if (! in_array($environment, [self::PRODUCTION, self::DISPOSABLE], true)) {
            throw new \InvalidArgumentException("Unknown environment {$environment}.");
        }
        $inserted = DB::connection($connection)->affectingStatement(
            'INSERT INTO system_identity (app, instance_id, environment) VALUES (?, gen_random_uuid(), ?) ON CONFLICT DO NOTHING',
            [self::APP, $environment],
        );
        $this->forget();

        return $inserted === 1;
    }

    public function forget(): void
    {
        $this->rows = [];
    }
}
