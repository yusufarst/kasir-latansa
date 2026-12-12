<?php

namespace App\Support\Backup;

/**
 * Proof that a package was written by this installation (KASIR-NEW-08, docs/09 §6.2). The package is sealed to
 * the Owner's public key, which anyone holding that key can do; the signature is what only this installation can
 * add. It is an HMAC-SHA256 of the canonical manifest (header fields, every member's size and SHA-256 and the
 * info) under a key derived from APP_KEY, which is never in a package or the database and which the Owner keeps
 * for disaster recovery (docs/09 §10). Keys in APP_PREVIOUS_KEYS still verify, so a rotated APP_KEY keeps the
 * older packages valid.
 *
 * A package without a valid signature (older packages, or one from an installation with another APP_KEY) is
 * restored only after the Owner confirms its origin explicitly; that confirmation is audited.
 */
final class PackageSignature
{
    public const FIELD = 'signature';

    public const SIGNED = 'signed';

    public const UNSIGNED = 'unsigned';

    public const INVALID = 'invalid';

    private const CONTEXT = 'kasir-latansa backup package signature v1';

    /** The signature of a manifest, or null when this installation has no APP_KEY to sign with. */
    public static function sign(array $manifest): ?string
    {
        $key = self::keys()[0] ?? null;

        return $key === null ? null : hash_hmac('sha256', self::canonical($manifest), $key);
    }

    /** SIGNED, UNSIGNED (no signature) or INVALID (a signature no key of this installation made). */
    public static function status(array $manifest): string
    {
        $signature = $manifest[self::FIELD] ?? null;
        if ($signature === null) {
            return self::UNSIGNED;
        }
        if (! is_string($signature) || preg_match('/^[0-9a-f]{64}$/', $signature) !== 1) {
            return self::INVALID;
        }
        $canonical = self::canonical($manifest);
        foreach (self::keys() as $key) {
            if (hash_equals(hash_hmac('sha256', $canonical, $key), $signature)) {
                return self::SIGNED;
            }
        }

        return self::INVALID;
    }

    /** The manifest without its signature, keys sorted at every level, as compact JSON. */
    private static function canonical(array $manifest): string
    {
        unset($manifest[self::FIELD]);

        return json_encode(self::sorted($manifest), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /** @return list<string> signing keys derived from APP_KEY, then from APP_PREVIOUS_KEYS */
    private static function keys(): array
    {
        $keys = [];
        foreach ([config('app.key'), ...(array) config('app.previous_keys', [])] as $appKey) {
            if (! is_string($appKey) || $appKey === '') {
                continue;
            }
            $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
            if (is_string($raw) && $raw !== '') {
                $keys[] = hash_hmac('sha256', self::CONTEXT, $raw, true);
            }
        }

        return $keys;
    }
}
