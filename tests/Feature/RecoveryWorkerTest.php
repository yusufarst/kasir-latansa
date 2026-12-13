<?php

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\OpsEvent;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\RecoveryRequest;
use App\Models\Unit;
use App\Support\Backup\BackupEngine;
use App\Support\Backup\BackupFailure;
use App\Support\Backup\BackupKey;
use App\Support\Backup\BackupQueue;
use App\Support\Backup\OpsLock;
use App\Support\Backup\OpsWorker;
use App\Support\Backup\Package;
use App\Support\Backup\PackageWriter;
use App\Support\Backup\Recovery\FileSwap;
use App\Support\Backup\Recovery\RecoveryControl;
use App\Support\Backup\Recovery\RecoveryFaults;
use App\Support\Backup\Recovery\SimulatedCrash;
use App\Support\Catalog\ReferenceData;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
use App\Support\NumberingFence;
use App\Support\Stock\Receiving;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RecoveryWorld;

/*
 * FT-RECOVERY-01, FT-RECOVERY-02 and FT-RECOVERY-03 (docs/09 §12) against real PostgreSQL 18: the web app
 * and the ops worker of the test share one process, as two containers would share a cluster. The live
 * database of each test is a clone named kasir_w4_<hex>; a recovery makes `<live>_r_<stamp>` and keeps the
 * old data as `<live>_prev_<stamp>`. Everything is dropped with the test.
 */

afterAll(fn () => RecoveryWorld::destroyShared());

beforeEach(function () {
    $this->world = RecoveryWorld::shared();
    $this->live = $this->world->liveDatabase();
    $this->root = $this->world->configure($this->live);
    config(['backup.recovery.request_ttl_minutes' => 30]);

    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik']);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Sari Kasir']);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->pulpen = Product::factory()->create(['code' => 'P000003', 'name' => 'Pulpen gel', 'price' => 4500, 'unit_id' => $pcs]);
    $this->kertas = Product::factory()->create(['code' => 'P000001', 'name' => 'HVS A4', 'price' => 52000, 'unit_id' => $pcs]);
    DB::transaction(fn () => Receiving::post($this->owner, $this->outlet, [
        ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 10_000, 'unit_cost' => 2000],
        ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 5_000, 'unit_cost' => 2600],
        ['product_id' => $this->kertas->id, 'entered_qty_milli' => 3_000, 'unit_cost' => 3333],
    ]));
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');

    mkdir($this->root.'/files/products/ab', 0700, true);
    file_put_contents($this->root.'/files/products/ab/photo-1.webp', 'RIFF-synthetic-photo-bytes');

    $this->code = BackupKey::generateCode();
    $params = BackupKey::newParameters();
    $public = BackupKey::publicKey(BackupKey::keyPair($this->code, $params));
    BackupEncryptionKey::query()->create([
        'key_id' => BackupKey::keyId($public), 'public_key' => $public, 'salt' => $params['salt'],
        'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'], 'active' => true, 'created_by' => $this->owner->id,
    ]);

    $this->worker = new OpsWorker;
    $this->worker->processRecoveryRequests(); // publishes the seal key the web app seals to
    $this->sales = 0;
});

afterEach(function () {
    RecoveryFaults::disarm();
    Carbon::setTestNow();
    $this->world->release($this->live, $this->root);
});

/** One checkout through the real HTTP route, with the shift opened on first use. */
function w4Sale(int $price = 4500): void
{
    $t = test();
    if (DB::table('shifts')->where('user_id', $t->kasir->id)->whereIn('status', ['OPEN', 'COUNTED'])->doesntExist()) {
        $t->actingAs($t->kasir)->post('/shifts', ['opening_float' => 100000, 'client_uuid' => (string) Str::uuid()])->assertRedirect('/pos');
    }
    $t->actingAs($t->kasir)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => [['product_id' => $t->pulpen->id, 'qty_milli' => 1000, 'expected_price' => $price]],
        'payments' => [['payment_method_id' => $t->cash, 'tendered' => 10000]],
    ])->assertSuccessful();
    $t->sales++;
}

/** A verified package made by the real engine, as the Owner would have in the history. */
function w4Backup(): BackupRun
{
    $t = test();
    usleep(1_100_000); // the package time has one-second resolution: what came before it is a whole second earlier
    $run = (new BackupEngine)->run(BackupQueue::push('manual', $t->owner->id, 'ops'));
    expect($run->status)->toBe('VERIFIED', (string) $run->failure_detail);
    usleep(1_100_000); // and what follows it is a whole second later

    return $run;
}

/** What must be the same after a recovery: counts and totals of the ledger, costing and money. */
function w4Fingerprint(string $database): array
{
    $world = test()->world;
    $one = fn (string $sql) => (int) $world->scalar($database, $sql);

    return [
        'products' => $one('SELECT count(*) FROM products'),
        'sales' => $one('SELECT count(*) FROM sales'),
        'sales_total' => $one('SELECT coalesce(sum(grand_total), 0) FROM sales'),
        'movements' => $one('SELECT count(*) FROM stock_movements'),
        'stock_qty' => $one('SELECT coalesce(sum(qty_milli), 0) FROM stock_balances'),
        'stock_value' => $one('SELECT coalesce(sum(value), 0) FROM stock_balances'),
        'cost_of_sales' => $one('SELECT coalesce(sum(cost_amount), 0) FROM sale_lines'),
        'payments' => $one('SELECT coalesce(sum(amount), 0) FROM sale_payments'),
        'users' => $one('SELECT count(*) FROM users'),
    ];
}

/** The Owner starts a recovery of a package on the server (RCV-START) and the worker validates it. */
function w4Start(string $mode, BackupRun|string $source, ?string $code = null): RecoveryRequest
{
    $t = test();
    $response = $t->actingAs($t->owner)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/recovery', [
        'client_uuid' => (string) Str::uuid(),
        'mode' => $mode,
        'source_type' => 'backup',
        'source' => $source instanceof BackupRun ? $source->uuid : $source,
        'code' => $code ?? $t->code,
    ]);
    $response->assertSessionHasNoErrors();
    $request = RecoveryRequest::query()->safe()->orderByDesc('id')->firstOrFail();
    $response->assertRedirect('/admin/recovery/'.$request->uuid);
    $t->worker->processRecoveryRequests();

    return w4Fresh($request);
}

function w4Fresh(RecoveryRequest $request): RecoveryRequest
{
    DB::purge('pgsql');

    return RecoveryRequest::query()->safe()->where('uuid', $request->uuid)->firstOrFail();
}

/** The Owner confirms (RCV-CONFIRM or RCV-DRILL) and the worker runs the request. */
function w4Confirm(RecoveryRequest $request, ?string $phrase = 'PULIHKAN'): RecoveryRequest
{
    $t = test();
    $t->actingAs($t->owner)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/admin/recovery/'.$request->uuid.'/confirm', ['client_uuid' => (string) Str::uuid(), 'phrase' => $phrase])
        ->assertSessionHasNoErrors();
    $t->worker->processRecoveryRequests();

    return w4Fresh($request);
}

function w4Databases(): array
{
    return test()->world->databasesOf(test()->live);
}

describe('FT-RECOVERY-01 a drill', function () {
    it('restores into a temporary database, checks it and removes it, leaving the live data untouched', function () {
        w4Sale();
        $run = w4Backup();
        w4Sale(); // after the backup: a drill must not lose it
        $before = w4Fingerprint($this->live);
        $files = scandir($this->root.'/files');

        $request = w4Start('drill', $run);
        expect($request->status)->toBe('VALIDATED')
            ->and($request->summary['counts']['sales'])->toBe(1)
            ->and($request->summary['lost']['sales'])->toBe(1)
            ->and($request->sealed_key)->toBeNull(); // hidden from the model; the column is checked below
        expect($this->world->scalar($this->live, 'SELECT sealed_key IS NOT NULL FROM recovery_requests'))->toBeTrue();

        $request = w4Confirm($request, null);

        expect($request->status)->toBe('COMPLETED')
            ->and($this->world->scalar($this->live, 'SELECT sealed_key IS NULL FROM recovery_requests'))->toBeTrue()
            ->and(collect($request->result['checks'])->every(fn ($c) => $c['ok']))->toBeTrue()
            ->and(w4Fingerprint($this->live))->toBe($before)
            ->and(w4Databases())->toBe([$this->live])
            ->and(scandir($this->root.'/files'))->toBe($files)
            ->and(RecoveryControl::maintenance())->toBeNull()
            ->and(auditEvents('recovery.drill_passed'))->toHaveCount(1)
            ->and(OpsEvent::query()->where('kind', 'recovery.drill_passed')->exists())->toBeTrue();
    });
});

describe('FT-RECOVERY-01 a recovery', function () {
    it('replaces the data with the package, keeps the previous database and never reissues a number', function () {
        w4Sale();
        $run = w4Backup();
        $atBackup = w4Fingerprint($this->live);
        $instance = $this->world->scalar($this->live, 'SELECT instance_id FROM system_identity');
        w4Sale(); // SALE-…-0002 exists on paper and in the register, but not in the package
        $afterBackup = w4Fingerprint($this->live);
        expect($afterBackup['sales'])->toBe(2);

        $request = w4Start('restore', $run);
        expect($request->status)->toBe('VALIDATED');

        // The wrong phrase changes nothing; the right one hands the request to the worker.
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post('/admin/recovery/'.$request->uuid.'/confirm', ['client_uuid' => (string) Str::uuid(), 'phrase' => 'pulihkan'])
            ->assertSessionHasErrors('phrase');
        expect(w4Fresh($request)->status)->toBe('VALIDATED');

        $request = w4Confirm($request);
        expect([$request->status, $request->failure_reason, $request->failure_detail])->toBe(['COMPLETED', null, null]);
        $databases = w4Databases();
        $previous = collect($databases)->first(fn ($d) => str_contains($d, '_prev_'));

        expect($request->status)->toBe('COMPLETED')
            ->and($databases)->toHaveCount(2)
            ->and($previous)->not->toBeNull()
            ->and(w4Fingerprint($this->live))->toBe($atBackup)       // inventory, cost and money as at the backup
            ->and(w4Fingerprint($previous))->toBe($afterBackup)       // the old data is kept whole
            ->and($this->world->scalar($this->live, 'SELECT instance_id FROM system_identity'))->toBe($instance)
            ->and($this->world->scalar($this->live, 'SELECT numbering_blocked FROM system_identity'))->toBeFalse()
            ->and($request->previous_database)->toBe($previous)
            ->and(RecoveryControl::maintenance())->toBeNull()
            ->and(RecoveryControl::read()['state'])->toBe('completed')
            ->and(is_file($this->root.'/files/products/ab/photo-1.webp'))->toBeTrue()
            ->and(collect(scandir($this->root.'/files'))->contains(fn ($f) => str_starts_with($f, '.prev-')))->toBeTrue();

        // Numbers issued after the backup are never reissued: the counter is raised above the register.
        expect($this->world->scalar($this->live, "SELECT last_no FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(2);
        expect($request->result['backup_key']['changed'])->toBeFalse()
            ->and($this->world->scalar($this->live, "SELECT count(*) FROM audit_logs WHERE event = 'backup.key_kept'"))->toBe(0);
        expect($request->result['numbering']['blocked'])->toBeFalse()->and($request->result['numbering']['register'])->toBe('ok');

        // The restore guard of docs/09 §4 still holds in the new database: the identity cannot be changed.
        expect(fn () => $this->world->admin($this->live)->exec("UPDATE system_identity SET environment = 'production'"))->toThrow(PDOException::class);

        // The pre-recovery backup, the audit trail and the bookkeeping are in the database that is now live.
        expect($this->world->scalar($this->live, "SELECT count(*) FROM backup_runs WHERE kind = 'pre-recovery' AND status = 'VERIFIED'"))->toBe(1)
            ->and($this->world->scalar($this->live, "SELECT count(*) FROM audit_logs WHERE event = 'recovery.completed'"))->toBe(1)
            ->and($this->world->scalar($this->live, 'SELECT status FROM recovery_requests WHERE uuid = ?', [$request->uuid]))->toBe('COMPLETED')
            ->and($this->world->scalar($this->live, 'SELECT count(*) FROM recovery_requests WHERE sealed_key IS NOT NULL'))->toBe(0)
            ->and($this->world->scalar($previous, 'SELECT count(*) FROM recovery_requests WHERE sealed_key IS NOT NULL'))->toBe(0);

        // The next sale takes number 3, not 2.
        DB::purge('pgsql');
        w4Sale();
        expect($this->world->scalar($this->live, "SELECT last_no FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(3);

        // The bookkeeping of the previous database came along whole, and the next backup gets a free id.
        expect($request->result['carried'])->not->toHaveKey('error')
            ->and($request->result['carried']['backup_runs'])->toBe(1)
            ->and(w4Backup()->status)->toBe('VERIFIED');
    });

    it('keeps the backup key that was active before it and signs every device in again (NEW-02, NEW-03)', function () {
        $keyA = BackupEncryptionKey::query()->where('active', true)->value('key_id');
        $this->owner->forceFill(['remember_token' => 'token-sebelum-backup'])->saveQuietly();
        $run = w4Backup();

        // After the package: the Owner replaces the key and signs in on a device with "remember me".
        $codeB = BackupKey::generateCode();
        $params = BackupKey::newParameters();
        $publicB = BackupKey::publicKey(BackupKey::keyPair($codeB, $params));
        $keyB = BackupKey::keyId($publicB);
        DB::transaction(function () use ($publicB, $params) {
            BackupEncryptionKey::query()->where('active', true)->update(['active' => false]);
            BackupEncryptionKey::query()->create([
                'key_id' => BackupKey::keyId($publicB), 'public_key' => $publicB, 'salt' => $params['salt'],
                'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'], 'active' => true, 'created_by' => $this->owner->id,
            ]);
        });
        $this->owner->forceFill(['remember_token' => 'token-setelah-backup'])->saveQuietly();

        $request = w4Confirm(w4Start('restore', $run));
        expect([$request->status, $request->failure_reason])->toBe(['COMPLETED', null]);

        expect($this->world->scalar($this->live, 'SELECT key_id FROM backup_keys WHERE active'))->toBe($keyB)
            ->and((int) $this->world->scalar($this->live, 'SELECT count(*) FROM backup_keys WHERE active'))->toBe(1)
            ->and($this->world->scalar($this->live, 'SELECT active FROM backup_keys WHERE key_id = ?', [$keyA]))->toBeFalse()
            ->and($request->result['backup_key'])->toEqualCanonicalizing(['restored' => $keyA, 'active' => $keyB, 'changed' => true])
            ->and((int) $this->world->scalar($this->live, "SELECT count(*) FROM audit_logs WHERE event = 'backup.key_kept' AND data->>'active_key_id' = ? AND data->>'package_key_id' = ?", [$keyB, $keyA]))->toBe(1);

        // Neither remember-me token opens a session any more.
        DB::purge('pgsql');
        $provider = Auth::guard('web')->getProvider();
        expect($this->world->scalar($this->live, 'SELECT count(*) FROM users WHERE remember_token IS NOT NULL'))->toBe(0)
            ->and($provider->retrieveByToken($this->owner->id, 'token-sebelum-backup'))->toBeNull()
            ->and($provider->retrieveByToken($this->owner->id, 'token-setelah-backup'))->toBeNull();

        // The bookkeeping of the previous database came along, and the next backup is sealed to the key that stayed active.
        expect($request->result['carried'])->not->toHaveKey('error');
        expect(w4Backup()->key_id)->toBe($keyB);
    });

    it('restores a package made before VS15: the older schema is migrated forward and register lines without a code still count', function () {
        w4Sale();
        // The live database and register as a release before VS15 had them: no number_floors or product_imports,
        // no restore generation, the VS15 migration not run, and register lines without the printed code.
        $vs15 = '2026_12_10_000100_create_vs15_integrity_tables';
        $admin = $this->world->admin($this->live);
        $admin->exec('DROP TABLE number_floors, product_imports');
        $admin->exec('ALTER TABLE system_identity DROP COLUMN generation');
        $admin->exec("DELETE FROM migrations WHERE migration = '{$vs15}'");
        $admin = null;
        $register = IssuanceRegister::path();
        file_put_contents($register, preg_replace('/,"c":"[A-Z0-9]+"/', '', (string) file_get_contents($register)));
        expect((string) file_get_contents($register))->not->toContain('"c":');
        DB::purge('pgsql');
        $run = w4Backup();
        expect(Package::header(config('backup.backups_path').'/'.$run->file_name)['schema_version'])->not->toBe($vs15);
        $atBackup = w4Fingerprint($this->live);

        // This release again: the live database migrated forward, then a sale the package does not hold.
        DB::purge('pgsql');
        expect($this->world->migrate($this->live))->toBe(0);
        $liveGeneration = $this->world->scalar($this->live, 'SELECT generation FROM system_identity');
        w4Sale();

        $request = w4Confirm(w4Start('restore', $run));
        expect([$request->status, $request->failure_reason, $request->failure_detail])->toBe(['COMPLETED', null, null]);

        // The restored database has this release's schema, its own generation, the data of the package and a
        // floor above the number printed after the backup (from the register, by outlet id for the old lines).
        expect($this->world->scalar($this->live, 'SELECT count(*) FROM migrations WHERE migration = ?', [$vs15]))->toBe(1)
            ->and($this->world->scalar($this->live, "SELECT to_regclass('public.number_floors') IS NOT NULL AND to_regclass('public.product_imports') IS NOT NULL"))->toBeTrue()
            ->and($this->world->scalar($this->live, 'SELECT generation FROM system_identity'))->not->toBeNull()->not->toBe($liveGeneration)
            ->and(w4Fingerprint($this->live))->toBe($atBackup)
            ->and($this->world->scalar($this->live, 'SELECT numbering_blocked FROM system_identity'))->toBeFalse()
            ->and($this->world->scalar($this->live, "SELECT last_no FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(2)
            ->and($this->world->scalar($this->live, "SELECT max(last_no) FROM number_floors WHERE doc_type = 'SALE' AND outlet_code = 'LTS1'"))->toBe(2);

        DB::purge('pgsql');
        w4Sale();
        expect($this->world->scalar($this->live, "SELECT last_no FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(3);
    });
});

/** A package the engine did not make, in the backups folder and the history: the header and the dump are the test's. */
function w4Craft(array $header = [], ?string $dump = null): BackupRun
{
    $t = test();
    $key = BackupEncryptionKey::query()->where('active', true)->firstOrFail();
    $instance = (string) $t->world->scalar($t->live, 'SELECT instance_id FROM system_identity');
    $name = 'kasir-latansa_'.substr(str_replace('-', '', $instance), 0, 8).'_'.gmdate('Ymd-His').'_manual.klb';
    $path = config('backup.backups_path').'/'.$name;
    $writer = new PackageWriter($path, $header + [
        'instance_id' => $instance,
        'key_id' => $key->key_id,
        'kdf_salt' => base64_encode($key->salt),
        'kdf_opslimit' => (int) $key->opslimit,
        'kdf_memlimit' => (int) $key->memlimit,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'kind' => 'manual',
        'app_version' => 'test',
        'schema_version' => (string) DB::table('migrations')->orderByDesc('id')->value('migration'),
        'pg_version' => '18.0',
    ], $key->public_key);
    $writer->addString(Package::DB_DUMP, $dump ?? random_bytes(4096));
    $writer->finish(['counts' => ['products' => 0, 'sales' => 0, 'stock_documents' => 0, 'users' => 0], 'numbering' => []]);

    return BackupRun::query()->create([
        'uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'VERIFIED', 'file_name' => $name, 'size' => filesize($path),
        'sha256' => hash_file('sha256', $path), 'key_id' => $key->key_id, 'finished_at' => now(),
    ])->refresh();
}

/** The live data, the databases and the files folder as they were, the maintenance switch off, and why it failed. */
function w4ExpectUntouched(RecoveryRequest $request, string $reason, array $fingerprint, array $files): void
{
    $t = test();
    $request = w4Fresh($request);
    expect($request->status)->toBe('FAILED')
        ->and($request->failure_reason)->toBe($reason)
        ->and(w4Fingerprint($t->live))->toBe($fingerprint)
        ->and(w4Databases())->toBe([$t->live])
        ->and(scandir($t->root.'/files'))->toBe($files)
        ->and(RecoveryControl::maintenance())->toBeNull()
        ->and($t->world->scalar($t->live, 'SELECT count(*) FROM recovery_requests WHERE sealed_key IS NOT NULL'))->toBe(0)
        ->and($t->world->scalar($t->live, "SELECT count(*) FROM audit_logs WHERE event = 'recovery.failed'"))->toBe(1)
        ->and(OpsEvent::query()->where('kind', 'recovery.failed')->exists())->toBeTrue();
}

describe('FT-RECOVERY-02 a failure leaves the live data and files as they were', function () {
    beforeEach(function () {
        w4Sale();
        $this->run = w4Backup();
        $this->before = w4Fingerprint($this->live);
        $this->files = scandir($this->root.'/files');
    });

    it('stops with LOCK_TIMEOUT while another process holds ops.lock', function () {
        $request = w4Start('restore', $this->run);
        $held = fopen($this->root.'/locks/ops.lock', 'c');
        expect(flock($held, LOCK_EX | LOCK_NB))->toBeTrue();
        config(['backup.lock_wait_seconds' => 0]);

        w4Confirm($request);
        flock($held, LOCK_UN);
        fclose($held);

        w4ExpectUntouched($request, 'LOCK_TIMEOUT', $this->before, $this->files);
    });

    it('stops with PRE_BACKUP_FAILED when the backup before the recovery cannot be made', function () {
        $request = w4Start('restore', $this->run);
        config(['backup.min_free_bytes' => PHP_INT_MAX]);

        w4Confirm($request);

        w4ExpectUntouched($request, 'PRE_BACKUP_FAILED', $this->before, $this->files);
        expect($this->world->scalar($this->live, "SELECT count(*) FROM backup_runs WHERE kind = 'pre-recovery' AND status = 'FAILED'"))->toBe(1);
    });

    it('stops with PACKAGE_INVALID when the package was damaged after it was checked', function () {
        $request = w4Start('restore', $this->run);
        $path = config('backup.backups_path').'/'.$this->run->file_name;
        $handle = fopen($path, 'r+b');
        fseek($handle, intdiv(filesize($path), 2));
        $byte = fread($handle, 1);
        fseek($handle, intdiv(filesize($path), 2));
        fwrite($handle, chr(ord($byte) ^ 0xFF));
        fclose($handle);

        w4Confirm($request);

        w4ExpectUntouched($request, 'PACKAGE_INVALID', $this->before, $this->files);
    });

    it('stops with RESTORE_FAILED when the dump inside is not a dump, and drops the temporary database', function () {
        $crafted = w4Craft(dump: 'this is not a pg_dump archive');
        $request = w4Start('restore', $crafted);
        expect($request->status)->toBe('VALIDATED'); // the package itself is intact: only restoring it fails

        w4Confirm($request);

        w4ExpectUntouched($request, 'RESTORE_FAILED', $this->before, $this->files);
    });

    it('stops with VALIDATION_FAILED when the restored data fails kasir:integrity', function () {
        // A package of data whose stock balance no longer matches the stock ledger.
        $this->world->admin($this->live)->exec('UPDATE stock_balances SET qty_milli = qty_milli + 1000 WHERE product_id = '.$this->pulpen->id);
        $broken = w4Backup();
        $before = w4Fingerprint($this->live);
        $request = w4Start('restore', $broken);

        w4Confirm($request);

        w4ExpectUntouched($request, 'VALIDATION_FAILED', $before, $this->files);
    });

    it('stops with SWITCH_FAILED when a session on the live database cannot be ended, and leaves it answering', function () {
        $request = w4Start('restore', $this->run);
        // A superuser session cannot be ended by the recovery role: the live database cannot be renamed.
        $held = $this->world->admin($this->live);
        $held->query('SELECT 1');

        w4Confirm($request);
        $held = null;

        w4ExpectUntouched($request, 'SWITCH_FAILED', $this->before, $this->files);
        expect($this->world->scalar($this->live, "SELECT count(*) FROM audit_logs WHERE event = 'recovery.failed'"))->toBe(1);
    });
});

describe('FT-BACKUP-03 packages the recovery refuses', function () {
    beforeEach(function () {
        w4Sale();
        $this->before = w4Fingerprint($this->live);
    });

    it('refuses a package of a newer schema', function () {
        $request = w4Start('restore', w4Craft(['schema_version' => '2099_01_01_000000_from_the_future']));

        expect($request->status)->toBe('FAILED')->and($request->failure_reason)->toBe('SCHEMA_NEWER')
            ->and(w4Fingerprint($this->live))->toBe($this->before)->and(w4Databases())->toBe([$this->live]);
    });

    it('refuses a package of another instance while this one has sales', function () {
        $request = w4Start('restore', w4Craft(['instance_id' => (string) Str::uuid()]));

        expect($request->status)->toBe('FAILED')->and($request->failure_reason)->toBe('INSTANCE_MISMATCH')
            ->and(w4Fingerprint($this->live))->toBe($this->before);
    });

    it('refuses a package that is cut short', function () {
        $run = w4Craft(dump: random_bytes(200_000));
        $path = config('backup.backups_path').'/'.$run->file_name;
        $size = intdiv(filesize($path), 2);
        $handle = fopen($path, 'r+b');
        ftruncate($handle, $size);
        fclose($handle);
        $run->forceFill(['size' => $size])->save();

        $request = w4Start('restore', $run);

        expect($request->status)->toBe('FAILED')->and($request->failure_reason)->toBe('PACKAGE_INVALID')
            ->and(w4Fingerprint($this->live))->toBe($this->before);
    });

    it('refuses a code that does not belong to the package at once, and keeps no trace of it', function () {
        $run = w4Craft();
        $other = BackupKey::generateCode();

        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/recovery', [
            'client_uuid' => (string) Str::uuid(), 'mode' => 'drill', 'source_type' => 'backup', 'source' => $run->uuid, 'code' => $other,
        ])->assertSessionHasErrors(['code' => 'Kode pemulihan tidak cocok dengan kunci backup.'])
            ->assertSessionMissing('_old_input.code');

        expect(RecoveryRequest::query()->count())->toBe(0)
            ->and(session()->getOldInput())->not->toHaveKey('code');
    });

    it('refuses a package whose header is not this app\'s', function () {
        $run = w4Craft(['app' => 'another-app']);

        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/recovery', [
            'client_uuid' => (string) Str::uuid(), 'mode' => 'drill', 'source_type' => 'backup', 'source' => $run->uuid, 'code' => $this->code,
        ])->assertSessionHasErrors('form');

        expect(RecoveryRequest::query()->count())->toBe(0);
    });
});

describe('FT-BACKUP-03 a package this installation did not sign (KASIR-NEW-08)', function () {
    it('shows the origin, and runs a package another key signed only once the Owner confirms where it comes from', function () {
        w4Sale();
        $run = w4Backup();
        $drill = w4Start('drill', $run);
        expect($drill->summary['package']['origin'])->toBe('signed');
        expect(w4Confirm($drill, null)->status)->toBe('COMPLETED');

        // The same package read by an installation with another APP_KEY: the signature does not match.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        $request = w4Start('drill', $run);
        expect($request->status)->toBe('VALIDATED')->and($request->summary['package']['origin'])->toBe('invalid');

        $confirm = fn (array $extra) => $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post('/admin/recovery/'.$request->uuid.'/confirm', ['client_uuid' => (string) Str::uuid()] + $extra);
        $confirm([])->assertSessionHasErrors('accept_origin');
        $confirm(['accept_origin' => false])->assertSessionHasErrors('accept_origin');
        expect(w4Fresh($request)->status)->toBe('VALIDATED');

        $confirm(['accept_origin' => true])->assertSessionHasNoErrors();
        $this->worker->processRecoveryRequests();
        $request = w4Fresh($request);
        expect($request->status)->toBe('COMPLETED')->and($request->summary['origin_accepted_by'])->toBe($this->owner->id);
        $audit = json_decode((string) $this->world->scalar($this->live, "SELECT data FROM audit_logs WHERE event = 'recovery.confirmed' AND subject_label = '{$request->uuid}'"), true);
        expect($audit)->toMatchArray(['origin' => 'invalid', 'origin_accepted' => true]);
    });

    it('stops with ORIGIN_UNCONFIRMED when the worker finds an unsigned package nobody vouched for', function () {
        w4Sale();
        $before = w4Fingerprint($this->live);
        $files = scandir($this->root.'/files');
        config(['app.key' => null, 'app.previous_keys' => []]);
        $run = w4Craft();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $request = w4Start('restore', $run);
        expect($request->summary['package']['origin'])->toBe('unsigned');
        // A confirmation recorded without the origin, as a request confirmed before this check existed would be.
        DB::table('recovery_requests')->where('id', $request->id)->update(['status' => 'CONFIRMED', 'confirmed_by' => $this->owner->id, 'confirmed_at' => now()]);
        $this->worker->processRecoveryRequests();

        w4ExpectUntouched($request, 'ORIGIN_UNCONFIRMED', $before, $files);
    });
});

describe('FT-RECOVERY-01 numbering after a recovery', function () {
    it('blocks the numbering when the register is missing, until the floors are set from paper and unblocked', function () {
        w4Sale();
        $run = w4Backup();
        w4Sale(); // number 2 exists on paper, and the register is then lost
        unlink($this->root.'/ledger/issuance.log');

        $request = w4Confirm(w4Start('restore', $run));
        $date = $this->world->scalar($this->live, "SELECT business_date::text FROM document_sequences WHERE doc_type = 'SALE'");

        expect($request->status)->toBe('COMPLETED')
            ->and($request->result['numbering'])->toMatchArray(['blocked' => true, 'register' => 'missing'])
            ->and($this->world->scalar($this->live, 'SELECT numbering_blocked FROM system_identity'))->toBeTrue()
            ->and(RecoveryControl::read()['numbering_blocked'])->toBeTrue();

        // Nothing is issued while it is blocked: the checkout is refused, and nothing is written.
        $sales = $this->world->scalar($this->live, 'SELECT count(*) FROM sales');
        $this->actingAs($this->kasir)->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->pulpen->id, 'qty_milli' => 1000, 'expected_price' => 4500]],
            'payments' => [['payment_method_id' => $this->cash, 'tendered' => 10000]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'NUMBERING_BLOCKED');
        expect($this->world->scalar($this->live, 'SELECT count(*) FROM sales'))->toBe($sales);

        // The operator sets the floors from the last receipt on paper (number 2), then unblocks.
        DB::purge('pgsql');
        expect(Artisan::call('kasir:numbering-floor', ['target' => 'LTS1', 'type' => 'SALE', 'date' => $date, 'last_no' => '2']))->toBe(0);
        expect(Artisan::call('kasir:numbering-floor', ['target' => 'product-code']))->toBe(0);
        expect(Artisan::call('kasir:numbering-floor', ['--unblock' => true]))->toBe(0);

        expect($this->world->scalar($this->live, 'SELECT numbering_blocked FROM system_identity'))->toBeFalse()
            ->and($this->world->scalar($this->live, "SELECT count(*) FROM audit_logs WHERE event = 'numbering.unblocked'"))->toBe(1)
            ->and(IssuanceRegister::highWaterMarks())->toHaveKey('PRODUCT_CODE');

        // The next sale takes number 3: the one on paper was never reissued.
        w4Sale();
        expect($this->world->scalar($this->live, "SELECT last_no FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(3);
    });
});

describe('FT-BACKUP-03 a package from a drive', function () {
    it('is uploaded in chunks, checked by its SHA-256, and then recovered like any other', function () {
        w4Sale();
        $run = w4Backup();
        $file = config('backup.backups_path').'/'.$run->file_name;
        config(['backup.upload.chunk_bytes' => 65_536]);
        $owner = fn () => $this->actingAs($this->owner);

        $start = $owner()->postJson('/admin/backup/uploads', ['client_uuid' => $clientUuid = (string) Str::uuid(), 'name' => 'dari-drive.klb', 'size' => filesize($file)])->assertSuccessful();
        $upload = $start->json('upload');
        expect($upload['chunks_total'])->toBe((int) ceil(filesize($file) / 65_536))->and($upload['chunks_received'])->toBe(0);

        // Chunks go in order; a chunk sent twice is acknowledged, not written twice; one out of order is refused.
        $in = fopen($file, 'rb');
        for ($i = 0; $i < $upload['chunks_total']; $i++) {
            $chunk = fread($in, 65_536);
            if ($i === 1) {
                $owner()->call('PUT', "/admin/backup/uploads/{$upload['uuid']}/chunks/3", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'x')->assertStatus(422);
            }
            $owner()->call('PUT', "/admin/backup/uploads/{$upload['uuid']}/chunks/{$i}", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $chunk)->assertSuccessful();
            if ($i === 0) {
                $again = $owner()->call('PUT', "/admin/backup/uploads/{$upload['uuid']}/chunks/0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $chunk);
                expect($again->json('upload.chunks_received'))->toBe(1);
            }
        }
        fclose($in);

        // A wrong SHA-256 fails the upload and removes what was stored; the same client_uuid cannot be completed afterwards.
        $copy = $owner()->postJson('/admin/backup/uploads', ['client_uuid' => (string) Str::uuid(), 'name' => 'rusak.klb', 'size' => 10])->assertSuccessful()->json('upload');
        $owner()->call('PUT', "/admin/backup/uploads/{$copy['uuid']}/chunks/0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], str_repeat('a', 10))->assertSuccessful();
        $owner()->postJson("/admin/backup/uploads/{$copy['uuid']}/complete", ['sha256' => hash('sha256', 'something else')])->assertStatus(422)->assertJsonPath('error.code', 'PACKAGE_INVALID');
        expect(glob(config('backup.incoming_path')."/upload-{$copy['uuid']}.*"))->toBe([]);

        $done = $owner()->postJson("/admin/backup/uploads/{$upload['uuid']}/complete", ['sha256' => hash_file('sha256', $file)])->assertSuccessful()->json('upload');
        expect($done['status'])->toBe('COMPLETE')
            ->and(hash_file('sha256', config('backup.incoming_path')."/upload-{$upload['uuid']}.klb"))->toBe(hash_file('sha256', $file))
            ->and(auditEvents('backup.uploaded'))->toHaveCount(1)
            ->and($owner()->postJson('/admin/backup/uploads', ['client_uuid' => $clientUuid, 'name' => 'dari-drive.klb', 'size' => filesize($file)])->json('upload.status'))->toBe('COMPLETE');

        $response = $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/recovery', [
            'client_uuid' => (string) Str::uuid(), 'mode' => 'drill', 'source_type' => 'upload', 'source' => $upload['uuid'], 'code' => $this->code,
        ]);
        $response->assertSessionHasNoErrors();
        $this->worker->processRecoveryRequests();
        $request = w4Fresh(RecoveryRequest::query()->safe()->firstOrFail());
        expect($request->status)->toBe('VALIDATED')->and($request->summary['counts']['sales'])->toBe(1);

        $request = w4Confirm($request, null);
        expect($request->status)->toBe('COMPLETED')->and(w4Databases())->toBe([$this->live]);
    });
});

describe('FT-RECOVERY-03 one at a time', function () {
    it('refuses a backup while a recovery is active, a recovery while a backup is, and a second recovery', function () {
        w4Sale();
        $run = w4Backup();
        $post = fn (array $body) => $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/recovery', $body + [
            'client_uuid' => (string) Str::uuid(), 'mode' => 'drill', 'source_type' => 'backup', 'source' => $run->uuid, 'code' => $this->code,
        ]);

        // A backup is queued: a recovery cannot start.
        $queued = BackupQueue::push('manual', $this->owner->id);
        $post([])->assertSessionHasErrors(['form' => 'Backup atau pemulihan lain sedang berjalan. Tunggu sampai selesai.']);
        expect(RecoveryRequest::query()->count())->toBe(0);
        $queued->forceFill(['status' => 'FAILED', 'failure_reason' => 'TEST'])->save();

        // A recovery is waiting for the Owner: no backup, no second recovery.
        $request = w4Start('drill', $run);
        expect($request->status)->toBe('VALIDATED');
        $this->actingAs($this->owner)->postJson('/admin/backup', ['client_uuid' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error.code', 'BACKUP_RUNNING');
        $post([])->assertSessionHasErrors('form');
        expect(RecoveryRequest::query()->count())->toBe(1)
            ->and(DB::table('recovery_requests')->whereIn('status', RecoveryRequest::ACTIVE)->count())->toBe(1);
    });

    it('lets the shared lock block a second worker, so a backup and a recovery never overlap', function () {
        $first = OpsLock::acquire('ops', 5, 1);
        try {
            expect(fn () => OpsLock::acquire('ops', 0, 1))
                ->toThrow(BackupFailure::class);
        } finally {
            $first->release();
        }
        OpsLock::acquire('ops', 0, 1)->release(); // free again once the first is done
    });
});

/*
 * VS15 (docs/09 §9.1, §12): failures during and after the switch, failed compensation, a worker that dies at
 * every critical point, and the drain. Faults are injected with RecoveryFaults, which only the test suite can
 * arm; a SimulatedCrash leaves everything exactly as a killed worker would, and w4Restart() is the next one.
 */

/** The Owner confirms and the worker runs, without reading the request back (the live database may be missing). */
function w4Run(RecoveryRequest $request): void
{
    $t = test();
    $t->actingAs($t->owner)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/admin/recovery/'.$request->uuid.'/confirm', ['client_uuid' => (string) Str::uuid(), 'phrase' => 'PULIHKAN'])
        ->assertSessionHasNoErrors();
    $t->worker->processRecoveryRequests();
}

/** A new worker process, as a container restart starts one: no state of the old one survives. */
function w4Restart(): array
{
    foreach (['pgsql', 'ops', 'recovery', 'recovery_target', 'recovery_fence'] as $name) {
        DB::purge($name);
    }
    test()->worker = new OpsWorker;

    return test()->worker->processRecoveryRequests();
}

/** The entries of the files root that a swap moves, and the synthetic photo's bytes. */
function w4LiveFiles(): array
{
    $root = test()->root.'/files';
    $photo = $root.'/products/ab/photo-1.webp';

    return ['entries' => FileSwap::entries($root), 'photo' => is_file($photo) ? file_get_contents($photo) : null];
}

/** The pid holding the numbering fence exclusively, read by the suite's superuser. */
function w4FencePid(): ?int
{
    $pid = test()->world->admin()->query(
        "SELECT pid FROM pg_locks WHERE locktype = 'advisory' AND mode = 'ExclusiveLock' AND granted AND ((classid::bigint << 32) | objid::bigint) = ".NumberingFence::KEY,
    )->fetchColumn();

    return $pid === false ? null : (int) $pid;
}

/** Runs $work in a child process with connections of its own; its result is written to $file. */
function w4Fork(Closure $work, string $file): int
{
    foreach (['pgsql', 'ops', 'recovery', 'recovery_target', 'recovery_fence'] as $name) {
        DB::purge($name); // no connection is shared across fork
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('fork failed');
    }
    if ($pid === 0) {
        try {
            $out = ['ok' => true, 'value' => $work()];
        } catch (Throwable $e) {
            $out = ['ok' => false, 'value' => $e::class.': '.$e->getMessage()];
        }
        file_put_contents($file, serialize($out));
        posix_kill(posix_getpid(), SIGKILL); // skips destructors and shutdown handlers: nothing of the parent is torn down
        exit(1);
    }

    return $pid;
}

describe('FT-RECOVERY-02 failures during and after the switch', function () {
    beforeEach(function () {
        w4Sale();
        $this->run = w4Backup();
        $this->before = w4Fingerprint($this->live);
        $this->files = scandir($this->root.'/files');
        $this->liveFiles = w4LiveFiles();
    });

    it('stops with NUMBERING_FAILED when the numbering fence is lost before the reconciliation', function () {
        $request = w4Start('restore', $this->run);
        $ended = null;
        RecoveryFaults::on('phase.numbering', function () use (&$ended) {
            $pid = w4FencePid();
            $ended = $pid !== null && (bool) $this->world->admin()->query("SELECT pg_terminate_backend({$pid})")->fetchColumn();
            usleep(300_000);
        });

        w4Confirm($request);

        expect($ended)->toBeTrue();
        w4ExpectUntouched($request, 'NUMBERING_FAILED', $this->before, $this->files);
        expect(w4LiveFiles())->toBe($this->liveFiles);
    });

    it('stops with VERIFY_FAILED when the live name does not hold the restore generation, and puts the previous database and files back', function () {
        $request = w4Start('restore', $this->run);
        $generation = $this->world->scalar($this->live, 'SELECT generation::text FROM system_identity');
        // Another database under the live name: its generation is not the one this recovery gave the restored copy.
        RecoveryFaults::on('phase.verify', function () {
            $this->world->admin($this->live)->exec('UPDATE system_identity SET generation = gen_random_uuid()');
        });

        w4Confirm($request);

        w4ExpectUntouched($request, 'VERIFY_FAILED', $this->before, $this->files);
        expect(w4LiveFiles())->toBe($this->liveFiles)
            ->and($this->world->scalar($this->live, 'SELECT generation::text FROM system_identity'))->toBe($generation)
            ->and(is_file(FileSwap::path()))->toBeFalse();
    });

    it('undoes the first rename when the second one fails, and lifts maintenance only once the live database is proven', function () {
        $request = w4Start('restore', $this->run);
        RecoveryFaults::arm('switch.rename_temp');

        w4Confirm($request);

        w4ExpectUntouched($request, 'SWITCH_FAILED', $this->before, $this->files);
        expect(w4LiveFiles())->toBe($this->liveFiles)->and(RecoveryControl::read()['state'])->toBe('failed');
    });

    it('keeps maintenance on and every database when the second rename and its undo both fail; the next worker finishes the undo', function () {
        $request = w4Start('restore', $this->run);
        RecoveryFaults::arm('switch.rename_temp');
        RecoveryFaults::arm('undo.rename_prev', times: PHP_INT_MAX);

        w4Run($request);

        // Nothing could be proven: the app stays locked, and nothing was dropped or deleted.
        $state = RecoveryControl::read();
        $names = (array) $state['names'];
        expect([$state['state'], $state['maintenance'], $state['undo_pending'], $state['failure']])->toBe(['attention', true, true, 'SWITCH_FAILED'])
            ->and(w4Databases())->toBe([$names['prev_db'], $names['temp_db']])
            ->and(is_dir($names['restore_dir']))->toBeTrue()
            ->and(w4LiveFiles())->toBe($this->liveFiles);
        // The previous data is the live database by oid, and it stays closed to every connection (superusers
        // included) while the state is unproven, so nothing can write to it; it is read again after the undo.
        $look = $this->world->admin()->prepare('SELECT oid::bigint AS oid, datallowconn FROM pg_database WHERE datname = ?');
        $look->execute([$names['prev_db']]);
        $prev = $look->fetch(PDO::FETCH_ASSOC);
        expect((int) $prev['oid'])->toBe((int) $names['live_oid'])->and($prev['datallowconn'])->toBeFalse();
        $this->getJson('/pemulihan')->assertJsonPath('status.state', 'attention');

        // The next iteration (here a restarted worker) proves the state and finishes the undo.
        RecoveryFaults::disarm();
        w4Restart();

        w4ExpectUntouched($request, 'SWITCH_FAILED', $this->before, $this->files);
        expect(w4LiveFiles())->toBe($this->liveFiles)->and(RecoveryControl::read()['state'])->toBe('failed');
    });

    it('puts every file back when the files swap fails half way', function () {
        $request = w4Start('restore', $this->run);
        RecoveryFaults::arm('files.move', skip: 1); // the live set has moved aside, the restored set cannot come in

        w4Confirm($request);

        w4ExpectUntouched($request, 'SWITCH_FAILED', $this->before, $this->files);
        expect(w4LiveFiles())->toBe($this->liveFiles)->and(is_file(FileSwap::path()))->toBeFalse();
    });

    it('deletes no file and keeps maintenance on when the files swap and its rollback both fail; the next worker puts them back', function () {
        $request = w4Start('restore', $this->run);
        RecoveryFaults::arm('files.move', skip: 1);
        RecoveryFaults::arm('files.undo', times: PHP_INT_MAX);

        w4Run($request);

        $state = RecoveryControl::read();
        $names = (array) $state['names'];
        expect([$state['state'], $state['maintenance'], $state['undo_pending']])->toBe(['attention', true, true])
            // The live files are whole in the previous folder, the restored ones in the restore folder: nothing was deleted.
            ->and(file_get_contents($names['prev_dir'].'/products/ab/photo-1.webp'))->toBe($this->liveFiles['photo'])
            ->and(is_dir($names['restore_dir'].'/files/products'))->toBeTrue()
            ->and(FileSwap::load()?->state())->toBe('swapping')
            // The databases were put back, and that alone does not lift maintenance.
            ->and(w4Databases())->toBe([$this->live, $names['temp_db']])
            ->and(RecoveryControl::maintenance())->not->toBeNull();

        RecoveryFaults::disarm();
        w4Restart();

        w4ExpectUntouched($request, 'SWITCH_FAILED', $this->before, $this->files);
        expect(w4LiveFiles())->toBe($this->liveFiles)->and(is_file(FileSwap::path()))->toBeFalse();
    });
});

describe('FT-RECOVERY-02 a worker that dies at any point of a recovery', function () {
    beforeEach(function () {
        w4Sale();
        $this->run = w4Backup();
        $this->atBackup = w4Fingerprint($this->live);
        w4Sale(); // the live data differs from the package, so which one is live can be told apart
        $this->before = w4Fingerprint($this->live);
        $this->files = scandir($this->root.'/files');
        $this->liveFiles = w4LiveFiles();
    });

    it('is settled by the next worker: undone before the commit, finished after it, and never both', function (string $point, string $outcome) {
        $request = w4Start('restore', $this->run);
        RecoveryFaults::arm($point, 'crash');

        expect(fn () => w4Run($request))->toThrow(SimulatedCrash::class);
        // The dead worker left the app locked.
        expect(RecoveryControl::maintenance())->not->toBeNull()->and(RecoveryControl::read()['state'])->toBe('running');

        w4Restart();
        w4Restart(); // settling twice changes nothing

        if ($outcome === 'undone') {
            w4ExpectUntouched($request, 'WORKER_RESTART', $this->before, $this->files);
            expect(w4LiveFiles())->toBe($this->liveFiles)
                ->and(RecoveryControl::read()['state'])->toBe('failed')
                ->and(is_file(FileSwap::path()))->toBeFalse();

            return;
        }

        $request = w4Fresh($request);
        $previous = collect(w4Databases())->first(fn ($d) => str_contains($d, '_prev_'));
        expect($request->status)->toBe('COMPLETED')
            ->and(w4Databases())->toBe([$this->live, $previous])
            ->and(w4Fingerprint($this->live))->toBe($this->atBackup)
            ->and(w4Fingerprint($previous))->toBe($this->before)
            ->and(RecoveryControl::maintenance())->toBeNull()
            ->and(RecoveryControl::read()['state'])->toBe('completed')
            ->and(w4LiveFiles()['photo'])->toBe($this->liveFiles['photo'])
            ->and(is_file(FileSwap::path()))->toBeFalse()
            ->and(glob($this->root.'/files/.restore-*'))->toBe([])
            ->and($this->world->scalar($this->live, "SELECT count(*) FROM audit_logs WHERE event = 'recovery.completed'"))->toBe(1)
            ->and($this->world->scalar($this->live, 'SELECT count(*) FROM recovery_requests WHERE uuid = ?', [$request->uuid]))->toBe(1)
            ->and($this->world->scalar($previous, 'SELECT status FROM recovery_requests WHERE uuid = ?', [$request->uuid]))->toBe('COMPLETED');
        // Number 2 was issued before the recovery and is never issued again.
        DB::purge('pgsql');
        w4Sale();
        expect($this->world->scalar($this->live, "SELECT max(last_no) FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(3);
    })->with([
        'with the web app fenced off' => ['drain.app_fenced', 'undone'],
        'with the numbering fence taken' => ['drain.fenced', 'undone'],
        'with the web app sessions ended' => ['drain.sessions_ended', 'undone'],
        'before the pre-recovery backup' => ['phase.backup', 'undone'],
        'with the temporary database made' => ['phase.restore', 'undone'],
        'before the numbering reconciliation' => ['phase.numbering', 'undone'],
        'with connections closed, before the first rename' => ['switch.rename_live', 'undone'],
        'between the two renames' => ['switch.rename_temp', 'undone'],
        'after the first file moved' => ['files.moved', 'undone'],
        'after the files swap' => ['phase.verify', 'undone'],
        'after the verification, before the commit' => ['phase.commit', 'undone'],
        'right after the commit' => ['phase.committed', 'finished'],
        'while finishing, after the record was written' => ['finish.recorded', 'finished'],
    ]);
});

describe('FT-RECOVERY-02 the drain before a recovery', function () {
    beforeEach(function () {
        w4Sale();
        $this->run = w4Backup();
        $this->before = w4Fingerprint($this->live);
        $this->files = scandir($this->root.'/files');
        $this->date = $this->world->scalar($this->live, "SELECT business_date::text FROM document_sequences WHERE doc_type = 'SALE'");
    });

    it('stops with DRAIN_TIMEOUT while a transaction of the app stays open, before anything is made or moved', function () {
        $request = w4Start('restore', $this->run);
        config(['backup.recovery.drain_seconds' => 1]);
        $c = config('database.connections.pgsql');
        $open = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $open->beginTransaction();
        $open->query('SELECT count(*) FROM products')->fetchColumn();

        w4Confirm($request);
        $open->rollBack();
        $open = null;

        w4ExpectUntouched($request, 'DRAIN_TIMEOUT', $this->before, $this->files);
        expect($this->world->scalar($this->live, "SELECT count(*) FROM backup_runs WHERE kind = 'pre-recovery'"))->toBe(0)
            ->and(w4FencePid())->toBeNull();
    });

    it('waits for a number being allocated in another process, then never issues it again', function () {
        $request = w4Start('restore', $this->run);
        $scratch = $this->root.'/race';
        mkdir($scratch, 0700);
        $outlet = $this->outlet->id;
        $date = $this->date;
        $child = w4Fork(function () use ($outlet, $date, $scratch) {
            $number = DB::transaction(function () use ($outlet, $date, $scratch) {
                $number = Numbering::next($outlet, 'LTS1', 'SALE', $date);
                file_put_contents($scratch.'/allocated', $number);
                usleep(2_500_000); // the recovery starts while this transaction holds the number

                return $number;
            });

            return $number;
        }, $scratch.'/result');
        $deadline = microtime(true) + 15;
        while (! is_file($scratch.'/allocated') && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(is_file($scratch.'/allocated'))->toBeTrue();

        $request = w4Confirm($request);
        pcntl_waitpid($child, $status);
        $out = unserialize((string) file_get_contents($scratch.'/result'));

        $previous = collect(w4Databases())->first(fn ($d) => str_contains($d, '_prev_'));
        // The pre-recovery backup (the Owner's way back) is taken after the drain, so its snapshot holds the
        // number: the recovery went on only after the allocation had committed. (Event times are stored to the
        // second and cannot order a commit and a step that fall in the same second.)
        $preBackup = json_decode((string) $this->world->scalar($previous, "SELECT info FROM backup_runs WHERE kind = 'pre-recovery' ORDER BY id DESC LIMIT 1"), true);
        $preSale = collect($preBackup['numbering'] ?? [])->firstWhere(fn ($n) => $n['outlet'] === 'LTS1' && $n['doc_type'] === 'SALE');
        expect($out['ok'])->toBeTrue((string) $out['value'])
            ->and($out['value'])->toEndWith('-0002')
            ->and($request->status)->toBe('COMPLETED')
            // The allocation committed into the database that is now the previous one, before the pre-recovery backup.
            ->and($preSale['last_no'] ?? null)->toBe(2)
            ->and($this->world->scalar($previous, "SELECT last_no FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(2)
            ->and($request->result['numbering']['blocked'])->toBeFalse()
            ->and($this->world->scalar($this->live, "SELECT last_no FROM number_floors WHERE doc_type = 'SALE'"))->toBe(2);

        DB::purge('pgsql');
        w4Sale();
        expect($this->world->scalar($this->live, "SELECT max(last_no) FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(3);
    });

    it('refuses to allocate a number while the recovery holds the fence, so nothing is issued that it did not see', function () {
        $request = w4Start('restore', $this->run);
        $refused = null;
        RecoveryFaults::on('phase.numbering', function () use (&$refused) {
            // The web app's role is fenced off the live database by now (VS16-A); the numbering fence is its own
            // second line, so it is proven here with a session the CONNECT fence does not stop (a superuser).
            config(['database.connections.w4_probe' => $this->world->superuserConnection($this->live)]);
            DB::setDefaultConnection('w4_probe');
            try {
                DB::transaction(function () {
                    DB::statement("SET LOCAL lock_timeout = '1s'");
                    Numbering::next($this->outlet->id, 'LTS1', 'SALE', $this->date);
                });
                $refused = 'allocated';
            } catch (QueryException $e) {
                $refused = $e->errorInfo[0] ?? 'error';
            } finally {
                DB::setDefaultConnection('pgsql');
                DB::purge('w4_probe');
            }
        });

        $request = w4Confirm($request);

        expect($refused)->toBe('55P03')
            ->and($request->status)->toBe('COMPLETED');
        DB::purge('pgsql');
        w4Sale();
        expect($this->world->scalar($this->live, "SELECT max(last_no) FROM document_sequences WHERE doc_type = 'SALE'"))->toBe(2);
    });
});

describe('FT-RECOVERY-02 the write fence after the drain (VS16-A)', function () {
    beforeEach(function () {
        w4Sale();
        $this->run = w4Backup();
    });

    it('ends the session of an admitted request and refuses new ones until the recovery ends', function () {
        $request = w4Start('restore', $this->run);
        // A request admitted before maintenance: its session is open, between two transactions.
        $admitted = $this->world->appPdo($this->live);
        $admitted->query('SELECT 1')->fetchColumn();
        $seen = [];
        RecoveryFaults::on('phase.backup', function () use ($admitted, &$seen) {
            try {
                $admitted->exec('UPDATE outlets SET name = name WHERE id = 0');
                $seen['admitted'] = 'wrote';
            } catch (PDOException) {
                $seen['admitted'] = 'refused';
            }
            try {
                $this->world->appPdo($this->live)->query('SELECT 1');
                $seen['new'] = 'connected';
            } catch (PDOException $e) {
                $seen['new'] = $e->getMessage();
            }
        });

        $request = w4Confirm($request);

        expect($seen['admitted'])->toBe('refused')
            ->and($seen['new'])->toContain('permission denied for database')
            ->and($request->status)->toBe('COMPLETED')
            ->and((int) $this->world->appPdo($this->live)->query('SELECT 1')->fetchColumn())->toBe(1);
    });

    it('gives the web app its CONNECT back when the recovery fails after the fence', function () {
        $request = w4Start('restore', $this->run);
        RecoveryFaults::arm('phase.restore');

        $request = w4Confirm($request);

        expect($request->status)->toBe('FAILED')
            ->and(RecoveryControl::maintenance())->toBeNull()
            ->and((int) $this->world->appPdo($this->live)->query('SELECT 1')->fetchColumn())->toBe(1);
    });
});

describe('FT-NUM-REUSE a restore never prints a number again', function () {
    beforeEach(function () {
        w4Sale();
        $this->run = w4Backup();
        $this->date = $this->world->scalar($this->live, "SELECT business_date::text FROM document_sequences WHERE doc_type = 'SALE'");
    });

    it('starts an outlet re-created with a code the restore removed above every number that code printed', function () {
        // An outlet opened after the backup prints two receipts; restoring the backup removes its row.
        $late = Outlet::factory()->create(['code' => 'LTS2']);
        DB::transaction(fn () => Numbering::next($late->id, 'LTS2', 'SALE', $this->date));
        DB::transaction(fn () => Numbering::next($late->id, 'LTS2', 'SALE', $this->date));

        $request = w4Confirm(w4Start('restore', $this->run));

        expect($request->status)->toBe('COMPLETED')
            ->and($request->result['numbering']['blocked'])->toBeFalse()
            ->and($this->world->scalar($this->live, "SELECT count(*) FROM outlets WHERE code = 'LTS2'"))->toBe(0)
            ->and($this->world->scalar($this->live, "SELECT last_no FROM number_floors WHERE doc_type = 'SALE' AND outlet_code = 'LTS2'"))->toBe(2);

        // The outlet is opened again: a new id, the same printed code, and the next number is 3.
        DB::purge('pgsql');
        $again = Outlet::factory()->create(['code' => 'LTS2']);
        $number = DB::transaction(fn () => Numbering::next($again->id, 'LTS2', 'SALE', $this->date));
        expect($again->id)->toBeGreaterThan($late->id)
            ->and($number)->toStartWith('LTS2-')
            ->and($number)->toEndWith('-0003');
    });

    it('blocks the numbering when the register names, without its code, an outlet that neither database knows', function () {
        // A line of the register as written before VS15 (outlet id only), for an outlet whose row is gone.
        file_put_contents($this->root.'/ledger/'.IssuanceRegister::FILE, json_encode(['t' => 'SALE', 'o' => 999_999, 'd' => $this->date, 'n' => 5])."\n", FILE_APPEND);

        $request = w4Confirm(w4Start('restore', $this->run));

        expect($request->status)->toBe('COMPLETED')
            ->and($request->result['numbering'])->toMatchArray(['blocked' => true, 'register' => 'unmapped', 'unmapped' => 1])
            ->and($this->world->scalar($this->live, 'SELECT numbering_blocked FROM system_identity'))->toBeTrue();
    });
});
