<?php

namespace App\Support\Backup;

/**
 * Incremental ustar reader for a decrypted package body. Hashes every member; with a target
 * directory it also writes them there (new files only, mode 0600). Refuses duplicate or
 * non-allowlisted names, members after the manifest, more than MAX_MEMBERS members and more than
 * $maxBytes of content in total.
 */
final class TarReader
{
    public const MAX_MEMBERS = 200000;

    private string $buffer = '';

    private ?string $name = null;

    private int $remaining = 0;

    private int $padding = 0;

    private ?\HashContext $hash = null;

    /** @var resource|null */
    private $out = null;

    private string $manifest = '';

    private bool $inManifest = false;

    private bool $manifestSeen = false;

    private bool $ended = false;

    private int $total = 0;

    private int $size = 0;

    /** @var array<string, array{size: int, sha256: string}> */
    private array $members = [];

    public function __construct(private readonly ?string $dir, private readonly int $maxBytes) {}

    public function feed(string $bytes): void
    {
        $this->buffer .= $bytes;
        while (true) {
            if ($this->name !== null) {
                if ($this->remaining > 0) {
                    if ($this->buffer === '') {
                        return;
                    }
                    $take = substr($this->buffer, 0, $this->remaining);
                    $this->buffer = (string) substr($this->buffer, strlen($take));
                    $this->remaining -= strlen($take);
                    $this->consume($take);
                    if ($this->remaining > 0) {
                        return;
                    }
                }
                if (strlen($this->buffer) < $this->padding) {
                    return;
                }
                if (trim(substr($this->buffer, 0, $this->padding), "\0") !== '') {
                    throw new PackageException(PackageException::FORMAT, 'tar padding');
                }
                $this->buffer = (string) substr($this->buffer, $this->padding);
                $this->close();

                continue;
            }
            if (strlen($this->buffer) < Tar::BLOCK) {
                return;
            }
            $block = substr($this->buffer, 0, Tar::BLOCK);
            $this->buffer = (string) substr($this->buffer, Tar::BLOCK);
            if ($this->ended) {
                if ($block !== str_repeat("\0", Tar::BLOCK)) {
                    throw new PackageException(PackageException::TAMPERED, 'data after the archive end');
                }

                continue;
            }
            $entry = Tar::parse($block);
            if ($entry === null) {
                $this->ended = true;

                continue;
            }
            $this->open($entry['name'], $entry['size']);
        }
    }

    /** @return array{manifest: string, members: array<string, array{size: int, sha256: string}>} */
    public function finish(): array
    {
        if (! $this->ended || $this->name !== null || ! $this->manifestSeen || trim($this->buffer, "\0") !== '') {
            throw new PackageException(PackageException::TRUNCATED, 'archive incomplete');
        }

        return ['manifest' => $this->manifest, 'members' => $this->members];
    }

    private function open(string $name, int $size): void
    {
        if ($this->manifestSeen) {
            throw new PackageException(PackageException::UNSAFE_MEMBER, 'member after the manifest');
        }
        if ($name === Package::MANIFEST) {
            if ($size > Package::maxManifest()) {
                throw new PackageException(PackageException::TOO_LARGE, 'manifest');
            }
            $this->inManifest = true;
        } elseif (! Package::isAllowedName($name) || isset($this->members[$name])) {
            throw new PackageException(PackageException::UNSAFE_MEMBER, $name);
        }
        if (count($this->members) >= self::MAX_MEMBERS) {
            throw new PackageException(PackageException::TOO_LARGE, 'member count');
        }
        $this->total += $size;
        if ($this->total > $this->maxBytes) {
            throw new PackageException(PackageException::TOO_LARGE, 'total size');
        }
        $this->name = $name;
        $this->size = $size;
        $this->remaining = $size;
        $this->padding = strlen(Tar::padding($size));
        $this->hash = hash_init('sha256');
        if ($this->dir !== null && ! $this->inManifest) {
            $target = $this->dir.'/'.$name;
            $parent = dirname($target);
            if (! is_dir($parent) && ! mkdir($parent, 0700, true)) {
                throw new \RuntimeException("Cannot create {$parent}");
            }
            $out = fopen($target, 'xb');
            if ($out === false) {
                throw new PackageException(PackageException::UNSAFE_MEMBER, $name);
            }
            chmod($target, 0600);
            $this->out = $out;
        }
    }

    private function consume(string $bytes): void
    {
        hash_update($this->hash, $bytes);
        if ($this->inManifest) {
            $this->manifest .= $bytes;
        } elseif ($this->out !== null) {
            for ($done = 0; $done < strlen($bytes);) {
                $n = fwrite($this->out, $done === 0 ? $bytes : substr($bytes, $done));
                if ($n === false || $n === 0) {
                    throw new \RuntimeException('Write failed during extraction (disk full?)');
                }
                $done += $n;
            }
        }
    }

    private function close(): void
    {
        $sha = hash_final($this->hash);
        if ($this->out !== null) {
            if (! fflush($this->out) || ! fclose($this->out)) {
                throw new \RuntimeException('Cannot finish an extracted file');
            }
            $this->out = null;
        }
        if ($this->inManifest) {
            $this->manifestSeen = true;
            $this->inManifest = false;
        } else {
            $this->members[(string) $this->name] = ['size' => $this->size, 'sha256' => $sha];
        }
        $this->name = null;
        $this->hash = null;
    }
}
