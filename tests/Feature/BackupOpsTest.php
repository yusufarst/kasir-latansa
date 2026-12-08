<?php

use App\Models\BackupRun;
use App\Models\OpsEvent;
use App\Support\Backup\BackupKey;
use App\Support\Backup\OpsLock;
use App\Support\Backup\OpsWorker;
use App\Support\Backup\Package;
use App\Support\Backup\PackageWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * The ops worker and its commands (docs/09 §3, §6.4, §10). The worker's database work goes through
 * `backup.ops_connection`, pointed here at the test connection so everything stays in the test
 * transaction; the full dump run is in BackupEngineTest.
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/kasir-ops-'.bin2hex(random_bytes(6));
    foreach (['backups', 'files', 'ledger', 'locks'] as $dir) {
        mkdir("{$this->root}/{$dir}", 0700, true);
    }
    config([
        'backup.ops_connection' => 'pgsql',
        'backup.backups_path' => "{$this->root}/backups",
        'backup.files_path' => "{$this->root}/files",
        'backup.ledger_path' => "{$this->root}/ledger",
        'backup.shared_lock_path' => "{$this->root}/locks",
        'backup.daily_at' => '00:00', // always due
    ]);
});

afterEach(fn () => Package::removeTree($this->root));

/** Moves a run's timestamps back by $minutes, as if it had happened earlier. */
function opsAge(BackupRun $run, int $minutes): void
{
    DB::table('backup_runs')->where('id', $run->id)->update([
        'started_at' => DB::raw("now() - interval '{$minutes} minutes'"),
        'finished_at' => DB::raw("now() - interval '{$minutes} minutes'"),
    ]);
}

describe('the daily backup', function () {
    it('is queued once the daily time has passed, and only once per date', function () {
        config(['backup.daily_at' => '24:00']); // next midnight
        expect((new OpsWorker)->scheduleDaily())->toBeNull();

        config(['backup.daily_at' => '00:00']);
        $run = (new OpsWorker)->scheduleDaily();

        expect($run)->not->toBeNull()
            ->and($run->kind)->toBe('daily')
            ->and($run->status)->toBe('QUEUED')
            ->and($run->requested_by)->toBeNull()
            ->and((new OpsWorker)->scheduleDaily())->toBeNull() // already queued
            ->and(OpsEvent::query()->where('kind', 'backup.queued')->count())->toBe(1);

        $run->forceFill(['status' => 'RUNNING'])->save();
        expect((new OpsWorker)->scheduleDaily())->toBeNull(); // running
    });

    it('is not queued again once one is verified for the date', function () {
        $run = (new OpsWorker)->scheduleDaily();
        $run->forceFill(['status' => 'VERIFIED', 'file_name' => 'kasir-latansa_aaaaaaaa_20261205-020000_daily.klb', 'size' => 1, 'sha256' => str_repeat('a', 64), 'finished_at' => now()])->save();

        expect((new OpsWorker)->scheduleDaily())->toBeNull();
    });

    it('retries a failure after 30 minutes, at most 3 times per date', function () {
        $worker = new OpsWorker;
        $first = $worker->scheduleDaily();
        $first->forceFill(['status' => 'FAILED', 'failure_reason' => 'DISK_LOW'])->save();
        opsAge($first, 10);
        expect($worker->scheduleDaily())->toBeNull(); // failed 10 minutes ago: too soon

        opsAge($first, 31);
        $second = $worker->scheduleDaily();
        expect($second)->not->toBeNull()->and($second->id)->not->toBe($first->id);

        $second->forceFill(['status' => 'FAILED', 'failure_reason' => 'DISK_LOW'])->save();
        opsAge($second, 31);
        $third = $worker->scheduleDaily();
        expect($third)->not->toBeNull();

        $third->forceFill(['status' => 'FAILED', 'failure_reason' => 'DISK_LOW'])->save();
        opsAge($third, 31);
        expect($worker->scheduleDaily())->toBeNull() // three failures today: stop
            ->and(BackupRun::query()->where('kind', 'daily')->count())->toBe(3);
    });
});

describe('the worker loop', function () {
    it('writes the heartbeat and disk figures at most once a minute', function () {
        $worker = new OpsWorker;
        $worker->heartbeat();
        $row = DB::table('ops_status')->first();
        expect($row->id)->toBe(1)
            ->and($row->worker_version)->toBe('test')
            ->and($row->backups_free_bytes)->toBeGreaterThan(0)
            ->and($row->backups_total_bytes)->toBeGreaterThanOrEqual($row->backups_free_bytes);

        DB::table('ops_status')->update(['worker_version' => 'marker']);
        $worker->heartbeat();
        expect(DB::table('ops_status')->value('worker_version'))->toBe('marker'); // throttled

        $worker->heartbeat(force: true);
        expect(DB::table('ops_status')->value('worker_version'))->toBe('test')
            ->and(DB::table('ops_status')->count())->toBe(1);
    });

    it('claims queued runs in order and runs each one', function () {
        config(['backup.daily_at' => '24:00']);
        $a = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'manual']);
        $b = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'pre-migration']);

        $this->artisan('kasir:ops', ['--once' => true])->expectsOutputToContain($a->fresh()->uuid)->assertSuccessful();

        // No backup key in this test: both end FAILED with NO_KEY, in queue order, and the worker lives on.
        expect(BackupRun::query()->orderBy('id')->pluck('status', 'id')->all())->toBe([$a->id => 'FAILED', $b->id => 'FAILED'])
            ->and(BackupRun::query()->pluck('failure_reason')->unique()->all())->toBe(['NO_KEY'])
            ->and(OpsEvent::query()->where('kind', 'backup.started')->orderBy('id')->pluck('backup_run_id')->all())->toBe([$a->id, $b->id])
            ->and(DB::table('ops_status')->value('last_heartbeat_at'))->not->toBeNull();
    });

    it('queues and runs the daily backup in the same iteration', function () {
        $this->artisan('kasir:ops', ['--once' => true])->assertSuccessful();

        $daily = BackupRun::query()->where('kind', 'daily')->sole();
        expect($daily->status)->toBe('FAILED')->and($daily->failure_reason)->toBe('NO_KEY');
        $this->artisan('kasir:ops', ['--once' => true])->assertSuccessful();
        expect(BackupRun::query()->where('kind', 'daily')->count())->toBe(1); // failed just now: not retried yet
    });

    it('fails a run whose worker stopped, but not one that is still within its grace period', function () {
        $stale = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'daily', 'status' => 'RUNNING']);
        $fresh = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'RUNNING']);
        opsAge($stale, 10);
        DB::table('backup_runs')->where('id', $stale->id)->update(['finished_at' => null]);
        DB::table('backup_runs')->where('id', $fresh->id)->update(['started_at' => DB::raw('now()')]);

        expect((new OpsWorker)->recoverOrphans())->toBe(1);

        expect($stale->refresh()->status)->toBe('FAILED')
            ->and($stale->failure_reason)->toBe('WORKER_RESTART')
            ->and($stale->finished_at)->not->toBeNull()
            ->and($fresh->refresh()->status)->toBe('RUNNING');
    });

    it('leaves running runs alone while another worker holds the advisory lock', function () {
        $running = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'RUNNING']);
        opsAge($running, 10);
        DB::table('backup_runs')->where('id', $running->id)->update(['finished_at' => null]);
        $other = Race::pdo();
        $other->query('SELECT pg_advisory_lock('.OpsLock::ADVISORY_KEY.')');

        expect((new OpsWorker)->recoverOrphans())->toBe(0)
            ->and($running->refresh()->status)->toBe('RUNNING');
        $other->query('SELECT pg_advisory_unlock('.OpsLock::ADVISORY_KEY.')');
        expect((new OpsWorker)->recoverOrphans())->toBe(1);
    });
});

describe('kasir:backup-now', function () {
    it('queues a run of the given kind and prints its uuid', function () {
        $this->artisan('kasir:backup-now', ['--kind' => 'pre-migration'])->assertSuccessful();

        $run = BackupRun::query()->sole();
        expect($run->kind)->toBe('pre-migration')
            ->and($run->status)->toBe('QUEUED')
            ->and(OpsEvent::query()->where('backup_run_id', $run->id)->value('kind'))->toBe('backup.queued');
        $this->artisan('kasir:backup-now')->assertSuccessful(); // manual by default
        expect(BackupRun::query()->where('kind', 'manual')->count())->toBe(1);
    });

    it('refuses a kind it does not queue', function () {
        $this->artisan('kasir:backup-now', ['--kind' => 'daily'])->assertExitCode(2);
        $this->artisan('kasir:backup-now', ['--kind' => 'whatever'])->assertExitCode(2);

        expect(BackupRun::query()->count())->toBe(0);
    });
});

describe('kasir:backup-decrypt', function () {
    /** A real package written with the public key and the derivation parameters in its header. */
    function opsPackage(string $dir): array
    {
        $code = BackupKey::generateCode();
        $params = BackupKey::newParameters();
        $pair = BackupKey::keyPair($code, $params);
        $public = BackupKey::publicKey($pair);
        $path = $dir.'/disaster.klb';
        $writer = new PackageWriter($path, [
            'instance_id' => (string) Str::uuid(), 'key_id' => BackupKey::keyId($public),
            'kdf_salt' => base64_encode($params['salt']), 'kdf_opslimit' => $params['opslimit'], 'kdf_memlimit' => $params['memlimit'],
            'created_at' => '2026-12-05T19:00:00Z', 'kind' => 'daily', 'app_version' => 'test', 'schema_version' => '2026_12_05_000900_x', 'pg_version' => '18.7',
        ], $public);
        $writer->addString(Package::DB_DUMP, 'PGDMP-synthetic');
        $writer->addString(Package::LEDGER, "{\"number\":1}\n");
        $writer->finish();

        return ['path' => $path, 'code' => $code];
    }

    it('asks for the recovery code, verifies and extracts, and never prints the code', function () {
        $package = opsPackage($this->root);
        $target = $this->root.'/out';

        $this->artisan('kasir:backup-decrypt', ['package' => $package['path'], 'target-dir' => $target])
            ->expectsQuestion('Recovery code (not shown)', strtolower($package['code']))
            ->doesntExpectOutputToContain($package['code'])
            ->doesntExpectOutputToContain(str_replace('-', '', $package['code']))
            ->assertSuccessful();

        expect(file_get_contents($target.'/db.dump'))->toBe('PGDMP-synthetic')
            ->and(file_get_contents($target.'/ledger/issuance.log'))->toBe("{\"number\":1}\n");
    });

    it('refuses the wrong code and leaves nothing behind', function () {
        $package = opsPackage($this->root);
        $target = $this->root.'/out';

        $this->artisan('kasir:backup-decrypt', ['package' => $package['path'], 'target-dir' => $target])
            ->expectsQuestion('Recovery code (not shown)', BackupKey::generateCode())
            ->expectsOutputToContain('KEY_MISMATCH')
            ->assertFailed();

        expect(file_exists($target))->toBeFalse();
    });

    it('refuses a malformed code, an existing target and a file that is not a package', function () {
        $package = opsPackage($this->root);

        $this->artisan('kasir:backup-decrypt', ['package' => $package['path'], 'target-dir' => $this->root.'/out'])
            ->expectsQuestion('Recovery code (not shown)', 'ABCD-EFGH')
            ->assertExitCode(2);

        mkdir($this->root.'/exists');
        $this->artisan('kasir:backup-decrypt', ['package' => $package['path'], 'target-dir' => $this->root.'/exists'])->assertExitCode(2);

        file_put_contents($this->root.'/plain.klb', 'not a package');
        $this->artisan('kasir:backup-decrypt', ['package' => $this->root.'/plain.klb', 'target-dir' => $this->root.'/out2'])
            ->expectsOutputToContain('FORMAT')
            ->assertFailed();
        expect(file_exists($this->root.'/out'))->toBeFalse();
    });
});
