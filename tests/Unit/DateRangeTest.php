<?php

use App\Support\Reports\DateRange;
use Carbon\CarbonImmutable;

/*
 * FT-RPT-03 (VS16-B, REV-12): presets and custom ranges of WIB calendar dates, inclusive at both ends, with
 * their comparison period and granularity. "Now" is fixed: Thursday 11 December 2026, 09:30 WIB.
 */

function rangeNow(string $at = '2026-12-11 09:30:00'): CarbonImmutable
{
    return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $at, 'Asia/Jakarta');
}

function rangeOf(string $key, ?CarbonImmutable $now = null): array
{
    $r = DateRange::preset($key, $now ?? rangeNow());

    return [$r->from, $r->to, $r->baselineFrom, $r->baselineTo, $r->granularity, $r->partial];
}

it('resolves every preset to inclusive WIB dates with its comparison period', function () {
    expect(rangeOf('today'))->toBe(['2026-12-11', '2026-12-11', '2026-12-10', '2026-12-10', 'hour', true])
        ->and(rangeOf('yesterday'))->toBe(['2026-12-10', '2026-12-10', '2026-12-09', '2026-12-09', 'hour', false])
        ->and(rangeOf('7d'))->toBe(['2026-12-05', '2026-12-11', '2026-11-28', '2026-12-04', 'day', true])
        ->and(rangeOf('30d'))->toBe(['2026-11-12', '2026-12-11', '2026-10-13', '2026-11-11', 'day', true])
        ->and(rangeOf('this_month'))->toBe(['2026-12-01', '2026-12-11', '2026-11-01', '2026-11-11', 'day', true])
        ->and(rangeOf('last_month'))->toBe(['2026-11-01', '2026-11-30', '2026-10-01', '2026-10-31', 'day', false])
        ->and(rangeOf('this_quarter'))->toBe(['2026-10-01', '2026-12-11', '2026-07-01', '2026-09-10', 'day', true])
        ->and(rangeOf('this_year'))->toBe(['2026-01-01', '2026-12-11', '2025-01-01', '2025-12-11', 'month', true])
        ->and(rangeOf('last_year'))->toBe(['2025-01-01', '2025-12-31', '2024-01-01', '2024-12-31', 'month', false]);
});

it('uses the WIB date, not the UTC date, near midnight', function () {
    // 00:30 WIB on 1 January 2027 is still 31 December 2026 in UTC.
    $now = rangeNow('2027-01-01 00:30:00');
    expect(rangeOf('today', $now))->toBe(['2027-01-01', '2027-01-01', '2026-12-31', '2026-12-31', 'hour', true])
        ->and(rangeOf('this_month', $now))->toBe(['2027-01-01', '2027-01-01', '2026-12-01', '2026-12-01', 'day', true])
        ->and(rangeOf('last_year', $now))->toBe(['2026-01-01', '2026-12-31', '2025-01-01', '2025-12-31', 'month', false]);
    // Today's baseline is yesterday up to the same time of day, as an instant in UTC.
    expect(DateRange::preset('today', $now)->baselineUntil)->toBe('2026-12-30T17:30:00+00:00');
});

it('clamps a running month, quarter or year to the shorter comparison period', function () {
    expect(rangeOf('this_month', rangeNow('2027-03-31 10:00:00')))->toBe(['2027-03-01', '2027-03-31', '2027-02-01', '2027-02-28', 'day', true])
        ->and(rangeOf('this_year', rangeNow('2028-02-29 10:00:00')))->toBe(['2028-01-01', '2028-02-29', '2027-01-01', '2027-02-28', 'month', true])
        ->and(rangeOf('this_quarter', rangeNow('2027-03-31 10:00:00')))->toBe(['2027-01-01', '2027-03-31', '2026-10-01', '2026-12-29', 'day', true]); // the same 89 elapsed days
});

it('accepts a custom range and compares it with the preceding range of the same length', function () {
    [$r, $error] = DateRange::resolve('custom', '2026-11-01', '2026-11-10', rangeNow());
    expect($error)->toBeNull()
        ->and([$r->key, $r->from, $r->to, $r->days(), $r->baselineFrom, $r->baselineTo, $r->granularity, $r->partial])
        ->toBe(['custom', '2026-11-01', '2026-11-10', 10, '2026-10-22', '2026-10-31', 'day', false])
        ->and($r->query())->toBe(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-10']);

    // One day is shown per hour; more than 92 days per month; a range that ends today is still running.
    expect(DateRange::resolve('custom', '2026-12-11', '2026-12-11', rangeNow())[0]->granularity)->toBe('hour')
        ->and(DateRange::resolve('custom', '2026-01-01', '2026-12-11', rangeNow())[0]->granularity)->toBe('month')
        ->and(DateRange::resolve('custom', '2026-12-01', '2026-12-11', rangeNow())[0]->partial)->toBeTrue();
    // from and to alone mean a custom range.
    expect(DateRange::resolve(null, '2026-11-01', '2026-11-02', rangeNow())[0]->key)->toBe('custom');
});

it('refuses an invalid range with an Indonesian message, falling back to today', function (?string $period, ?string $from, ?string $to, string $field, string $message) {
    [$r, $error] = DateRange::resolve($period, $from, $to, rangeNow());
    expect($r->key)->toBe('today')->and($error)->toBe(['field' => $field, 'message' => $message]);
})->with([
    'unknown preset' => ['kemarin-lusa', null, null, 'period', 'Periode tidak dikenal.'],
    'missing start' => ['custom', null, '2026-12-01', 'from', 'Isi tanggal awal.'],
    'missing end' => ['custom', '2026-12-01', '', 'to', 'Isi tanggal akhir.'],
    'not a date' => ['custom', '2026-02-30', '2026-03-01', 'from', 'Tanggal tidak valid. Gunakan format tanggal yang benar.'],
    'Indonesian format' => ['custom', '01-12-2026', '2026-12-02', 'from', 'Tanggal tidak valid. Gunakan format tanggal yang benar.'],
    'end before start' => ['custom', '2026-12-05', '2026-12-01', 'to', 'Tanggal akhir sebelum tanggal awal.'],
    'end in the future' => ['custom', '2026-12-01', '2026-12-12', 'to', 'Tanggal akhir tidak boleh melewati hari ini.'],
    'too early' => ['custom', '2019-12-31', '2020-01-02', 'from', 'Tanggal awal terlalu lama.'],
    'longer than 366 days' => ['custom', '2025-12-10', '2026-12-11', 'to', 'Rentang paling lama 366 hari.'],
]);

it('accepts exactly 366 days', function () {
    [$r, $error] = DateRange::resolve('custom', '2025-12-11', '2026-12-11', rangeNow());
    expect($error)->toBeNull()->and($r->days())->toBe(366);
});
