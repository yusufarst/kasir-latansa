<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Writes the BR-26 audit entries of docs/03 §13 inside the caller's transaction. Secrets never
 * reach `data`: keys that look like passwords, PINs, tokens, secrets or recovery codes are dropped.
 */
final class Audit
{
    private const SECRET_KEYS = '/pass|pin|token|secret|recovery|remember|two_factor/i';

    /**
     * @param  array<string, mixed>  $data
     */
    public static function record(
        string $event,
        ?Model $subject = null,
        array $data = [],
        ?string $label = null,
        ?int $outletId = null,
        ?User $user = null,
        ?int $approverId = null,
    ): AuditLog {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $user ??= $request?->user() ?? auth()->user();

        return AuditLog::query()->create([
            'event' => $event,
            'user_id' => $user?->getKey(),
            'outlet_id' => $outletId ?? (app()->bound(OutletContext::class) ? app(OutletContext::class)->id() : null),
            'approver_id' => $approverId,
            'subject_type' => $subject ? Str::snake(class_basename($subject)) : null,
            'subject_id' => $subject?->getKey(),
            'subject_label' => $label,
            'data' => self::clean($data),
            'ip' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 197) : null,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function clean(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEYS, $key)) {
                continue;
            }
            $out[$key] = is_array($value) ? self::clean($value) : $value;
        }

        return $out;
    }
}
