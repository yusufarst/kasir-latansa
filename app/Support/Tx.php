<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one transaction helper for state changes (docs/03 §5):
 *
 *  - every attempt sets lock_timeout 5 s and statement_timeout 15 s for its own transaction only;
 *  - a deadlock (40P01) or serialization failure (40001) rolls the whole transaction back and runs the
 *    complete closure again, at most `kasir.tx_attempts` times, after a short jittered pause; the
 *    closure must therefore read and lock everything itself and keep no state between attempts;
 *  - nothing else is retried: business-rule failures, lock and statement timeouts (BUSY) and lost
 *    connections propagate on the first attempt;
 *  - inside an outer transaction it runs once as a savepoint and leaves retrying to the outermost
 *    call, because a deadlock aborts the whole PostgreSQL transaction, not just the savepoint.
 *
 * No HTTP, PDF, printing or image work belongs in the closure; side effects run after commit.
 */
final class Tx
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        $body = function () use ($work): mixed {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '15s'");

            return $work();
        };

        if (DB::transactionLevel() > 0) {
            return DB::transaction($body);
        }

        $attempts = max(1, (int) config('kasir.tx_attempts', 3));
        $detector = app(ConcurrencyErrorDetector::class);

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($body);
            } catch (Throwable $e) {
                if ($attempt >= $attempts || ! $detector->causedByConcurrencyError($e)) {
                    throw $e;
                }
                usleep(random_int(5, 25) * 1000 * $attempt);
            }
        }
    }
}
