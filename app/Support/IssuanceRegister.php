<?php

namespace App\Support;

/**
 * The issuance register (docs/09 §8): every allocated document number and product code is appended
 * to a file outside the database, inside the business transaction and before it commits, with an
 * exclusive lock and fsync. A restore never rolls the register back, so the numbering floors after a
 * restore can be raised above every number that may exist on paper. A rolled-back transaction leaves
 * an unused entry, which can only raise a floor (a gap), never cause a reuse. If the append fails
 * the transaction fails with BUSY: no number is issued that the register does not hold.
 *
 * Every append first takes the numbering fence in shared mode (NumberingFence): while a recovery holds it
 * nothing is appended or issued, so the register and the live counters a recovery reads are complete.
 * Since VS15 a document entry carries the printed outlet code ("c") next to the outlet id ("o"), so the
 * floor of a printed prefix survives the outlet row (docs/09 §8).
 */
final class IssuanceRegister
{
    public const FILE = 'issuance.log';

    public static function path(): string
    {
        return rtrim((string) config('backup.ledger_path', storage_path('app/ledger')), '/').'/'.self::FILE;
    }

    /**
     * One allocated document number. The outlet code is what is printed, so it is recorded with the id: a
     * restore can then raise the floor of the printed prefix even when the outlet row itself is gone (an
     * outlet re-created with the same code gets a new id). $outletId is null for a floor raised by hand for
     * an outlet code that has no row (kasir:numbering-floor).
     */
    public static function document(string $docType, ?int $outletId, string $businessDate, int $number, string $outletCode): void
    {
        $entry = ['t' => $docType];
        if ($outletId !== null) {
            $entry['o'] = $outletId;
        }
        self::append($entry + ['c' => strtoupper($outletCode), 'd' => $businessDate, 'n' => $number]);
    }

    public static function productCode(int $value): void
    {
        self::append(['t' => 'PRODUCT_CODE', 'n' => $value]);
    }

    /**
     * Highest recorded number per counter: "TYPE|outlet|date" for documents (by outlet id, as before VS15),
     * "PRODUCT_CODE" for the product code sequence. Null when the file is missing or a line cannot be read,
     * because a floor computed from a damaged register is not reliable (§8).
     *
     * @return array<string, int>|null
     */
    public static function highWaterMarks(?string $path = null): ?array
    {
        $read = self::read($path);
        if ($read === null) {
            return null;
        }

        return $read['ids'] + ($read['has_product_code'] ? ['PRODUCT_CODE' => $read['product_code']] : []);
    }

    /**
     * The whole register, keyed both ways: `ids` "TYPE|outletId|date", `codes` "TYPE|CODE|date" (entries
     * written since VS15 carry the printed outlet code), `uncoded` the id-keyed entries that carry no code
     * (written before VS15), and the highest product code. Null when the file is missing or any line cannot
     * be read.
     *
     * @return array{ids: array<string, int>, codes: array<string, int>, uncoded: array<string, int>, product_code: int, has_product_code: bool}|null
     */
    public static function read(?string $path = null): ?array
    {
        $path ??= self::path();
        if (! is_file($path)) {
            return null;
        }
        $in = fopen($path, 'rb');
        if ($in === false || ! flock($in, LOCK_SH)) {
            return null;
        }
        $out = ['ids' => [], 'codes' => [], 'uncoded' => [], 'product_code' => 0, 'has_product_code' => false];
        try {
            while (($line = fgets($in)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $e = json_decode($line, true);
                if (! is_array($e) || ! is_string($e['t'] ?? null) || ! is_int($e['n'] ?? null)) {
                    return null;
                }
                if ($e['t'] === 'PRODUCT_CODE') {
                    $out['product_code'] = max($out['product_code'], $e['n']);
                    $out['has_product_code'] = true;

                    continue;
                }
                $date = $e['d'] ?? null;
                $id = $e['o'] ?? null;
                $code = $e['c'] ?? null;
                if (! is_string($date) || ($id === null && $code === null) || ($id !== null && ! is_int($id)) || ($code !== null && ! is_string($code))) {
                    return null;
                }
                if ($id !== null) {
                    $key = $e['t'].'|'.$id.'|'.$date;
                    $out['ids'][$key] = max($out['ids'][$key] ?? 0, $e['n']);
                    if ($code === null) {
                        $out['uncoded'][$key] = max($out['uncoded'][$key] ?? 0, $e['n']);
                    }
                }
                if ($code !== null) {
                    $key = $e['t'].'|'.strtoupper($code).'|'.$date;
                    $out['codes'][$key] = max($out['codes'][$key] ?? 0, $e['n']);
                }
            }
        } finally {
            flock($in, LOCK_UN);
            fclose($in);
        }

        return $out;
    }

    /** @param array<string, int|string> $entry */
    private static function append(array $entry): void
    {
        // Every allocation holds the numbering fence until its transaction ends, so a recovery that reads
        // this register never misses a number that commits afterwards (docs/09 §8).
        NumberingFence::enter();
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
