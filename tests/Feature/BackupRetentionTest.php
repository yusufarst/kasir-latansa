<?php

use App\Models\BackupRun;
use App\Models\OpsEvent;
use App\Support\Backup\Package;
use App\Support\Backup\Retention;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
 * Retention on disk (docs/09 §6.4, FT-BACKUP-02): what the policy drops is marked PRUNED and its file
 * removed; what it keeps stays VERIFIED with its file. The selection itself is in BackupRetentionTest.
 */

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/kasir-ret-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
    config(['backup.backups_path' => $this->dir, 'backup.ops_connection' => 'pgsql']);
});

afterEach(fn () => Package::removeTree($this->dir));

/** A VERIFIED run and its file, finished at the given instant (UTC). */
function retRun(string $dir, string $kind, string $finishedUtc): BackupRun
{
    $uuid = (string) Str::uuid();
    $name = sprintf('kasir-latansa_aaaaaaaa_%s_%s.klb', Carbon::parse($finishedUtc, 'UTC')->setTimezone('Asia/Jakarta')->format('Ymd-His'), $kind);
    file_put_contents($dir.'/'.$name, 'synthetic package '.$uuid);

    return BackupRun::query()->create([
        'uuid' => $uuid, 'kind' => $kind, 'status' => 'VERIFIED', 'file_name' => $name, 'size' => 100,
        'sha256' => hash('sha256', $uuid), 'queued_at' => $finishedUtc, 'finished_at' => $finishedUtc,
    ]);
}

it('prunes what the policy drops, keeps what it keeps, and removes only the dropped files', function () {
    $now = Carbon::parse('2026-12-05 05:00:00', 'UTC'); // 12:00 WIB
    $dailies = [];
    for ($day = 19; $day >= 0; $day--) { // Nov 16 .. Dec 5, 02:30 WIB each
        $at = Carbon::parse('2026-12-05 02:30:00', 'Asia/Jakarta')->subDays($day)->utc()->format('Y-m-d H:i:s');
        $dailies[$at] = retRun($this->dir, 'daily', $at);
    }
    $preMigration = retRun($this->dir, 'pre-migration', '2026-12-01 03:00:00');
    $oldManual = retRun($this->dir, 'manual', '2026-11-04 03:00:00'); // 31 days old

    $pruned = Retention::apply('pgsql', $now);

    $keptDates = BackupRun::query()->where('status', 'VERIFIED')->where('kind', 'daily')->get()
        ->map(fn ($r) => $r->finished_at->setTimezone('Asia/Jakarta')->format('Y-m-d'))->sort()->values()->all();
    // The last 7 dates (Nov 29 .. Dec 5) and the Sunday of the week before (Nov 22) are kept.
    expect($keptDates)->toBe(['2026-11-22', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'])
        ->and($pruned)->toHaveCount(12 + 1)
        ->and(BackupRun::query()->where('status', 'PRUNED')->count())->toBe(13);

    foreach (BackupRun::query()->get() as $run) {
        $onDisk = is_file($this->dir.'/'.$run->file_name);
        expect($onDisk)->toBe($run->status === 'VERIFIED', "{$run->file_name} is {$run->status}");
        if ($run->status === 'PRUNED') {
            expect($run->pruned_at)->not->toBeNull()->and($run->sha256)->not->toBeNull(); // the history stays complete
        }
    }
    expect($preMigration->refresh()->status)->toBe('VERIFIED')
        ->and($oldManual->refresh()->status)->toBe('PRUNED')
        ->and(OpsEvent::query()->where('kind', 'retention.pruned')->count())->toBe(13);
    expect(count(glob($this->dir.'/*.klb')))->toBe(9); // 8 dailies and the pre-migration package
});

it('never prunes the last verified package and ignores runs that are not verified', function () {
    $only = retRun($this->dir, 'manual', '2025-01-01 03:00:00'); // nearly two years old
    $failed = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'daily', 'status' => 'FAILED', 'failure_reason' => 'NO_KEY', 'finished_at' => '2025-01-01 03:00:00']);

    expect(Retention::apply('pgsql', Carbon::parse('2026-12-05 05:00:00', 'UTC')))->toBe([])
        ->and($only->refresh()->status)->toBe('VERIFIED')
        ->and(is_file($this->dir.'/'.$only->file_name))->toBeTrue()
        ->and($failed->refresh()->status)->toBe('FAILED');
});

it('is idempotent and finishes a removal that failed earlier', function () {
    $now = Carbon::parse('2026-12-05 05:00:00', 'UTC');
    retRun($this->dir, 'daily', '2026-12-05 02:30:00');
    $stale = retRun($this->dir, 'manual', '2026-10-01 03:00:00');

    expect(Retention::apply('pgsql', $now))->toBe([$stale->id])
        ->and(Retention::apply('pgsql', $now))->toBe([]);

    file_put_contents($this->dir.'/'.$stale->file_name, 'came back'); // a file left behind by a failed unlink
    Retention::apply('pgsql', $now);

    expect(is_file($this->dir.'/'.$stale->file_name))->toBeFalse();
});
