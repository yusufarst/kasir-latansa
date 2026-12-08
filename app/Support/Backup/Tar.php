<?php

namespace App\Support\Backup;

/**
 * The few parts of POSIX ustar a backup package needs: regular files only, fixed mode, owner and
 * time, so standard `tar` can read a decrypted body (docs/09 §10) and the reader can refuse anything
 * else (links, devices, directories, odd names).
 */
final class Tar
{
    public const BLOCK = 512;

    private const OCTAL_SIZE_MAX = 8589934591; // 11 octal digits

    public static function header(string $name, int $size): string
    {
        [$prefix, $short] = self::split($name);
        $head = str_pad($short, 100, "\0")
            ."0000600\0"
            ."0000000\0"
            ."0000000\0"
            .self::size($size)
            ."00000000000\0"
            .'        '
            .'0'
            .str_repeat("\0", 100)
            ."ustar\0".'00'
            .str_repeat("\0", 32)
            .str_repeat("\0", 32)
            ."0000000\0"
            ."0000000\0"
            .str_pad($prefix, 155, "\0")
            .str_repeat("\0", 12);
        $sum = array_sum(array_map('ord', str_split($head)));

        return substr_replace($head, sprintf("%06o\0 ", $sum), 148, 8);
    }

    public static function padding(int $size): string
    {
        $rest = $size % self::BLOCK;

        return $rest === 0 ? '' : str_repeat("\0", self::BLOCK - $rest);
    }

    public static function end(): string
    {
        return str_repeat("\0", self::BLOCK * 2);
    }

    /**
     * Parses one header block. Null for an end-of-archive (all-zero) block.
     *
     * @return array{name: string, size: int}|null
     */
    public static function parse(string $block): ?array
    {
        if (strlen($block) !== self::BLOCK) {
            throw new PackageException(PackageException::TRUNCATED, 'short tar header');
        }
        if ($block === str_repeat("\0", self::BLOCK)) {
            return null;
        }
        $stored = octdec(trim(substr($block, 148, 8), " \0"));
        $sum = array_sum(array_map('ord', str_split(substr_replace($block, '        ', 148, 8))));
        if (substr($block, 257, 6) !== "ustar\0" || $stored !== $sum) {
            throw new PackageException(PackageException::FORMAT, 'bad tar header');
        }
        $type = $block[156];
        if ($type !== '0' && $type !== "\0") {
            throw new PackageException(PackageException::UNSAFE_MEMBER, 'not a regular file');
        }
        $name = rtrim(substr($block, 0, 100), "\0");
        $prefix = rtrim(substr($block, 345, 155), "\0");

        return ['name' => $prefix === '' ? $name : $prefix.'/'.$name, 'size' => self::parseSize(substr($block, 124, 12))];
    }

    private static function size(int $size): string
    {
        if ($size < 0) {
            throw new \InvalidArgumentException('Negative size');
        }
        if ($size <= self::OCTAL_SIZE_MAX) {
            return sprintf("%011o\0", $size);
        }

        // GNU base-256: high bit set, big-endian binary in the remaining 11 bytes.
        return "\x80\0\0\0".pack('J', $size);
    }

    private static function parseSize(string $field): int
    {
        if ((ord($field[0]) & 0x80) !== 0) {
            if (substr($field, 0, 4) !== "\x80\0\0\0") {
                throw new PackageException(PackageException::TOO_LARGE, 'tar size');
            }
            $size = unpack('J', substr($field, 4))[1];
        } else {
            $digits = trim($field, " \0");
            if ($digits === '' || preg_match('/^[0-7]+$/', $digits) !== 1) {
                throw new PackageException(PackageException::FORMAT, 'tar size');
            }
            $size = octdec($digits);
        }
        if (! is_int($size) || $size < 0) {
            throw new PackageException(PackageException::TOO_LARGE, 'tar size');
        }

        return $size;
    }

    /** @return array{0: string, 1: string} prefix and name fields */
    private static function split(string $name): array
    {
        if (strlen($name) <= 100) {
            return ['', $name];
        }
        for ($i = strlen($name) - 1; $i > 0; $i--) {
            if ($name[$i] === '/' && $i <= 155 && strlen($name) - $i - 1 <= 100) {
                return [substr($name, 0, $i), substr($name, $i + 1)];
            }
        }
        throw new \InvalidArgumentException("Name too long for ustar: {$name}");
    }
}
