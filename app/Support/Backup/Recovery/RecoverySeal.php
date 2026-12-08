<?php

namespace App\Support\Backup\Recovery;

use App\Support\Backup\BackupKey;

/**
 * How the Owner's recovery code reaches the ops worker without being stored (docs/09 §9 step 2).
 *
 * The web process turns the code into the package key pair and seals that pair to a public key the
 * worker published; only the worker's own process holds the matching secret, in memory. The sealed
 * blob rides in `recovery_requests.sealed_key`, which the schema empties in every finished state, and
 * the worker clears it as soon as the request is done with it. A restarted worker has a new key pair,
 * so a blob sealed to the old one can no longer be opened: that request fails and is asked again.
 */
final class RecoverySeal
{
    public const FILE = 'recovery-seal.json';

    private string $pair;

    public function __construct()
    {
        $this->pair = sodium_crypto_box_keypair();
    }

    public function publicKey(): string
    {
        return sodium_crypto_box_publickey($this->pair);
    }

    /** Names this process's key; stored on the request so a restart is recognised. */
    public function id(): string
    {
        return BackupKey::keyId($this->publicKey());
    }

    /** Publishes the public key and a fresh timestamp: the web app refuses a seal older than a few minutes. */
    public function publish(): void
    {
        RecoveryControl::atomic(self::path(), (string) json_encode([
            'id' => $this->id(),
            'public_key' => base64_encode($this->publicKey()),
            'published_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], JSON_THROW_ON_ERROR));
    }

    /** The package key pair inside a blob sealed to this process, or null when it cannot be opened. */
    public function open(string $blob): ?string
    {
        $pair = sodium_crypto_box_seal_open($blob, $this->pair);

        return $pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES ? null : $pair;
    }

    public static function path(): string
    {
        return rtrim((string) config('backup.control_path'), '/').'/'.self::FILE;
    }

    /**
     * The worker's published key as the web app sees it, or null when the worker never published one or
     * has not refreshed it within `backup.warn.worker_stale_seconds`.
     *
     * @return array{id: string, public_key: string}|null
     */
    public static function current(): ?array
    {
        $raw = @file_get_contents(self::path());
        $data = $raw === false ? null : json_decode($raw, true);
        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['public_key'] ?? null) || ! is_string($data['published_at'] ?? null)) {
            return null;
        }
        $key = base64_decode($data['public_key'], true);
        $at = strtotime($data['published_at']);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES || $at === false
            || time() - $at > (int) config('backup.warn.worker_stale_seconds')) {
            return null;
        }

        return ['id' => $data['id'], 'public_key' => $key];
    }

    /** Seals the key pair to the worker's published key. */
    public static function seal(string $keyPair, string $workerPublicKey): string
    {
        return sodium_crypto_box_seal($keyPair, $workerPublicKey);
    }
}
