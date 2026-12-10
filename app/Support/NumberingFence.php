<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The numbering fence (docs/09 §8, §9 step 6a): a PostgreSQL advisory lock that every allocation of a
 * document number or product code holds in shared mode until its transaction ends, and that a recovery
 * holds exclusively while it reads the issuance register and the live counters and until the switch.
 *
 * Shared holders never wait for each other. While the recovery holds the fence an allocation waits for at
 * most the transaction's lock_timeout and then fails (BUSY), so it never commits a number the recovery
 * did not see. When the recovery takes the fence it waits for every allocation in flight to commit or roll
 * back, so after that the register and the live counters hold every number that can exist on paper.
 */
final class NumberingFence
{
    /** A fixed bigint, distinct from OpsLock::ADVISORY_KEY and the test barrier. */
    public const KEY = 7_160_212_002;

    /** Taken by every allocation, inside its transaction (released at commit or rollback). */
    public static function enter(?ConnectionInterface $db = null): void
    {
        $db ??= DB::connection();
        if ($db->transactionLevel() < 1) {
            throw new \LogicException('A number is allocated only inside a transaction.');
        }
        $db->select('SELECT pg_advisory_xact_lock_shared(?)', [self::KEY]);
    }

    /**
     * Taken by a recovery on its own session: waits at most $seconds for the allocations in flight.
     * Returns false when they did not finish in time (nothing is held then).
     */
    public static function close(ConnectionInterface $db, int $seconds): bool
    {
        $db->statement('SET lock_timeout = '.max(1, $seconds * 1000));
        try {
            $db->select('SELECT pg_advisory_lock(?)', [self::KEY]);

            return true;
        } catch (QueryException $e) {
            // lock_not_available, a deadlock with an allocation that waits on a row the fence keeps busy, or the
            // statement timeout: the allocations in flight did not finish, and nothing is held.
            if (in_array($e->errorInfo[0] ?? null, ['55P03', '40P01', '57014'], true)) {
                return false;
            }
            throw $e;
        } finally {
            $db->statement('SET lock_timeout = 0');
        }
    }

    /** Whether this session holds the fence exclusively. */
    public static function heldBy(ConnectionInterface $db): bool
    {
        return (bool) $db->selectOne(
            "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND mode = 'ExclusiveLock' AND granted
                AND ((classid::bigint << 32) | objid::bigint) = ?) AS held",
            [self::KEY],
        )->held;
    }

    public static function open(ConnectionInterface $db): void
    {
        $db->select('SELECT pg_advisory_unlock(?)', [self::KEY]);
    }
}
