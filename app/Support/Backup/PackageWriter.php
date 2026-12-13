<?php

namespace App\Support\Backup;

/**
 * Writes one backup package (docs/09 §6.1–§6.2) as a stream:
 *
 *     "KLB1" | uint32 BE header length | header JSON | { uint32 BE length | secretstream chunk }…
 *
 * The body is a ustar archive encrypted with crypto_secretstream_xchacha20poly1305 under a random
 * file key sealed to the owner's public key. Every chunk carries the SHA-256 of the header bytes as
 * additional data, and the last chunk is tagged FINAL, so a changed header, a reordered, removed or
 * altered chunk, and a truncated file are all rejected by the reader. manifest.json is the last
 * member and lists the size and SHA-256 of every other member. Nothing is buffered beyond one chunk.
 */
final class PackageWriter
{
    public const MAGIC = 'KLB1';

    public const FORMAT = 1;

    public const APP = 'kasir-latansa';

    public const CHUNK = 1048576;

    /** @var resource */
    private $out;

    private string $state;

    private string $ad;

    private string $plain = '';

    private \HashContext $fileHash;

    private int $bytes = 0;

    /** @var array<string, array{size: int, sha256: string}> */
    private array $members = [];

    private bool $finished = false;

    /**
     * @param  array<string, mixed>  $header  app identity and versions (Package::HEADER_FIELDS)
     */
    public function __construct(private readonly string $path, private readonly array $header, string $publicKey)
    {
        $out = fopen($path, 'xb');
        if ($out === false) {
            throw new \RuntimeException("Cannot create {$path}");
        }
        $this->out = $out;
        chmod($path, 0600);
        $this->fileHash = hash_init('sha256');

        $fileKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$this->state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($fileKey);
        $sealed = sodium_crypto_box_seal($fileKey, $publicKey);
        sodium_memzero($fileKey);

        $json = json_encode($header + [
            'format' => self::FORMAT,
            'app' => self::APP,
            'sealed_key' => base64_encode($sealed),
            'stream_header' => base64_encode($streamHeader),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $head = self::MAGIC.pack('N', strlen($json)).$json;
        $this->ad = hash('sha256', $head, true);
        $this->raw($head);
    }

    /** Adds a file from disk, streamed in chunks. */
    public function addFile(string $name, string $source): void
    {
        $size = filesize($source);
        $in = fopen($source, 'rb');
        if ($size === false || $in === false) {
            throw new \RuntimeException("Cannot read {$source}");
        }
        $this->checkName($name);
        $hash = hash_init('sha256');
        $this->plainWrite(Tar::header($name, $size));
        $copied = 0;
        while (! feof($in)) {
            $block = fread($in, self::CHUNK);
            if ($block === false) {
                throw new \RuntimeException("Read failed on {$source}");
            }
            if ($block === '') {
                continue;
            }
            $copied += strlen($block);
            hash_update($hash, $block);
            $this->plainWrite($block);
        }
        fclose($in);
        if ($copied !== $size) {
            throw new \RuntimeException("{$source} changed while it was copied");
        }
        $this->plainWrite(Tar::padding($size));
        $this->members[$name] = ['size' => $size, 'sha256' => hash_final($hash)];
    }

    public function addString(string $name, string $contents): void
    {
        $this->checkName($name);
        $this->plainWrite(Tar::header($name, strlen($contents)).$contents.Tar::padding(strlen($contents)));
        $this->members[$name] = ['size' => strlen($contents), 'sha256' => hash('sha256', $contents)];
    }

    /**
     * Writes manifest.json (header fields, member list and $info), ends the archive and the stream.
     *
     * @param  array<string, mixed>  $info  counts and numbering high-water marks shown before a restore
     * @return array{sha256: string, size: int, manifest: array<string, mixed>}
     */
    public function finish(array $info = []): array
    {
        $manifest = array_intersect_key($this->header, array_flip(Package::HEADER_FIELDS)) + [
            'format' => self::FORMAT,
            'app' => self::APP,
            'members' => $this->members,
            'info' => $info,
        ];
        // Proof of origin over everything above (KASIR-NEW-08); left out only when there is no APP_KEY to sign with.
        $signature = PackageSignature::sign($manifest);
        if ($signature !== null) {
            $manifest[PackageSignature::FIELD] = $signature;
        }
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $this->plainWrite(Tar::header(Package::MANIFEST, strlen($json)).$json.Tar::padding(strlen($json)).Tar::end());
        $this->push($this->plain, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->plain = '';
        sodium_memzero($this->state);
        if (! fflush($this->out) || ! fsync($this->out) || ! fclose($this->out)) {
            throw new \RuntimeException("Cannot finish {$this->path}");
        }
        $this->finished = true;

        return ['sha256' => hash_final($this->fileHash), 'size' => $this->bytes, 'manifest' => $manifest];
    }

    /** Removes an unfinished file; a partial package is never left behind as if it were valid. */
    public function abort(): void
    {
        if (! $this->finished) {
            if (is_resource($this->out)) {
                fclose($this->out);
            }
            @unlink($this->path);
            $this->finished = true;
        }
    }

    private function checkName(string $name): void
    {
        if (! Package::isAllowedName($name) || isset($this->members[$name])) {
            throw new \InvalidArgumentException("Member name not allowed: {$name}");
        }
    }

    private function plainWrite(string $bytes): void
    {
        $this->plain .= $bytes;
        while (strlen($this->plain) >= self::CHUNK) {
            $this->push(substr($this->plain, 0, self::CHUNK), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->plain = substr($this->plain, self::CHUNK);
        }
    }

    private function push(string $message, int $tag): void
    {
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $message, $this->ad, $tag);
        $this->raw(pack('N', strlen($cipher)).$cipher);
    }

    private function raw(string $bytes): void
    {
        $length = strlen($bytes);
        for ($done = 0; $done < $length;) {
            $n = fwrite($this->out, $done === 0 ? $bytes : substr($bytes, $done));
            if ($n === false || $n === 0) {
                throw new \RuntimeException("Write failed on {$this->path} (disk full?)");
            }
            $done += $n;
        }
        hash_update($this->fileHash, $bytes);
        $this->bytes += $length;
    }
}
