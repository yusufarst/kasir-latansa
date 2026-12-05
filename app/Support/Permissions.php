<?php

namespace App\Support;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Role grants from contracts/permissions.json, minus the permissions removed
 * by feature flags (R7). Read once per process and cached.
 */
final class Permissions
{
    /** @var array<string, mixed>|null */
    private static ?array $contract = null;

    /** @return array<string, mixed> */
    public static function contract(): array
    {
        return self::$contract ??= json_decode(
            (string) file_get_contents(base_path('contracts/permissions.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    public static function flagOn(string $flag): bool
    {
        return config("kasir.flags.$flag", 'on') === 'on';
    }

    /** Permissions removed by flags that are off. @return list<string> */
    public static function removedByFlags(): array
    {
        $removed = [];
        if (! self::flagOn('KASIR_DISCOUNT')) {
            $removed[] = Permission::PosDiscount->value;
        }
        if (! self::flagOn('KASIR_COSTING')) {
            $removed[] = Permission::ReportsCosting->value;
        }

        return $removed;
    }

    /** @return list<string> */
    public static function forRole(string $role): array
    {
        $grants = self::contract()['roles'][$role]['grants'] ?? [];
        $all = array_map(fn (Permission $p) => $p->value, Permission::cases());
        $granted = $grants === ['*'] ? $all : array_values(array_intersect($all, $grants));

        return array_values(array_diff($granted, self::removedByFlags()));
    }

    /** @return list<string> */
    public static function forUser(?User $user): array
    {
        if (! $user || ! $user->is_active) {
            return [];
        }

        return self::forRole($user->role);
    }

    public static function has(?User $user, string $permission): bool
    {
        return in_array($permission, self::forUser($user), true);
    }

    /**
     * Evaluate a contract permission string: "a|b" any of, "a+b" all of,
     * "approval:x" passes when the user holds the approval's requester_needs
     * (the Action then demands a valid token).
     */
    public static function allows(?User $user, string $expression): bool
    {
        foreach (explode('|', $expression) as $alternative) {
            if (self::allowsAll($user, $alternative)) {
                return true;
            }
        }

        return false;
    }

    private static function allowsAll(?User $user, string $conjunction): bool
    {
        foreach (explode('+', $conjunction) as $term) {
            if (str_starts_with($term, 'approval:')) {
                $needs = self::contract()['approvals']['actions'][substr($term, 9)]['requester_needs'] ?? null;
                if ($needs === null) {
                    return false;
                }
                foreach ($needs as $need) {
                    if (! self::has($user, $need)) {
                        return false;
                    }
                }

                continue;
            }
            if (! self::has($user, $term)) {
                return false;
            }
        }

        return true;
    }

    public static function startRoute(string $role): string
    {
        return self::contract()['start_pages'][$role]['route'] ?? 'profile.edit';
    }

    public static function forget(): void
    {
        self::$contract = null;
        Cache::forget('kasir.permissions');
    }
}
