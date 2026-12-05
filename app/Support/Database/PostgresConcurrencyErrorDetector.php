<?php

namespace App\Support\Database;

use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use PDOException;
use Throwable;

/**
 * Retryable concurrency failures by PostgreSQL SQLSTATE (docs/03 §5): 40001 serialization_failure and
 * 40P01 deadlock_detected, anywhere in the exception chain. Laravel's default detector recognises
 * 40P01 only by its English message, which depends on the server's lc_messages; this one does not.
 *
 * Lock and statement timeouts (55P03, 57014) are deliberately not retryable: they surface as BUSY
 * and the client resubmits the same key. Business-rule failures never match.
 */
final class PostgresConcurrencyErrorDetector implements ConcurrencyErrorDetector
{
    public const RETRYABLE = ['40001', '40P01'];

    public function causedByConcurrencyError(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof DeadlockException) {
                return true;
            }
            if (in_array(self::sqlState($current), self::RETRYABLE, true)) {
                return true;
            }
        }

        return false;
    }

    public static function sqlState(Throwable $e): ?string
    {
        if (! $e instanceof PDOException) {
            return null;
        }
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && strlen($state) === 5 ? $state : null;
    }
}
