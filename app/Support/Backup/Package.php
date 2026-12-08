<?php

namespace App\Support\Backup;

/**
 * Reads and verifies a backup package written by PackageWriter (docs/09 §6.1–§6.2, §9 step 2).
 *
 * header() needs no key and reads only the plain header. verify() and extract() decrypt the whole
 * file: every chunk is authenticated against the header, the stream must end with the FINAL chunk
 * exactly at the end of the file, the archive may hold only regular files with allowlisted names,
 * and every member must match manifest.json in name, size and SHA-256. extract() writes into a new
 * directory and removes it again on any failure, so nothing half-checked is left behind.
 */
final class Package
{
    public const MANIFEST = 'manifest.json';

    public const DB_DUMP = 'db.dump';

    public const LEDGER = 'ledger/issuance.log';

    /** Header fields repeated in the manifest; both copies must agree. */
    public const HEADER_FIELDS = ['instance_id', 'key_id', 'kdf_salt', 'kdf_opslimit', 'kdf_memlimit', 'created_at', 'kind', 'app_version', 'schema_version', 'pg_version'];

    private const MAX_HEADER = 65536;

    private const MAX_MANIFEST = 16777216;

    private const NAME = '~^(db\.dump|ledger/issuance\.log|files/(?:[A-Za-z0-9_][A-Za-z0-9._-]*/)*[A-Za-z0-9_][A-Za-z0-9._-]*)$~';

    public static function isAllowedName(string $name): bool
    {
        return strlen($name) <= 255 && preg_match(self::NAME, $name) === 1 && ! str_contains($name, '..');
    }

    /**
     * The plain header, without decrypting anything.
     *
     * @return array<string, mixed>
     */
    public static function header(string $path): array
    {
        return self::readHead(self::openFile($path))['header'];
    }

    /**
     * Decrypts and checks the whole package without writing anything.
     *
     * @return array<string, mixed> the manifest
     */
    public static function verify(string $path, string $keyPair, int $maxBytes = PHP_INT_MAX): array
    {
        return self::read($path, $keyPair, null, $maxBytes);
    }

    /**
     * Decrypts, checks and extracts into $dir, which must not exist yet.
     *
     * @return array<string, mixed> the manifest
     */
    public static function extract(string $path, string $keyPair, string $dir, int $maxBytes = PHP_INT_MAX): array
    {
        if (file_exists($dir) || ! mkdir($dir, 0700, true)) {
            throw new \RuntimeException("Extraction directory {$dir} exists or cannot be created");
        }
        try {
            return self::read($path, $keyPair, $dir, $maxBytes);
        } catch (\Throwable $e) {
            self::removeTree($dir);
            throw $e;
        }
    }

    public static function removeTree(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /** @return array<string, mixed> */
    private static function read(string $path, string $keyPair, ?string $dir, int $maxBytes): array
    {
        $in = self::openFile($path);
        try {
            ['header' => $header, 'ad' => $ad] = self::readHead($in);
            if (! hash_equals((string) ($header['key_id'] ?? ''), BackupKey::keyId(BackupKey::publicKey($keyPair)))) {
                throw new PackageException(PackageException::KEY_MISMATCH);
            }
            $fileKey = sodium_crypto_box_seal_open((string) base64_decode((string) ($header['sealed_key'] ?? ''), true), $keyPair);
            if ($fileKey === false || strlen($fileKey) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
                throw new PackageException(PackageException::KEY_MISMATCH);
            }
            $streamHeader = (string) base64_decode((string) ($header['stream_header'] ?? ''), true);
            if (strlen($streamHeader) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new PackageException(PackageException::FORMAT, 'stream header');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $fileKey);
            sodium_memzero($fileKey);

            $tar = new TarReader($dir, $maxBytes);
            while (true) {
                $length = fread($in, 4);
                if ($length === false || strlen($length) < 4) {
                    throw new PackageException(PackageException::TRUNCATED);
                }
                $n = unpack('N', $length)[1];
                if ($n < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $n > PackageWriter::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                    throw new PackageException(PackageException::TAMPERED, 'chunk length');
                }
                $cipher = self::readExactly($in, $n);
                $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $ad);
                if ($pulled === false) {
                    throw new PackageException(PackageException::TAMPERED);
                }
                [$plain, $tag] = $pulled;
                $tar->feed($plain);
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    break;
                }
                if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE) {
                    throw new PackageException(PackageException::TAMPERED, 'unexpected tag');
                }
            }
            if (fread($in, 1) !== '') {
                throw new PackageException(PackageException::TAMPERED, 'data after the final chunk');
            }

            return self::checkManifest($header, $tar->finish());
        } finally {
            fclose($in);
        }
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array{manifest: string, members: array<string, array{size: int, sha256: string}>}  $read
     * @return array<string, mixed>
     */
    private static function checkManifest(array $header, array $read): array
    {
        $manifest = json_decode($read['manifest'], true);
        if (! is_array($manifest) || ! is_array($manifest['members'] ?? null)) {
            throw new PackageException(PackageException::FORMAT, 'manifest');
        }
        foreach (['format', 'app', ...self::HEADER_FIELDS] as $field) {
            if (($manifest[$field] ?? null) !== ($header[$field] ?? null)) {
                throw new PackageException(PackageException::TAMPERED, "manifest {$field}");
            }
        }
        $listed = $manifest['members'];
        ksort($listed);
        $seen = $read['members'];
        ksort($seen);
        if (array_keys($listed) !== array_keys($seen)) {
            throw new PackageException(PackageException::CHECKSUM, 'member list');
        }
        foreach ($seen as $name => $member) {
            if (($listed[$name]['size'] ?? null) !== $member['size'] || ! hash_equals((string) ($listed[$name]['sha256'] ?? ''), $member['sha256'])) {
                throw new PackageException(PackageException::CHECKSUM, $name);
            }
        }

        return $manifest;
    }

    /**
     * @param  resource  $in
     * @return array{header: array<string, mixed>, ad: string}
     */
    private static function readHead($in): array
    {
        $magic = fread($in, 8);
        if ($magic === false || strlen($magic) < 8 || ! str_starts_with($magic, PackageWriter::MAGIC)) {
            throw new PackageException(PackageException::FORMAT, 'magic');
        }
        $length = unpack('N', substr($magic, 4))[1];
        if ($length < 2 || $length > self::MAX_HEADER) {
            throw new PackageException(PackageException::FORMAT, 'header length');
        }
        $json = self::readExactly($in, $length);
        $header = json_decode($json, true);
        if (! is_array($header) || ($header['format'] ?? null) !== PackageWriter::FORMAT) {
            throw new PackageException(PackageException::FORMAT, 'header');
        }
        if (($header['app'] ?? null) !== PackageWriter::APP) {
            throw new PackageException(PackageException::APP_MISMATCH);
        }

        return ['header' => $header, 'ad' => hash('sha256', $magic.$json, true)];
    }

    /** @return resource */
    private static function openFile(string $path)
    {
        if (! is_file($path) || is_link($path)) {
            throw new PackageException(PackageException::FORMAT, 'not a regular file');
        }
        $in = fopen($path, 'rb');
        if ($in === false) {
            throw new PackageException(PackageException::FORMAT, 'unreadable');
        }

        return $in;
    }

    /** @param resource $in */
    private static function readExactly($in, int $n): string
    {
        $data = '';
        while (strlen($data) < $n) {
            $part = fread($in, $n - strlen($data));
            if ($part === false || $part === '') {
                throw new PackageException(PackageException::TRUNCATED);
            }
            $data .= $part;
        }

        return $data;
    }

    /** @internal for TarReader */
    public static function maxManifest(): int
    {
        return self::MAX_MANIFEST;
    }
}
