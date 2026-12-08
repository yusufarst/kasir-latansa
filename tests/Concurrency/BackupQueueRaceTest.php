<?php

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\Outlet;
use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Race;

/*
 * FT-BACKUP-02 (queueing) and FT-BACKUP-01 (key) under real contention: parallel "Buat backup sekarang"
 * with different keys queue exactly one backup, parallel resubmissions of one key queue it once, and two
 * first backup keys at once leave one active key.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->owner = userWithRole('owner');
    $this->root = sys_get_temp_dir().'/kasir-bkr-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/backups", 0700, true);
    config(['backup.backups_path' => "{$this->root}/backups", 'backup.min_free_bytes' => 1024]);
});

afterEach(fn () => Package::removeTree($this->root));

function bkrKey(): void
{
    $params = BackupKey::newParameters();
    $public = BackupKey::publicKey(BackupKey::keyPair(BackupKey::generateCode(), $params));
    BackupEncryptionKey::query()->create([
        'key_id' => BackupKey::keyId($public), 'public_key' => $public, 'salt' => $params['salt'],
        'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'], 'active' => true, 'created_by' => test()->owner->id,
    ]);
}

/** A redirect is the success of a form post; a refusal carries the contract error code. */
function bkrOutcome(TestResponse $response, string $ok): string
{
    return $response->isRedirect() ? $ok : (string) $response->json('error.code');
}

describe('FT-BACKUP-02 (concurrency)', function () {
    it('queues exactly one backup when several different requests arrive together', function () {
        bkrKey();

        $results = Race::run(array_fill(0, 4, fn () => bkrOutcome($this->actingAs($this->owner)
            ->postJson('/admin/backup', ['client_uuid' => (string) Str::uuid()]), 'QUEUED')));

        $codes = collect($results)->pluck('value')->countBy()->all();
        expect($codes['QUEUED'] ?? 0)->toBe(1, json_encode($results))->and($codes['BACKUP_RUNNING'] ?? 0)->toBe(3);
        expect(BackupRun::count())->toBe(1)->and(DB::table('audit_logs')->where('event', 'backup.requested')->count())->toBe(1);
    });

    it('queues once when the same request is sent several times together', function () {
        bkrKey();
        $uuid = (string) Str::uuid();

        $results = Race::run(array_fill(0, 4, fn () => bkrOutcome($this->actingAs($this->owner)
            ->postJson('/admin/backup', ['client_uuid' => $uuid]), 'OK')));

        // A parallel duplicate waits for the first transaction and then replays it.
        expect(collect($results)->pluck('value')->unique()->all())->toBe(['OK'], json_encode($results));
        expect(BackupRun::count())->toBe(1)->and(DB::table('audit_logs')->where('event', 'backup.requested')->count())->toBe(1);
    });
});

describe('FT-BACKUP-01 key (concurrency)', function () {
    it('leaves one active key when two first keys are saved together', function () {
        $bodies = array_map(function () {
            $code = BackupKey::generateCode();
            $groups = explode('-', $code);

            return ['client_uuid' => (string) Str::uuid(), 'recovery_code' => $code, 'acknowledged' => true, 'expected_key_id' => null,
                'retyped' => [['position' => 1, 'text' => $groups[0]], ['position' => 2, 'text' => $groups[1]], ['position' => 3, 'text' => $groups[2]]]];
        }, [0, 1]);

        $results = Race::run(array_map(fn (array $body) => fn () => bkrOutcome($this->actingAs($this->owner)
            ->withSession(['auth.password_confirmed_at' => time()])->postJson('/admin/backup/key', $body), 'SAVED'), $bodies));

        $codes = collect($results)->pluck('value')->sort()->values()->all();
        expect($codes)->toBe(['SAVED', 'STALE_VERSION'], json_encode($results));
        expect(BackupEncryptionKey::count())->toBe(1)->and(BackupEncryptionKey::query()->where('active', true)->count())->toBe(1);
    });
});
