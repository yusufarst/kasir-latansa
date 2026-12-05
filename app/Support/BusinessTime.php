<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * WIB business dates (BR-23). Instants stay in UTC; business_date is the
 * Asia/Jakarta calendar date of the moment the transaction runs.
 */
final class BusinessTime
{
    public static function zone(): string
    {
        return (string) config('kasir.business_tz', 'Asia/Jakarta');
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::zone());
    }

    /** ISO date (Y-m-d) of the instant in WIB. */
    public static function date(?DateTimeInterface $at = null): string
    {
        $instant = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return $instant->setTimezone(self::zone())->format('Y-m-d');
    }

    /** YYMMDD used in document numbers (BR-22). */
    public static function numberDate(string $businessDate): string
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $businessDate, self::zone())->format('ymd');
    }

    /** UTC bounds [start, end) of a WIB date range, for period queries. */
    public static function utcRange(string $fromDate, string $toDate): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $fromDate.' 00:00:00', self::zone())->utc();
        $end = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $toDate.' 00:00:00', self::zone())->addDay()->utc();

        return [$start, $end];
    }

    /** "08-09-2026 14:35 WIB" for receipts and print views (COMMON-STANDARD §5.5). */
    public static function formatCompact(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::zone())->format('d-m-Y H:i').' WIB';
    }

    /** "08 September 2026" in Indonesian. */
    public static function formatDate(string|DateTimeInterface $date): string
    {
        $d = is_string($date)
            ? CarbonImmutable::createFromFormat('Y-m-d', $date, self::zone())
            : CarbonImmutable::instance($date)->setTimezone(self::zone());

        return $d->format('d').' '.self::MONTHS[(int) $d->format('n') - 1].' '.$d->format('Y');
    }

    /** "08 September 2026, 14:35 WIB". */
    public static function formatDateTime(DateTimeInterface $at, bool $seconds = false): string
    {
        $d = CarbonImmutable::instance($at)->setTimezone(self::zone());

        return self::formatDate($d).', '.$d->format($seconds ? 'H:i:s' : 'H:i').' WIB';
    }

    private const MONTHS = [
        'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];
}
