<?php

namespace App\Support\Approvals;

use App\Models\Outlet;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Permissions;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Approvals (BR-25, R5, C-17, docs/03 §3.6): an approver confirms an action for a requester with a
 * PIN and the server issues a single-use token bound to the action, its binds, the requester and the
 * outlet, valid for permissions.json approvals.ttl_seconds. The binds carry what the approver saw: the
 * content of the request (lines, amounts, method, price, quantity), not only its subject, so a token
 * never backs a request with other content. At use the approver is checked again (R5).
 *
 * The PIN hash is checked outside any transaction (hashing never runs under a lock). A wrong PIN is
 * then counted in its own short transaction that commits before PIN_INVALID or PIN_LOCKED is thrown,
 * so failures are never rolled back; a right PIN goes through the idempotent commit, which locks the
 * approver row, re-checks it and writes the token. The token is returned once; only its SHA-256 is
 * stored, and the replay copy in the idempotency response is encrypted.
 */
final class Approvals
{
    public const ACTION = 'approvals.store';

    /** @return array{label: string, requester_needs: list<string>, approver_needs: list<string>, binds: list<string>, list_binds?: array<string, list<string>>} */
    public static function definition(string $action): array
    {
        $def = Permissions::contract()['approvals']['actions'][$action] ?? null;
        if ($def === null) {
            throw new ApiError('FORBIDDEN');
        }

        return $def;
    }

    /**
     * C-17: grants a token or throws PIN_INVALID, PIN_LOCKED or FORBIDDEN.
     *
     * @param  array<string, mixed>  $binds
     * @return array{token: string, approver: string, expires_at: string, replayed: bool}
     */
    public static function grant(User $requester, Outlet $outlet, string $action, array $binds, int $approverId, string $pin, string $clientUuid): array
    {
        $def = self::definition($action);
        self::ensureAvailable($def);
        foreach ($def['requester_needs'] as $need) {
            if (! Permissions::has($requester, $need)) {
                throw new ApiError('FORBIDDEN');
            }
        }
        $canonical = self::canonicalBinds($def, $binds);
        $payload = ['action' => $action, 'binds' => $canonical, 'approver_id' => $approverId, 'outlet_id' => $outlet->id];
        $work = fn () => self::issue($requester, $outlet, $action, $canonical, $approverId, $def);

        // A resubmitted key replays (or conflicts) without asking for the PIN again.
        if (DB::table('idempotency_keys')->where('key', $clientUuid)->exists()) {
            return self::result(Commit::run($requester, self::ACTION, $clientUuid, $payload, $work, $outlet->id));
        }

        $approver = User::query()->find($approverId);
        self::ensureEligible($approver, $requester, $outlet, $def);
        if ($approver->pin_locked_until !== null && $approver->pin_locked_until->isFuture()) {
            throw self::locked($approver);
        }

        if (! Hash::check($pin, (string) $approver->pin_hash)) {
            throw self::countFailure($approver->id, $requester, $outlet, $action);
        }

        return self::result(Commit::run($requester, self::ACTION, $clientUuid, $payload, function () use ($work, $approver) {
            // The PIN was checked against this hash; a PIN changed meanwhile is not accepted.
            $current = DB::selectOne('SELECT pin_hash FROM users WHERE id = ? FOR UPDATE', [$approver->id]);
            if ($current === null || $current->pin_hash !== $approver->pin_hash) {
                throw new ApiError('APPROVAL_INVALID');
            }

            return $work();
        }, $outlet->id));
    }

    /**
     * Before a commit: a user without the permission needs a token, else APPROVAL_REQUIRED with the
     * approvers the dialog offers (SCR-APPROVAL). Returns whether the commit must consume a token.
     */
    public static function required(User $user, string $action, ?string $token, Outlet $outlet): bool
    {
        if (Permissions::has($user, $action)) {
            return false;
        }
        if ($token === null || $token === '') {
            throw new ApiError('APPROVAL_REQUIRED', [], ['action' => $action, 'approvers' => self::approversFor($action, $outlet, $user)]);
        }

        return true;
    }

    /**
     * Step (d) of the lock order, inside the caller's transaction: consumes a token bound to exactly
     * this action, these binds, this requester and this outlet, or throws APPROVAL_INVALID. Returns
     * the approver's id for the audit entry.
     *
     * @param  array<string, mixed>  $binds
     */
    public static function consume(?string $token, string $action, array $binds, User $requester, int $outletId): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Approvals::consume runs inside the commit transaction.');
        }
        if ($token === null || $token === '' || strlen($token) > 128) {
            throw new ApiError('APPROVAL_INVALID');
        }
        $canonical = self::canonicalBinds(self::definition($action), $binds);
        $row = DB::selectOne(
            'UPDATE approvals SET used_at = now()
             WHERE token_hash = ? AND action = ? AND binds_hash = ? AND requester_id = ? AND outlet_id = ? AND used_at IS NULL AND expires_at > now()
             RETURNING approver_id',
            [hash('sha256', $token), $action, self::bindsHash($canonical), $requester->id, $outletId],
        );
        if ($row === null) {
            throw new ApiError('APPROVAL_INVALID');
        }
        // The approver is checked again at use: a token outlives neither the approver's account, nor
        // their permissions, nor their access to the outlet (a refusal rolls the use back).
        $approver = User::query()->find((int) $row->approver_id);
        try {
            $def = self::definition($action);
            self::ensureAvailable($def);
            self::ensureEligible($approver, $requester, Outlet::query()->findOrFail($outletId), $def);
        } catch (ApiError) {
            throw new ApiError('APPROVAL_INVALID');
        }

        return (int) $row->approver_id;
    }

    /**
     * The approvers the dialog offers (W-07): eligible under R5 for this action, outlet and requester;
     * locked ones carry their unlock time and are shown disabled.
     *
     * @return list<array{id: int, name: string, role: string, lockedUntil: ?string}>
     */
    public static function approversFor(string $action, Outlet $outlet, User $requester): array
    {
        $def = self::definition($action);
        $roles = collect(Permissions::contract()['roles'])->keys()
            ->filter(fn (string $role) => collect([...$def['approver_needs'], 'approvals.give'])->every(fn ($p) => in_array($p, Permissions::forRole($role), true)))
            ->values()->all();
        $labels = collect(Permissions::contract()['roles'])->map(fn ($r) => $r['label']);

        return User::query()
            ->where('is_active', true)->whereNotNull('pin_hash')->whereKeyNot($requester->id)->whereIn('role', $roles)
            ->where(fn ($q) => $q->where('role', 'owner')->orWhereHas('outlets', fn ($o) => $o->whereKey($outlet->id)))
            ->orderByRaw("CASE role WHEN 'admin' THEN 0 ELSE 1 END")->orderByRaw('lower(name)')
            ->get(['id', 'name', 'role', 'pin_locked_until'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $labels[$u->role] ?? $u->role,
                'lockedUntil' => $u->pin_locked_until?->isFuture() ? $u->pin_locked_until->toIso8601String() : null,
            ])->all();
    }

    /** The most rows a list bind may hold (the longest list a bound request accepts). */
    public const MAX_LIST_ROWS = 200;

    /**
     * Canonical binds: exactly the action's keys, sorted by key. A plain key holds a scalar; a key of
     * `list_binds` holds a list of rows with exactly the declared keys, each row sorted by key and the
     * rows sorted by their encoding, so the same content in any order gives the same binds.
     *
     * @param  array{binds: list<string>, list_binds?: array<string, list<string>>}  $def
     * @param  array<string, mixed>  $binds
     * @return array<string, mixed>
     */
    public static function canonicalBinds(array $def, array $binds): array
    {
        $canonical = [];
        foreach ($def['binds'] as $key) {
            $value = $binds[$key] ?? null;
            $rowKeys = $def['list_binds'][$key] ?? null;
            $canonical[$key] = $rowKeys === null ? self::canonicalScalar($value, "binds.$key", false) : self::canonicalRows($value, $rowKeys, "binds.$key");
        }
        ksort($canonical);

        return $canonical;
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, bool|int|string|null>>
     */
    private static function canonicalRows(mixed $rows, array $keys, string $field): array
    {
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > self::MAX_LIST_ROWS) {
            throw ValidationException::withMessages([$field => 'Data persetujuan tidak valid.']);
        }
        $out = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row) || array_diff(array_keys($row), $keys) !== []) {
                throw ValidationException::withMessages(["$field.$i" => 'Data persetujuan tidak valid.']);
            }
            $canonicalRow = [];
            foreach ($keys as $key) {
                $canonicalRow[$key] = self::canonicalScalar($row[$key] ?? null, "$field.$i.$key", true);
            }
            ksort($canonicalRow);
            $out[] = $canonicalRow;
        }
        usort($out, fn (array $a, array $b) => strcmp(self::encode($a), self::encode($b)));

        return $out;
    }

    private static function canonicalScalar(mixed $value, string $field, bool $allowBool): bool|int|string|null
    {
        if (! is_null($value) && ! is_int($value) && ! is_string($value) && ! ($allowBool && is_bool($value))) {
            throw ValidationException::withMessages([$field => 'Data persetujuan tidak valid.']);
        }

        return is_string($value) && ctype_digit($value) && strlen($value) < 19 ? (int) $value : $value;
    }

    private static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param  array<string, mixed>  $canonical */
    private static function bindsHash(array $canonical): string
    {
        return hash('sha256', self::encode($canonical));
    }

    /** @param  array<string, mixed>  $binds */
    private static function issue(User $requester, Outlet $outlet, string $action, array $binds, int $approverId, array $def): CommitResult
    {
        $approver = User::query()->whereKey($approverId)->lockForUpdate()->first();
        self::ensureEligible($approver, $requester, $outlet, $def);
        if ($approver->pin_locked_until !== null && $approver->pin_locked_until->isFuture()) {
            throw self::locked($approver);
        }
        $approver->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => null])->saveQuietly();

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = CarbonImmutable::now()->addSeconds((int) Permissions::contract()['approvals']['ttl_seconds']);
        $id = DB::table('approvals')->insertGetId([
            'token_hash' => hash('sha256', $token), 'action' => $action, 'binds' => json_encode($binds), 'binds_hash' => self::bindsHash($binds),
            'requester_id' => $requester->id, 'approver_id' => $approver->id, 'outlet_id' => $outlet->id,
            'expires_at' => $expires, 'created_at' => now(),
        ]);
        Audit::record('approval.granted', null, ['action' => $action, 'binds' => $binds], $def['label'], $outlet->id, $requester, $approver->id);

        return new CommitResult([
            'approval_id' => $id,
            'token_enc' => Crypt::encryptString($token),
            'approver' => $approver->name,
            'expires_at' => $expires->toIso8601String(),
        ], 'approval', $id);
    }

    /** @return array{token: string, approver: string, expires_at: string, replayed: bool} */
    private static function result(CommitResult $result): array
    {
        return [
            'token' => Crypt::decryptString($result->response['token_enc']),
            'approver' => $result->response['approver'],
            'expires_at' => $result->response['expires_at'],
            'replayed' => $result->replayed,
        ];
    }

    /** Counts a wrong PIN in its own committed transaction and returns the error to throw. */
    private static function countFailure(int $approverId, User $requester, Outlet $outlet, string $action): ApiError
    {
        $pin = Permissions::contract()['approvals']['pin'];

        return Tx::run(function () use ($approverId, $requester, $outlet, $action, $pin): ApiError {
            $approver = User::query()->whereKey($approverId)->lockForUpdate()->firstOrFail();
            if ($approver->pin_locked_until !== null && $approver->pin_locked_until->isFuture()) {
                return self::locked($approver); // locked by a parallel attempt: not counted again
            }
            $failures = $approver->pin_failed_attempts + 1;
            $lock = $failures >= $pin['max_failures'];
            $approver->forceFill([
                'pin_failed_attempts' => $lock ? 0 : $failures,
                'pin_locked_until' => $lock ? now()->addMinutes($pin['lock_minutes']) : null,
            ])->saveQuietly();
            $left = $pin['max_failures'] - $failures;
            Audit::record('approval.failed', null, $lock ? ['action' => $action, 'locked' => true] : ['action' => $action, 'attempts_left' => $left], $approver->name, $outlet->id, $requester, $approver->id);

            return $lock ? self::locked($approver) : new ApiError('PIN_INVALID', ['n' => $left]);
        });
    }

    private static function locked(User $approver): ApiError
    {
        return new ApiError('PIN_LOCKED', [
            'nama' => $approver->name,
            'jam' => $approver->pin_locked_until->clone()->setTimezone('Asia/Jakarta')->format('H:i'),
        ]);
    }

    /** R5: active, assigned to the outlet, holds approver_needs and approvals.give, has a PIN, not the requester. */
    private static function ensureEligible(?User $approver, User $requester, Outlet $outlet, array $def): void
    {
        $eligible = $approver !== null
            && $approver->id !== $requester->id
            && $approver->is_active
            && $approver->hasPin()
            && Permissions::has($approver, 'approvals.give')
            && collect($def['approver_needs'])->every(fn ($p) => Permissions::has($approver, $p))
            && $approver->accessibleOutlets()->contains('id', $outlet->id);
        if (! $eligible) {
            throw new ApiError('FORBIDDEN');
        }
    }

    /** R7: an action whose permission a feature flag removed cannot be approved either. */
    private static function ensureAvailable(array $def): void
    {
        if (array_intersect($def['approver_needs'], Permissions::removedByFlags()) !== []) {
            throw new ApiError('FORBIDDEN');
        }
    }
}
