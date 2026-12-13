<?php

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\OpsEvent;
use App\Models\Outlet;
use App\Models\Product;
use App\Support\Backup\BackupEngine;
use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Backup\PackageException;
use App\Support\Backup\Pg;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-BACKUP-02 (docs/09 §12): a package is created, encrypted and verified; its manifest and
 * checksums are correct; DISK_LOW stops before any write. Retention is in RetentionTest.
 *
 * The full run needs real commits (pg_dump reads from another session), so it runs against the
 * concurrency database like tests/Concurrency; the failure paths stay inside the test transaction.
 */

/** Temporary backups, files, ledger and lock folders for one test; config points at them. */
function bkSandbox(): string
{
    $root = sys_get_temp_dir().'/kasir-bk-'.bin2hex(random_bytes(6));
    foreach (['backups', 'files', 'ledger', 'locks'] as $dir) {
        mkdir("{$root}/{$dir}", 0700, true);
    }
    config([
        'backup.backups_path' => "{$root}/backups",
        'backup.files_path' => "{$root}/files",
        'backup.ledger_path' => "{$root}/ledger",
        'backup.shared_lock_path' => "{$root}/locks",
        'backup.lock_wait_seconds' => 5,
        'backup.lock_poll_seconds' => 1,
        'backup.min_free_bytes' => 1024,
    ]);
    $GLOBALS['bk_roots'][] = $root;

    return $root;
}

afterEach(function () {
    foreach ($GLOBALS['bk_roots'] ?? [] as $root) {
        Package::removeTree($root);
    }
    $GLOBALS['bk_roots'] = [];
});

/** Stores an active backup key (public half only) and returns the secret pair for checking. */
function bkKey(?int $createdBy = null): array
{
    $code = BackupKey::generateCode();
    $params = BackupKey::newParameters();
    $pair = BackupKey::keyPair($code, $params);
    $public = BackupKey::publicKey($pair);
    BackupEncryptionKey::query()->create([
        'key_id' => BackupKey::keyId($public),
        'public_key' => $public,
        'salt' => $params['salt'],
        'opslimit' => $params['opslimit'],
        'memlimit' => $params['memlimit'],
        'active' => true,
        'created_by' => $createdBy ?? userWithRole('owner')->id,
    ]);

    return ['code' => $code, 'params' => $params, 'pair' => $pair, 'id' => BackupKey::keyId($public)];
}

function bkRun(string $kind = 'manual'): BackupRun
{
    return BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => $kind])->refresh();
}

/** Fails the test unless the folder holds nothing at all (not even `.tmp`). */
function bkEmpty(string $dir): bool
{
    return array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) === [];
}

describe('failure paths', function () {
    beforeEach(function () {
        $this->root = bkSandbox();
        config(['backup.ops_connection' => 'pgsql']); // the test transaction: nothing is dumped here
    });

    it('fails with NO_KEY and writes nothing when no backup key is set', function () {
        $run = (new BackupEngine)->run(bkRun());

        expect($run->status)->toBe('FAILED')
            ->and($run->failure_reason)->toBe('NO_KEY')
            ->and($run->finished_at)->not->toBeNull()
            ->and($run->file_name)->toBeNull()
            ->and(bkEmpty($this->root.'/backups'))->toBeTrue()
            ->and(OpsEvent::query()->where('backup_run_id', $run->id)->pluck('kind')->all())->toBe(['backup.started', 'backup.failed']);
    });

    it('fails with DISK_LOW before creating any file', function () {
        bkKey();
        config(['backup.min_free_bytes' => PHP_INT_MAX]);

        $run = (new BackupEngine)->run(bkRun());

        expect($run->status)->toBe('FAILED')
            ->and($run->failure_reason)->toBe('DISK_LOW')
            ->and($run->failure_detail)->toContain('needed')
            ->and(bkEmpty($this->root.'/backups'))->toBeTrue()
            ->and(OpsEvent::query()->where('backup_run_id', $run->id)->pluck('kind')->all())->toContain('disk.low', 'backup.failed');
    });

    it('needs room for twice the last verified package, not just once', function () {
        bkKey();
        config(['backup.min_free_bytes' => 0]);
        $free = (int) BackupEngine::freeBytes($this->root.'/backups');
        // 60 % of the free space fits once but not twice; the margin absorbs other writers on the volume.
        BackupRun::query()->create([
            'uuid' => (string) Str::uuid(), 'kind' => 'daily', 'status' => 'VERIFIED', 'file_name' => 'kasir-latansa_aaaaaaaa_20261204-020000_daily.klb',
            'size' => intdiv($free * 3, 5), 'sha256' => str_repeat('a', 64), 'finished_at' => now(),
        ]);

        $run = (new BackupEngine)->run(bkRun());

        expect($run->failure_reason)->toBe('DISK_LOW')
            ->and(bkEmpty($this->root.'/backups'))->toBeTrue();
    });

    it('fails with LOCK_TIMEOUT while another worker holds ops.lock', function () {
        bkKey();
        $held = fopen($this->root.'/locks/ops.lock', 'c');
        expect(flock($held, LOCK_EX | LOCK_NB))->toBeTrue();
        config(['backup.lock_wait_seconds' => 0]);

        $run = (new BackupEngine)->run(bkRun());
        flock($held, LOCK_UN);
        fclose($held);

        expect($run->status)->toBe('FAILED')
            ->and($run->failure_reason)->toBe('LOCK_TIMEOUT')
            ->and(bkEmpty($this->root.'/backups'))->toBeTrue()
            ->and(OpsEvent::query()->where('backup_run_id', $run->id)->pluck('kind')->all())->toContain('lock.waiting', 'backup.failed');
    });

    it('does not run a run that is already finished', function () {
        $run = bkRun();
        $run->forceFill(['status' => 'FAILED', 'failure_reason' => 'NO_KEY'])->save();

        expect(fn () => (new BackupEngine)->run($run))->toThrow(LogicException::class);
    });
});

describe('a full run', function () {
    beforeEach(function () {
        $this->root = bkSandbox();
        // Real commits: pg_dump reads from its own session. The test transaction is dropped and the
        // default connection moves to the concurrency database, which is migrated fresh.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Race::freshDatabase();
        config(['database.connections.ops.database' => Race::database()]);
        DB::purge('ops');
        ReferenceData::install();

        $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik']);
        $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
        $this->secretName = 'Pulpen Rahasia Uji 7741';
        Product::factory()->create(['name' => $this->secretName]);
        Product::factory()->create(['name' => 'Buku tulis uji']);
        DB::table('document_sequences')->insert([
            ['outlet_id' => $this->outlet->id, 'doc_type' => 'SALE', 'business_date' => '2026-12-04', 'last_no' => 12],
            ['outlet_id' => $this->outlet->id, 'doc_type' => 'SALE', 'business_date' => '2026-12-05', 'last_no' => 7],
            ['outlet_id' => $this->outlet->id, 'doc_type' => 'RT', 'business_date' => '2026-12-03', 'last_no' => 2],
        ]);
        DB::select("SELECT nextval('product_code_seq')");
        DB::select("SELECT nextval('product_code_seq')");
        // The identity row (docs/09 §4) may already be there (the harness inserts it); the package carries its instance id.
        if (! DB::table('system_identity')->exists()) {
            DB::table('system_identity')->insert(['instance_id' => (string) Str::uuid(), 'environment' => 'disposable']);
        }
        $this->instance = (string) DB::table('system_identity')->value('instance_id');

        mkdir($this->root.'/files/products/ab', 0700, true);
        file_put_contents($this->root.'/files/products/ab/photo-1.webp', 'RIFF-synthetic-photo-bytes');
        file_put_contents($this->root.'/files/.hidden-note', 'dotfile: never packaged');
        file_put_contents($this->root.'/files/has space.txt', 'not an allowed name');
        mkdir($this->root.'/files/.prev-20261204', 0700);
        file_put_contents($this->root.'/files/.prev-20261204/old.webp', 'previous generation: never packaged');
        mkdir($this->root.'/files/.restore-1', 0700);
        file_put_contents($this->root.'/files/.restore-1/new.webp', 'half restored: never packaged');
        $this->ledger = "{\"type\":\"SALE\",\"outlet\":\"LTS1\",\"business_date\":\"2026-12-05\",\"number\":7}\n";
        file_put_contents($this->root.'/ledger/issuance.log', $this->ledger);

        $this->key = bkKey($this->owner->id);
    });

    it('writes an encrypted, verified package that opens with the owner code', function () {
        $run = (new BackupEngine)->run(bkRun('manual'));

        expect($run->status)->toBe('VERIFIED')->and($run->failure_reason)->toBeNull();
        $path = $this->root.'/backups/'.$run->file_name;
        $instance8 = substr(str_replace('-', '', $this->instance), 0, 8);
        expect($run->file_name)->toMatch('/^kasir-latansa_'.$instance8.'_\d{8}-\d{6}_manual\.klb$/')
            ->and(is_file($path))->toBeTrue()
            ->and(fileperms($path) & 0777)->toBe(0600)
            ->and($run->size)->toBe(filesize($path))
            ->and($run->sha256)->toBe(hash_file('sha256', $path))
            ->and($run->key_id)->toBe($this->key['id'])
            ->and(bkEmpty($this->root.'/backups/.tmp'))->toBeTrue();

        // The plain header carries what recovery needs without the database: the key id and KDF parameters.
        $header = Package::header($path);
        expect($header['instance_id'])->toBe($this->instance)
            ->and($header['key_id'])->toBe($this->key['id'])
            ->and($header['kind'])->toBe('manual')
            ->and($header['app_version'])->toBe('test')
            ->and(base64_decode($header['kdf_salt']))->toBe($this->key['params']['salt'])
            ->and($header['kdf_opslimit'])->toBe($this->key['params']['opslimit'])
            ->and($header['kdf_memlimit'])->toBe($this->key['params']['memlimit'])
            ->and($header['schema_version'])->toBe(DB::table('migrations')->orderByDesc('id')->value('migration'))
            ->and($header['pg_version'])->toMatch('/^18\./');

        // Re-derived from the code and the header parameters alone, as in disaster recovery.
        $pair = BackupKey::keyPair($this->key['code'], ['salt' => base64_decode($header['kdf_salt']), 'opslimit' => $header['kdf_opslimit'], 'memlimit' => $header['kdf_memlimit']]);
        $manifest = Package::verify($path, $pair);
        expect(array_keys($manifest['members']))->toBe([Package::DB_DUMP, 'files/products/ab/photo-1.webp', Package::LEDGER])
            ->and($manifest['members']['files/products/ab/photo-1.webp']['size'])->toBe(strlen('RIFF-synthetic-photo-bytes'));

        $info = $manifest['info'];
        expect($info['counts'])->toBe([
            'products' => DB::table('products')->count(),
            'sales' => 0,
            'stock_documents' => 0,
            'users' => DB::table('users')->count(),
        ])->and($info['counts']['products'])->toBe(2)
            ->and($info['numbering'])->toBe([
                ['outlet' => 'LTS1', 'doc_type' => 'RT', 'business_date' => '2026-12-03', 'last_no' => 2],
                ['outlet' => 'LTS1', 'doc_type' => 'SALE', 'business_date' => '2026-12-05', 'last_no' => 7],
            ])
            ->and($info['product_code_seq'])->toBe(2)
            ->and($info['files'])->toBe(['count' => 1, 'bytes' => strlen('RIFF-synthetic-photo-bytes')])
            ->and($info['skipped_files'])->toBe(0)
            ->and($info['ledger'])->toBe('included')
            ->and($info['schema_version'])->toBe($header['schema_version'])
            ->and($run->info)->toEqual($info); // jsonb does not keep key order

        // The plain dump inside is a real, readable pg_dump archive of the application database.
        $extracted = $this->root.'/extracted';
        Package::extract($path, $pair, $extracted);
        expect(file_get_contents($extracted.'/ledger/issuance.log'))->toBe($this->ledger);
        $list = Pg::run([Pg::binary('pg_restore'), '--list', $extracted.'/db.dump']);
        expect($list->isSuccessful())->toBeTrue()
            ->and($list->getOutput())->toContain('TABLE DATA public products')
            ->and($list->getOutput())->toContain('TABLE DATA public system_identity')
            ->and($list->getOutput())->not->toContain('TABLE DATA public sessions');

        // Nothing readable in the encrypted body: not a product name, not a ledger line, not the photo, not a
        // table name. The plain header (docs/09 §6.1) is skipped: it names the last migration, which may
        // contain a table name. It must hold no business data either.
        $bytes = (string) file_get_contents($path);
        $headerLength = unpack('N', substr($bytes, 4, 4))[1];
        $plainHeader = substr($bytes, 8, $headerLength);
        $body = substr($bytes, 8 + $headerLength);
        expect(json_decode($plainHeader, true))->toBe($header)
            ->and(strlen($body))->toBeGreaterThan(0);
        // The header holds only the documented fields, so no business data can be added to it unnoticed.
        $headerKeys = array_keys($header);
        sort($headerKeys);
        $allowed = [...Package::HEADER_FIELDS, 'format', 'app', 'sealed_key', 'stream_header'];
        sort($allowed);
        expect($headerKeys)->toBe($allowed);
        foreach ([$this->secretName, 'issuance', 'RIFF-synthetic', 'products', 'PGDMP'] as $plain) {
            expect(str_contains($body, $plain))->toBeFalse("plaintext '{$plain}' found in the package body");
        }
        foreach ([$this->secretName, 'RIFF-synthetic', 'PGDMP'] as $plain) {
            expect(str_contains($plainHeader, $plain))->toBeFalse("plaintext '{$plain}' found in the package header");
        }
        expect(OpsEvent::query()->where('backup_run_id', $run->id)->pluck('kind')->all())->toBe(['backup.started', 'backup.verified']);
    });

    it('is readable only by the owner code, never by the stored public key', function () {
        $run = (new BackupEngine)->run(bkRun());
        $path = $this->root.'/backups/'.$run->file_name;
        $other = BackupKey::keyPair(BackupKey::generateCode(), BackupKey::newParameters());

        expect(fn () => Package::verify($path, $other))->toThrow(PackageException::class);
    });

    it('omits a missing register and records it', function () {
        unlink($this->root.'/ledger/issuance.log');

        $run = (new BackupEngine)->run(bkRun('pre-migration'));

        expect($run->status)->toBe('VERIFIED')
            ->and($run->info['ledger'])->toBe('missing');
        $pair = $this->key['pair'];
        expect(array_keys(Package::verify($this->root.'/backups/'.$run->file_name, $pair)['members']))->toBe([Package::DB_DUMP, 'files/products/ab/photo-1.webp']);
    });

    it('leaves no package and no temporary file when the dump fails', function () {
        config(['backup.pg_bin' => $this->root.'/no-such-bin']);

        $run = (new BackupEngine)->run(bkRun());

        expect($run->status)->toBe('FAILED')
            ->and($run->failure_reason)->toBe('DUMP_FAILED')
            ->and($run->file_name)->toBeNull()
            ->and(glob($this->root.'/backups/*.klb'))->toBe([])
            ->and(bkEmpty($this->root.'/backups/.tmp'))->toBeTrue()
            ->and($run->failure_detail)->not->toContain(config('database.connections.ops.password') ?: "\0");
    });

    it('runs through the worker: queued, claimed, verified and the heartbeat recorded', function () {
        config(['backup.daily_at' => '24:00']); // next midnight: no daily backup is due during this test
        $queued = bkRun('manual');

        $this->artisan('kasir:ops', ['--once' => true])->assertSuccessful();

        $queued->refresh();
        $status = DB::table('ops_status')->first();
        expect($queued->status)->toBe('VERIFIED')
            ->and(is_file($this->root.'/backups/'.$queued->file_name))->toBeTrue()
            ->and($status->id)->toBe(1)
            ->and($status->backups_total_bytes)->toBeGreaterThan(0)
            ->and($status->last_heartbeat_at)->not->toBeNull();
    });
});
