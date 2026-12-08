<?php

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\BackupTransfer;
use App\Support\Backup\BackupKey;
use App\Support\Backup\BackupStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The read model behind Backup & Pemulihan (docs/09 §6.4, §11): warning codes, the status cards and
 * the paginated history with the separate stages of each transfer.
 */

function stNow(): Carbon
{
    return Carbon::parse('2026-12-05 12:00:00', 'UTC');
}

function stKey(): void
{
    $params = BackupKey::newParameters();
    $public = BackupKey::publicKey(BackupKey::keyPair(BackupKey::generateCode(), $params));
    BackupEncryptionKey::query()->create([
        'key_id' => BackupKey::keyId($public), 'public_key' => $public, 'salt' => $params['salt'],
        'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'], 'active' => true, 'created_by' => userWithRole('owner')->id,
    ]);
}

function stRun(string $status, string $finished, string $kind = 'daily', array $extra = []): BackupRun
{
    $verified = $status === 'VERIFIED';

    return BackupRun::query()->create([
        'uuid' => (string) Str::uuid(), 'kind' => $kind, 'status' => $status, 'queued_at' => $finished, 'started_at' => $finished, 'finished_at' => $finished,
        'file_name' => $verified ? 'kasir-latansa_aaaaaaaa_20261205-020000_'.$kind.'.klb' : null,
        'size' => $verified ? 1000 : null, 'sha256' => $verified ? str_repeat('b', 64) : null, 'key_id' => 'abcdef0123456789',
        'failure_reason' => $status === 'FAILED' ? 'DISK_LOW' : null,
    ] + $extra);
}

function stTransfer(BackupRun $run, string $stage, string $at, string $method = 'FSA'): BackupTransfer
{
    return BackupTransfer::query()->create([
        'backup_run_id' => $run->id, 'user_id' => userWithRole('owner')->id, 'method' => $method, 'stage' => $stage, 'created_at' => $at,
        'drive_label' => $stage === 'EXTERNAL_CONFIRMED' ? 'Seagate biru' : null,
    ]);
}

function stBeat(string $at, ?int $free = 600, ?int $total = 1000): void
{
    DB::table('ops_status')->insert(['id' => 1, 'last_heartbeat_at' => $at, 'worker_version' => 'abc123', 'backups_free_bytes' => $free, 'backups_total_bytes' => $total]);
}

it('warns about everything on a fresh install', function () {
    $status = (new BackupStatus(stNow()))->summary();

    expect($status['warnings'])->toBe(['NO_KEY', 'BACKUP_OVERDUE', 'EXTERNAL_OVERDUE', 'WORKER_STALE'])
        ->and($status['key'])->toBe(['set' => false, 'key_id' => null])
        ->and($status['last_automatic'])->toBeNull()
        ->and($status['last_external'])->toBeNull();
});

it('has no warning when the key, a recent backup, an external copy and the worker are all in order', function () {
    stKey();
    $run = stRun('VERIFIED', '2026-12-05 02:30:00');
    stTransfer($run, 'FILE_VERIFIED', '2026-12-03 10:00:00');
    stBeat('2026-12-05 11:58:00');

    $status = (new BackupStatus(stNow()))->summary();

    expect($status['warnings'])->toBe([])
        ->and($status['key']['set'])->toBeTrue()
        ->and($status['key']['key_id'])->toMatch('/^[0-9a-f]{16}$/')
        ->and($status['last_automatic'])->toMatchArray(['uuid' => $run->uuid, 'status' => 'VERIFIED', 'finished_at' => '2026-12-05T02:30:00Z', 'size' => 1000])
        ->and($status['last_verified']['uuid'])->toBe($run->uuid)
        ->and($status['last_external'])->toMatchArray(['stage' => 'FILE_VERIFIED', 'method' => 'FSA', 'at' => '2026-12-03T10:00:00Z', 'backup_uuid' => $run->uuid])
        ->and($status['disk'])->toBe(['free_bytes' => 600, 'total_bytes' => 1000, 'used_percent' => 40.0])
        ->and($status['worker'])->toBe(['last_heartbeat_at' => '2026-12-05T11:58:00Z', 'version' => 'abc123']);
});

it('warns when the latest finished backup failed, until a later one is verified', function () {
    stKey();
    stBeat('2026-12-05 11:59:00');
    $ok = stRun('VERIFIED', '2026-12-05 02:30:00');
    stTransfer($ok, 'EXTERNAL_CONFIRMED', '2026-12-05 03:00:00', 'DOWNLOAD');
    stRun('FAILED', '2026-12-05 09:00:00', 'manual');

    expect((new BackupStatus(stNow()))->summary()['warnings'])->toBe(['BACKUP_FAILED']);

    stRun('VERIFIED', '2026-12-05 10:00:00', 'manual');
    expect((new BackupStatus(stNow()))->summary()['warnings'])->toBe([]);
});

it('uses the thresholds of 26 hours, 7 days, 80 percent disk and 5 minutes', function () {
    stKey();
    $run = stRun('VERIFIED', '2026-12-04 10:01:00'); // 25 h 59 min ago
    stTransfer($run, 'FILE_VERIFIED', '2026-11-28 12:01:00'); // 6 d 23 h 59 min ago
    stBeat('2026-12-05 11:55:01', 200, 1000); // 4 min 59 s ago; 80.0 % used
    expect((new BackupStatus(stNow()))->summary()['warnings'])->toBe([]);

    DB::table('ops_status')->update(['backups_free_bytes' => 199, 'last_heartbeat_at' => '2026-12-05 11:54:59']);
    DB::table('backup_runs')->update(['finished_at' => '2026-12-04 09:59:00']);
    DB::table('backup_transfers')->update(['created_at' => '2026-11-28 11:59:00']);

    expect((new BackupStatus(stNow()))->summary()['warnings'])->toBe(['BACKUP_OVERDUE', 'EXTERNAL_OVERDUE', 'DISK_HIGH', 'WORKER_STALE']);
});

it('does not count a failed or started transfer as an external copy', function () {
    stKey();
    stBeat('2026-12-05 11:59:00');
    $run = stRun('VERIFIED', '2026-12-05 02:30:00');
    stTransfer($run, 'STARTED', '2026-12-05 03:00:00');
    stTransfer($run, 'TRANSFER_FAILED', '2026-12-05 03:01:00');

    $status = (new BackupStatus(stNow()))->summary();

    expect($status['warnings'])->toBe(['EXTERNAL_OVERDUE'])->and($status['last_external'])->toBeNull();
});

it('lists the history newest first, 20 to a page, with each transfer stage', function () {
    $runs = [];
    for ($i = 0; $i < 25; $i++) {
        $runs[] = stRun('VERIFIED', Carbon::parse('2026-11-10 02:30:00', 'UTC')->addDays($i)->format('Y-m-d H:i:s'));
    }
    stTransfer($runs[24], 'STARTED', '2026-12-04 03:00:00');
    stTransfer($runs[24], 'FILE_VERIFIED', '2026-12-04 03:01:00');
    stTransfer($runs[24], 'EXTERNAL_CONFIRMED', '2026-12-04 03:02:00', 'CHECK');

    $first = (new BackupStatus(stNow()))->history();
    $second = (new BackupStatus(stNow()))->history(2);

    expect($first['total'])->toBe(25)->and($first['last_page'])->toBe(2)->and($first['per_page'])->toBe(20)
        ->and($first['data'])->toHaveCount(20)
        ->and($first['data'][0]['uuid'])->toBe($runs[24]->uuid)
        ->and($first['data'][19]['uuid'])->toBe($runs[5]->uuid)
        ->and(array_column($first['data'][0]['transfers'], 'stage'))->toBe(['STARTED', 'FILE_VERIFIED', 'EXTERNAL_CONFIRMED'])
        ->and($first['data'][0]['transfers'][2])->toMatchArray(['method' => 'CHECK', 'drive_label' => 'Seagate biru', 'at' => '2026-12-04T03:02:00Z'])
        ->and($first['data'][1]['transfers'])->toBe([])
        ->and($second['page'])->toBe(2)->and($second['data'])->toHaveCount(5)
        ->and($second['data'][4]['uuid'])->toBe($runs[0]->uuid);
});
