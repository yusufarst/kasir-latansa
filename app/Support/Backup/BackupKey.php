<?php

namespace App\Support\Backup;

/**
 * The owner's backup key (docs/09 §6.2). A recovery code of 120 random bits, shown in base32 as six
 * groups of four, is stretched with Argon2id into the seed of an X25519 key pair. The server keeps
 * only the public key, the salt and the limits; the code and the secret key are never stored.
 */
final class BackupKey
{
    public const CODE_BYTES = 15;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new recovery code: XXXX-XXXX-XXXX-XXXX-XXXX-XXXX. */
    public static function generateCode(): string
    {
        return implode('-', str_split(self::base32(random_bytes(self::CODE_BYTES)), 4));
    }

    /** Uppercase, separators removed, and the digits people confuse with letters mapped back. */
    public static function normalizeCode(string $code): ?string
    {
        $clean = strtr(strtoupper(preg_replace('/[\s\-_.]/', '', $code) ?? ''), ['0' => 'O', '1' => 'I', '8' => 'B']);

        return preg_match('/^[A-Z2-7]{24}$/', $clean) === 1 ? $clean : null;
    }

    /** @return array{salt: string, opslimit: int, memlimit: int} fresh derivation parameters */
    public static function newParameters(): array
    {
        return [
            'salt' => random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES),
            'opslimit' => SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            'memlimit' => SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        ];
    }

    /**
     * The X25519 key pair for a code. The code has 120 bits of entropy, so the interactive limits
     * are enough and keep the derivation within a web worker's memory.
     *
     * @param  array{salt: string, opslimit: int, memlimit: int}  $params
     */
    public static function keyPair(string $code, array $params): string
    {
        $normal = self::normalizeCode($code) ?? throw new \InvalidArgumentException('Invalid recovery code format.');
        $seed = sodium_crypto_pwhash(
            SODIUM_CRYPTO_BOX_SEEDBYTES, $normal, $params['salt'],
            $params['opslimit'], $params['memlimit'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13,
        );
        try {
            return sodium_crypto_box_seed_keypair($seed);
        } finally {
            sodium_memzero($seed);
        }
    }

    public static function publicKey(string $keyPair): string
    {
        return sodium_crypto_box_publickey($keyPair);
    }

    /** First 8 bytes of the public key's BLAKE2b hash, in hex: names the key on packages and the page. */
    public static function keyId(string $publicKey): string
    {
        return bin2hex(substr(sodium_crypto_generichash($publicKey, '', 32), 0, 8));
    }

    private static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $group) {
            $out .= self::ALPHABET[bindec(str_pad($group, 5, '0'))];
        }

        return $out;
    }
}
