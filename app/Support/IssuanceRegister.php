<?php

namespace App\Support;

/**
 * The issuance register (docs/09 §8): every allocated document number and product code is appended
 * to a file outside the database, inside the business transaction and before it commits, with an
 * exclusive lock and fsync. A restore never rolls the register back, so the numbering floors after a
 * restore can be raised above every number that may exist on paper. A rolled-back transaction leaves
 * an unused entry, which can only raise a floor (a gap), never cause a reuse. If the append fails
 * the transaction fails with BUSY: no number is issued that the register does not hold.
 */
final class IssuanceRegister
{
    public const FILE = 'issuance.log';

    public static function path(): string
    {
        return rtrim((string) config('backup.ledger_path', storage_path('app/ledger')), '/').'/'.self::FILE;
    }

    public static function document(string $docType, int $outletId, string $businessDate, int $number): void
    {
        self::append(['t' => $docType, 'o' => $outletId, 'd' => $businessDate, 'n' => $number]);
    }

    public static function productCode(int $value): void
    {
        self::append(['t' => 'PRODUCT_CODE', 'n' => $value]);
    }

    /**
     * Highest recorded number per counter: "TYPE|outlet|date" for documents, "PRODUCT_CODE" for the
     * product code sequence. Null when the file is missing or a line cannot be read, because a floor
     * computed from a damaged register is not reliable (§8).
     *
     * @return array<string, int>|null
     */
    public static function highWaterMarks(?string $path = null): ?array
    {
        $path ??= self::path();
        if (! is_file($path)) {
            return null;
        }
        $in = fopen($path, 'rb');
        if ($in === false || ! flock($in, LOCK_SH)) {
            return null;
        }
        $marks = [];
        try {
            while (($line = fgets($in)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $e = json_decode($line, true);
                if (! is_array($e) || ! is_string($e['t'] ?? null) || ! is_int($e['n'] ?? null)) {
                    return null;
                }
                $key = $e['t'] === 'PRODUCT_CODE' ? 'PRODUCT_CODE' : $e['t'].'|'.($e['o'] ?? '').'|'.($e['d'] ?? '');
                $marks[$key] = max($marks[$key] ?? 0, $e['n']);
            }
        } finally {
            flock($in, LOCK_UN);
            fclose($in);
        }

        return $marks;
    }

    /** @param array<string, int|string> $entry */
    private static function append(array $entry): void
    {
        $path = self::path();
        $dir = dirname($path);
        $line = json_encode($entry + ['at' => gmdate('Y-m-d\TH:i:s\Z')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        $out = (is_dir($dir) || @mkdir($dir, 0700, true)) ? @fopen($path, 'ab') : false;
        if ($out === false) {
            report(new \RuntimeException('Issuance register cannot be opened'));
            throw new ApiError('BUSY');
        }
        try {
            if (! flock($out, LOCK_EX) || fwrite($out, $line) !== strlen($line) || ! fflush($out) || ! fsync($out)) {
                report(new \RuntimeException('Issuance register append failed'));
                throw new ApiError('BUSY');
            }
        } finally {
            flock($out, LOCK_UN);
            fclose($out);
        }
    }
}
