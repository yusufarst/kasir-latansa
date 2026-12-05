<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The commit transaction of docs/03 §5 and §6, used by every state change that the contract marks
 * "idempotent client_uuid":
 *
 *  1. the caller validates outside the transaction;
 *  2. BEGIN with lock_timeout 5 s and statement_timeout 15 s;
 *  3. the idempotency key is claimed first (INSERT … ON CONFLICT DO NOTHING); a parallel duplicate
 *     waits for the first transaction and then replays or proceeds;
 *  4. the work closure locks rows in the global order of §5, re-checks the rules, writes rows and the
 *     audit entry, and returns the replay response (never secrets);
 *  5. the response is stored with the key and committed.
 *
 * A deadlock or serialization failure is retried once; lock and statement timeouts surface as BUSY
 * through the ErrorRenderer. Rejections roll back, so they are never stored.
 */
final class Commit
{
    /**
     * @param  array<string, mixed>  $payload  validated input without the key
     * @param  Closure(): CommitResult  $work
     */
    public static function run(User $user, string $action, string $clientUuid, array $payload, Closure $work, ?int $outletId = null): CommitResult
    {
        $hash = self::payloadHash($payload);

        return DB::transaction(function () use ($user, $action, $clientUuid, $hash, $work, $outletId): CommitResult {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '15s'");

            $claimed = DB::selectOne(
                'INSERT INTO idempotency_keys (key, user_id, outlet_id, action, payload_hash, created_at)
                 VALUES (?, ?, ?, ?, ?, now()) ON CONFLICT (key) DO NOTHING RETURNING key',
                [$clientUuid, $user->getKey(), $outletId, $action, $hash],
            );

            if ($claimed === null) {
                $existing = DB::selectOne('SELECT user_id, action, payload_hash, result_type, result_id, response FROM idempotency_keys WHERE key = ?', [$clientUuid]);
                if ($existing === null || (int) $existing->user_id !== $user->getKey() || $existing->action !== $action || $existing->payload_hash !== $hash) {
                    throw new ApiError('IDEMPOTENCY_CONFLICT');
                }

                return new CommitResult(
                    response: json_decode((string) $existing->response, true) ?? [],
                    resultType: $existing->result_type,
                    resultId: $existing->result_id !== null ? (int) $existing->result_id : null,
                    replayed: true,
                );
            }

            $result = $work();

            DB::update(
                'UPDATE idempotency_keys SET result_type = ?, result_id = ?, response = ?::jsonb WHERE key = ?',
                [$result->resultType, $result->resultId, json_encode($result->response, JSON_THROW_ON_ERROR), $clientUuid],
            );

            return $result;
        }, attempts: 2);
    }

    /** SHA-256 of canonical JSON: sorted keys, no key itself (docs/03 §6). */
    public static function payloadHash(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonical(...), $value);
        }
        ksort($value, SORT_STRING);

        return array_map(self::canonical(...), $value);
    }
}
