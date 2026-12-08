<?php

namespace Tests\Support;

use App\Support\Ops\SystemIdentity;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Concurrency harness of docs/06 §2: real PostgreSQL 18 contention between forked worker processes,
 * each with its own database connection, released together from an advisory-lock barrier.
 *
 * The scenarios run against a separate database (`kasir_concurrency`), migrated fresh for every test
 * and outside RefreshDatabase's wrapping transaction, so every commit is a real commit that the other
 * workers can see, wait for and conflict with.
 */
final class Race
{
    private const BARRIER = 7_423_001;

    /** `kasir_concurrency`, or RACE_DATABASE when two checkouts run their suites side by side. */
    public static function database(): string
    {
        $name = (string) (getenv('RACE_DATABASE') ?: 'kasir_concurrency');
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name) !== 1) {
            throw new \InvalidArgumentException('RACE_DATABASE must be a plain database name.');
        }

        return $name;
    }

    /** Point the default connection at the concurrency database and migrate it fresh. */
    public static function freshDatabase(): void
    {
        $database = self::database();
        $exists = DB::selectOne('SELECT 1 AS x FROM pg_database WHERE datname = ?', [$database]);
        if ($exists === null) {
            DB::statement('CREATE DATABASE '.$database);
        }
        DB::disconnect();
        config(['database.connections.pgsql.database' => $database]);
        DB::purge('pgsql');

        // docs/09 §4: migrate:fresh refuses a database that holds sales and has no identity row, and the
        // previous scenario's committed sales are exactly that. This database is disposable by construction
        // (its name comes from RACE_DATABASE), so it is wiped by hand in that case; a scenario that needs an
        // identity row inserts it after this call.
        $identity = app(SystemIdentity::class);
        if ($identity->state(fresh: true) === SystemIdentity::UNKNOWN && $identity->hasSales()) {
            DB::unprepared('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    /**
     * Run every worker in its own process at the same moment and collect what each returned.
     *
     * @param  list<Closure(): mixed>  $workers
     * @return list<array{ok: bool, value: mixed, error: ?string, class: ?string, sqlstate: ?string}>
     */
    public static function run(array $workers, float $timeout = 30.0): array
    {
        if (! function_exists('pcntl_fork')) {
            throw new RuntimeException('The concurrency harness needs the pcntl extension.');
        }

        // No connection may be shared across fork: the parent closes its own before forking.
        DB::disconnect();
        $barrier = self::pdo();
        $barrier->query('SELECT pg_advisory_lock('.self::BARRIER.')');

        $files = [];
        $pids = [];
        foreach ($workers as $i => $worker) {
            $files[$i] = tempnam(sys_get_temp_dir(), 'race');
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('fork failed');
            }
            if ($pid === 0) {
                self::child($worker, $files[$i]);
            }
            $pids[$i] = $pid;
        }

        // Release the barrier only once every worker is waiting on it, so their work overlaps.
        $deadline = microtime(true) + 10;
        while ((int) $barrier->query('SELECT count(*) FROM pg_locks WHERE locktype = \'advisory\' AND objid = '.self::BARRIER.' AND NOT granted')->fetchColumn() < count($workers)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('workers did not reach the barrier');
            }
            usleep(5_000);
        }
        $barrier->query('SELECT pg_advisory_unlock('.self::BARRIER.')');

        $deadline = microtime(true) + $timeout;
        foreach ($pids as $pid) {
            while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                if (microtime(true) > $deadline) {
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $status);
                    break;
                }
                usleep(5_000);
            }
        }
        $barrier = null;

        $results = [];
        foreach ($files as $i => $file) {
            $raw = (string) file_get_contents($file);
            @unlink($file);
            $results[$i] = $raw === '' ? ['ok' => false, 'value' => null, 'error' => 'worker produced no result', 'class' => null, 'sqlstate' => null] : unserialize($raw);
        }

        return $results;
    }

    /** A connection outside Laravel, for holding locks while workers run. */
    public static function pdo(): PDO
    {
        $c = config('database.connections.pgsql');

        return new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private static function child(Closure $worker, string $file): never
    {
        try {
            DB::purge('pgsql');
            DB::select('SELECT pg_advisory_lock_shared(?)', [self::BARRIER]);
            DB::select('SELECT pg_advisory_unlock_shared(?)', [self::BARRIER]);
            $result = ['ok' => true, 'value' => $worker(), 'error' => null, 'class' => null, 'sqlstate' => null];
        } catch (Throwable $e) {
            $state = null;
            for ($c = $e; $c !== null; $c = $c->getPrevious()) {
                if ($c instanceof PDOException && is_string($c->errorInfo[0] ?? null)) {
                    $state = $c->errorInfo[0];
                    break;
                }
            }
            $result = ['ok' => false, 'value' => null, 'error' => $e->getMessage(), 'class' => $e::class, 'sqlstate' => $state];
        }
        file_put_contents($file, serialize($result));
        // SIGKILL skips destructors and shutdown handlers: nothing of the parent's state is torn down.
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }
}
