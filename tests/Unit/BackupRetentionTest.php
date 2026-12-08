<?php

use App\Support\Backup\Retention;
use Illuminate\Support\Carbon;

/*
 * Retention selection (docs/09 §6.4, FT-BACKUP-02): a pure function over verified runs, tested with
 * synthetic dates. 07:00 UTC is 14:00 WIB; the business time zone decides which date a run belongs to.
 */

const RET_POLICY = ['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'other_days' => 30];

function retNow(): Carbon
{
    return Carbon::parse('2026-12-05 05:00:00', 'UTC'); // 12:00 WIB, a Saturday
}

/** A daily package finished at 02:30 WIB on each of the last $days days, today included. Ids are 1-based, oldest first. */
function retDailies(int $days): array
{
    $runs = [];
    for ($i = 0; $i < $days; $i++) {
        $at = Carbon::parse('2026-12-05 02:30:00', 'Asia/Jakarta')->subDays($days - 1 - $i);
        $runs[] = ['id' => $i + 1, 'kind' => 'daily', 'finished_at' => $at->copy()->utc()];
    }

    return $runs;
}

/** The WIB date of every kept run, as Y-m-d, oldest first. */
function retKept(array $runs, array $pruned): array
{
    return collect($runs)->reject(fn ($r) => in_array($r['id'], $pruned, true))
        ->map(fn ($r) => Carbon::parse($r['finished_at'])->setTimezone('Asia/Jakarta')->format('Y-m-d'))->sort()->values()->all();
}

it('keeps the newest daily of the last 7 dates, 4 ISO weeks and 12 months, and prunes the rest', function () {
    $runs = retDailies(400); // 2025-11-01 .. 2026-12-05
    $pruned = Retention::select($runs, retNow(), RET_POLICY, 'Asia/Jakarta');
    $kept = retKept($runs, $pruned);

    $days = ['2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05']; // 7 dates
    $weeks = ['2026-11-22', '2026-11-15']; // Sundays that close ISO weeks 47 and 46 (weeks 48 and 49 are covered above)
    $months = ['2026-10-31', '2026-09-30', '2026-08-31', '2026-07-31', '2026-06-30', '2026-05-31', '2026-04-30', '2026-03-31', '2026-02-28', '2026-01-31']; // the other 10 of the last 12 months (Dec and Nov 2026 are covered above)
    $expected = array_merge($days, $weeks, $months);
    sort($expected);

    expect($kept)->toBe($expected)->and(count($kept))->toBe(19);
});

it('counts a run by its date in WIB, not in UTC', function () {
    // 18:00 UTC on Dec 4 is 01:00 WIB on Dec 5: the same date as the 02:30 WIB run, so only the newer one counts.
    $runs = [
        ['id' => 1, 'kind' => 'daily', 'finished_at' => Carbon::parse('2026-12-04 18:00:00', 'UTC')],
        ['id' => 2, 'kind' => 'daily', 'finished_at' => Carbon::parse('2026-12-04 19:30:00', 'UTC')],
    ];

    // With a policy of one date, week and month only the newest run of that date stays.
    expect(Retention::select($runs, retNow(), ['daily' => 1, 'weekly' => 1, 'monthly' => 1, 'other_days' => 30], 'Asia/Jakarta'))->toBe([1]);
});

it('keeps manual, pre-migration and pre-recovery packages for 30 days', function () {
    $runs = [
        ...retDailies(3), // ids 1..3, Dec 3..5
        ['id' => 10, 'kind' => 'manual', 'finished_at' => retNow()->copy()->subDays(29)],
        ['id' => 11, 'kind' => 'pre-migration', 'finished_at' => retNow()->copy()->subDays(30)->addMinute()],
        ['id' => 12, 'kind' => 'pre-recovery', 'finished_at' => retNow()->copy()->subDays(31)],
        ['id' => 13, 'kind' => 'manual', 'finished_at' => retNow()->copy()->subDays(90)],
    ];

    expect(Retention::select($runs, retNow(), RET_POLICY, 'Asia/Jakarta'))->toBe([12, 13]); // newest first
});

it('does not let a manual package displace the daily of its date', function () {
    $runs = [
        ['id' => 1, 'kind' => 'daily', 'finished_at' => Carbon::parse('2026-10-20 02:30:00', 'Asia/Jakarta')],
        ['id' => 2, 'kind' => 'manual', 'finished_at' => Carbon::parse('2026-10-20 15:00:00', 'Asia/Jakarta')],
        ['id' => 3, 'kind' => 'daily', 'finished_at' => Carbon::parse('2026-12-05 02:30:00', 'Asia/Jakarta')],
    ];

    // The manual package is 46 days old and goes; it was not "the newest of Oct 20", the daily was.
    expect(Retention::select($runs, retNow(), RET_POLICY, 'Asia/Jakarta'))->toBe([2]);
});

it('never deletes the newest verified package, whatever its kind or age', function () {
    $old = [['id' => 5, 'kind' => 'manual', 'finished_at' => retNow()->copy()->subDays(400)]];
    expect(Retention::select($old, retNow(), RET_POLICY, 'Asia/Jakarta'))->toBe([]);

    // Dailies stopped long ago; the newest is a stale manual package and the only survivor of its kind.
    $runs = [
        ['id' => 1, 'kind' => 'daily', 'finished_at' => retNow()->copy()->subDays(500)],
        ['id' => 2, 'kind' => 'manual', 'finished_at' => retNow()->copy()->subDays(200)],
        ['id' => 3, 'kind' => 'manual', 'finished_at' => retNow()->copy()->subDays(300)],
    ];
    $pruned = Retention::select($runs, retNow(), RET_POLICY, 'Asia/Jakarta');
    expect($pruned)->toBe([3]); // the daily is the only one of its kind; the newest manual package stays
    expect(Retention::select([], retNow(), RET_POLICY, 'Asia/Jakarta'))->toBe([]);
});

it('breaks a tie on the same instant by the higher id', function () {
    $at = retNow()->copy()->subDays(100);
    $runs = [['id' => 1, 'kind' => 'manual', 'finished_at' => $at], ['id' => 2, 'kind' => 'manual', 'finished_at' => $at]];

    expect(Retention::select($runs, retNow(), RET_POLICY, 'Asia/Jakarta'))->toBe([1]);
});

it('groups ISO weeks across the year boundary', function () {
    // 2026-12-31 (Thursday) and 2027-01-01 (Friday) are in ISO week 53 of 2026; 2027-01-04 starts week 1.
    $runs = [
        ['id' => 1, 'kind' => 'daily', 'finished_at' => Carbon::parse('2026-12-31 02:30:00', 'Asia/Jakarta')],
        ['id' => 2, 'kind' => 'daily', 'finished_at' => Carbon::parse('2027-01-01 02:30:00', 'Asia/Jakarta')],
        ['id' => 3, 'kind' => 'daily', 'finished_at' => Carbon::parse('2027-01-04 02:30:00', 'Asia/Jakarta')],
    ];
    $now = Carbon::parse('2027-01-04 05:00:00', 'UTC');

    expect(Retention::select($runs, $now, ['daily' => 1, 'weekly' => 2, 'monthly' => 1, 'other_days' => 30], 'Asia/Jakarta'))->toBe([1]); // week 53: id 2 stays; week 1: id 3 stays; month Jan: id 3
});
