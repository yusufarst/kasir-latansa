<?php

use App\Models\BackupRun;
use App\Support\Ops\BackupFreshness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The binding kasir:migrate asks before a production migration (docs/09 §5 step 7): only a VERIFIED
 * run finished inside the window counts; queued, running, failed and pruned runs never do.
 */

function backupRun(string $status, string $finishedAgo): void
{
    $verified = in_array($status, [BackupRun::VERIFIED, BackupRun::PRUNED], true);
    DB::table('backup_runs')->insert([
        'uuid' => (string) Str::uuid(),
        'kind' => 'pre-migration',
        'status' => $status,
        'file_name' => $verified ? 'kasir-latansa_test_20261205-000000_pre-migration.klb' : null,
        'size' => $verified ? 1 : null,
        'sha256' => $verified ? str_repeat('a', 64) : null,
        'finished_at' => DB::raw("now() - interval '{$finishedAgo}'"),
    ]);
}

it('reports no backup when there is none', function () {
    expect(app(BackupFreshness::class)->hasVerifiedBackupWithin(60))->toBeFalse();
});

it('counts only a verified run inside the window', function () {
    backupRun(BackupRun::VERIFIED, '61 minutes');
    backupRun(BackupRun::FAILED, '1 minute');
    backupRun(BackupRun::PRUNED, '1 minute');
    expect(app(BackupFreshness::class)->hasVerifiedBackupWithin(60))->toBeFalse();

    backupRun(BackupRun::VERIFIED, '59 minutes');
    expect(app(BackupFreshness::class)->hasVerifiedBackupWithin(60))->toBeTrue()
        ->and(app(BackupFreshness::class)->hasVerifiedBackupWithin(0))->toBeFalse();
});
