<?php

namespace App\Support\Backup;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The lock that lets only one backup or recovery run at a time (docs/09 §6.3 step 1, §9):
 * `ops.lock` in the shared lock folder, which Latansa Jogja's worker also takes, plus a database
 * advisory lock on the ops connection. Both are taken together and released together.
 */
final class OpsLock
{
    /** The advisory lock key, a fixed bigint shared by backups and recoveries of this database. */
    public const ADVISORY_KEY = 7_160_212_001;

    /** @param resource $handle */
    private function __construct(private $handle, private readonly ?ConnectionInterface $db) {}

    /**
     * ops.lock alone, without waiting: null when another process holds it. For settling an interrupted
     * recovery, when the live database may be renamed or missing and its advisory lock cannot be taken;
     * every worker that could be running a recovery holds the file lock for the whole run.
     */
    public static function acquireFile(): ?self
    {
        $dir = (string) config('backup.shared_lock_path');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new BackupFailure(BackupFailure::WRITE_FAILED, 'Cannot create the shared lock folder');
        }
        $handle = @fopen($dir.'/ops.lock', 'c');
        if ($handle === false) {
            throw new BackupFailure(BackupFailure::WRITE_FAILED, 'Cannot open ops.lock');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return new self($handle, null);
    }

    /**
     * Waits up to $waitSeconds, polling every $pollSeconds; $onWaiting runs once at the first miss
     * and $tick on every miss.
     *
     * @throws BackupFailure LOCK_TIMEOUT
     */
    public static function acquire(string $connection, int $waitSeconds, int $pollSeconds, ?\Closure $onWaiting = null, ?\Closure $tick = null): self
    {
        $dir = (string) config('backup.shared_lock_path');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new BackupFailure(BackupFailure::WRITE_FAILED, 'Cannot create the shared lock folder');
        }
        $handle = @fopen($dir.'/ops.lock', 'c');
        if ($handle === false) {
            throw new BackupFailure(BackupFailure::WRITE_FAILED, 'Cannot open ops.lock');
        }
        $db = DB::connection($connection);
        $deadline = microtime(true) + max(0, $waitSeconds);
        $announced = false;
        while (true) {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                if (self::tryAdvisory($db)) {
                    return new self($handle, $db);
                }
                flock($handle, LOCK_UN);
            }
            if (! $announced) {
                $announced = true;
                $onWaiting?->__invoke();
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                fclose($handle);
                throw new BackupFailure(BackupFailure::LOCK_TIMEOUT, "ops.lock was not free within {$waitSeconds} seconds");
            }
            $tick?->__invoke();
            usleep((int) (min(max(1, $pollSeconds), $remaining) * 1_000_000));
        }
    }

    public function release(): void
    {
        try {
            $this->db?->select('SELECT pg_advisory_unlock(?)', [self::ADVISORY_KEY]);
        } catch (\Throwable) {
            // A lost connection drops the advisory lock with it.
        }
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
    }

    /** Whether the advisory lock was free (and is now held by this connection). */
    public static function tryAdvisory(ConnectionInterface $db): bool
    {
        return (bool) $db->selectOne('SELECT pg_try_advisory_lock(?) AS ok', [self::ADVISORY_KEY])->ok;
    }

    public static function unlockAdvisory(ConnectionInterface $db): void
    {
        $db->select('SELECT pg_advisory_unlock(?)', [self::ADVISORY_KEY]);
    }
}
