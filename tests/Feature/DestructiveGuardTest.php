<?php

use App\Console\Guarded\GuardedDumpCommand;
use App\Models\Outlet;
use App\Models\User;
use App\Support\Ops\DestructiveGuard;
use App\Support\Ops\PendingMigrations;
use App\Support\Ops\SystemIdentity;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\Support\FakeBackups;
use Tests\Support\MigrationFixtures;

/*
 * FT-DB-02 (docs/09 §4, §5, §12): the code layer of the destructive guards, on the real PostgreSQL test
 * database, with APP_ENV=local so that only the database identity can refuse. Everything runs inside
 * RefreshDatabase's transaction, so even a guard that failed open could not outlive the test.
 * FT-DB-01 (tests/Feature/DatabaseRolesTest.php) covers the permission layer.
 */

beforeEach(function () {
    $this->app['env'] = 'local';
    putenv('KASIR_MIGRATOR_PASSWORD');
});

afterEach(fn () => MigrationFixtures::cleanup());

function markDatabase(string $environment): void
{
    DB::statement('INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), ?)', [$environment]);
}

/** The cheapest valid sale: an outlet, a user, a shift and the sale row. */
function insertOneSale(): void
{
    $outlet = Outlet::factory()->create();
    $user = User::factory()->create();
    $shift = DB::table('shifts')->insertGetId([
        'outlet_id' => $outlet->id, 'user_id' => $user->id, 'status' => 'OPEN', 'opening_float' => 0,
        'opened_at' => now(), 'business_date' => '2026-12-05', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('sales')->insert([
        'outlet_id' => $outlet->id, 'shift_id' => $shift, 'user_id' => $user->id, 'number' => 'DP-261205-0001',
        'business_date' => '2026-12-05', 'subtotal' => 1000, 'grand_total' => 1000, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array{tables: int, migrations: int, outlets: int, users: int} what a refused command must leave alone */
function dataFingerprint(): array
{
    return [
        'tables' => (int) DB::selectOne("SELECT count(*) AS c FROM pg_tables WHERE schemaname = 'public'")->c,
        'migrations' => DB::table('migrations')->count(),
        'outlets' => DB::table('outlets')->count(),
        'users' => DB::table('users')->count(),
    ];
}

/** Writes migration files to a temporary folder, registers it with the migrator and returns the names. */
function pendingFixtures(array $bodies): array
{
    ['dir' => $dir, 'names' => $names] = MigrationFixtures::write($bodies);
    app('migrator')->path($dir);

    return $names;
}

describe('destructive commands on a production database (FT-DB-02)', function () {
    it('refuses fresh, refresh, reset, rollback, wipe and seed on a production database with APP_ENV=local', function (string $command, array $options) {
        markDatabase('production');
        $before = dataFingerprint();

        $this->artisan($command, $options + ['--force' => true])
            ->expectsOutputToContain('the database identity says production')
            ->assertFailed();

        expect(dataFingerprint())->toBe($before)
            ->and(DB::table('system_identity')->value('environment'))->toBe('production');
    })->with([
        'migrate:fresh' => ['migrate:fresh', []],
        'migrate:fresh --seed' => ['migrate:fresh', ['--seed' => true]],
        'migrate:refresh' => ['migrate:refresh', []],
        'migrate:reset' => ['migrate:reset', []],
        'migrate:rollback' => ['migrate:rollback', []],
        'db:wipe' => ['db:wipe', []],
        'db:seed' => ['db:seed', []],
        'db:seed DemoSeeder' => ['db:seed', ['--class' => DemoSeeder::class]],
    ]);

    it('refuses them on a disposable database when APP_ENV is production', function () {
        markDatabase('disposable');
        $this->app['env'] = 'production';
        $before = dataFingerprint();

        $this->artisan('migrate:fresh', ['--force' => true])->expectsOutputToContain('APP_ENV is production')->assertFailed();
        $this->artisan('db:wipe', ['--force' => true])->expectsOutputToContain('APP_ENV is production')->assertFailed();

        expect(dataFingerprint())->toBe($before);
    });

    it('refuses a database that holds sales but has no identity row, and allows an empty or disposable one', function () {
        $guard = app(DestructiveGuard::class);
        expect($guard->destructiveRefusal('migrate:fresh'))->toBeNull();

        insertOneSale();
        $before = dataFingerprint();
        $this->artisan('migrate:fresh', ['--force' => true])->expectsOutputToContain('has no identity row but holds sales')->assertFailed();
        $this->artisan('db:wipe', ['--force' => true])->assertFailed();
        expect(dataFingerprint())->toBe($before);

        markDatabase('disposable');
        expect($guard->destructiveRefusal('migrate:fresh'))->toBeNull()
            ->and($guard->migrateRefusal())->toBeNull();
    });

    it('refuses when the database identity cannot be read', function () {
        DB::statement('SAVEPOINT dp_unreadable');
        // The read selects numbering_blocked, so a table that lacks it fails: the answer is a refusal, never "disposable".
        DB::statement('ALTER TABLE system_identity DROP COLUMN numbering_blocked');

        expect(app(DestructiveGuard::class)->destructiveRefusal('migrate:fresh'))->toContain('cannot be read');
        DB::statement('ROLLBACK TO SAVEPOINT dp_unreadable');
    });

    it('guards schema:dump --prune only', function () {
        markDatabase('production');
        $command = Artisan::all()['schema:dump'];
        expect($command)->toBeInstanceOf(GuardedDumpCommand::class);

        $refusal = fn (array $input) => Closure::bind(function () use ($input) {
            $this->input = new ArrayInput($input, $this->getDefinition());

            return $this->guardRefusal();
        }, $command, GuardedDumpCommand::class)();

        expect($refusal(['--prune' => true]))->toContain('schema:dump --prune')
            ->and($refusal([]))->toBeNull();
    });

    it('refuses plain migrate on a production database and lets it through on a disposable one', function () {
        markDatabase('production');
        $this->artisan('migrate', ['--force' => true])
            ->expectsOutputToContain('Use kasir:migrate')
            ->assertFailed();
    });

    it('lets plain migrate run when the identity is disposable or missing', function () {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        markDatabase('disposable');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    });
});

describe('DemoSeeder (FT-DB-02)', function () {
    it('is refused on a database with sales, whatever APP_ENV says', function () {
        insertOneSale();
        markDatabase('disposable');
        $before = dataFingerprint();

        expect(fn () => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class, 'holds sales');
        $this->artisan('db:seed', ['--class' => DemoSeeder::class, '--force' => true])->assertFailed();

        expect(dataFingerprint())->toBe($before);
    });

    it('is refused on a production-marked database even with APP_ENV=local', function () {
        markDatabase('production');

        expect(fn () => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class, 'identity says production');
        expect(User::query()->count())->toBe(0);
    });

    it('marks an empty database disposable and seeds it', function () {
        expect(app(SystemIdentity::class)->state(fresh: true))->toBe('unknown');

        $this->seed(DemoSeeder::class);

        expect(DB::table('system_identity')->value('environment'))->toBe('disposable')
            ->and(User::query()->where('username', 'owner1')->exists())->toBeTrue();
    });
});

describe('kasir:migrate refusals (FT-DB-02)', function () {
    it('prints the pending migrations and their hash, and refuses without --expect', function () {
        markDatabase('production');
        $names = pendingFixtures(['// additive']);

        $this->artisan('kasir:migrate', ['--no-interaction' => true])
            ->expectsOutputToContain($names[0])
            ->expectsOutputToContain('Hash: '.PendingMigrations::hash($names))
            ->expectsOutputToContain('Dry run')
            ->assertFailed();
    });

    it('refuses a wrong hash', function () {
        markDatabase('production');
        $names = pendingFixtures(['// additive']);

        $this->artisan('kasir:migrate', ['--expect' => str_repeat('0', 64), '--no-interaction' => true])
            ->expectsOutputToContain('does not match')
            ->assertFailed();
        $this->artisan('kasir:migrate', ['--expect' => 'x'.PendingMigrations::hash($names), '--no-interaction' => true])->assertFailed();
    });

    it('refuses a destructive pending migration even with the right hash and a fresh backup', function () {
        markDatabase('production');
        FakeBackups::bind(true);
        $names = pendingFixtures(["Schema::dropIfExists('outlets');"]);
        $before = dataFingerprint();

        $this->artisan('kasir:migrate', ['--expect' => PendingMigrations::hash($names), '--no-interaction' => true])
            ->expectsOutputToContain('destructive')
            ->expectsOutputToContain('dropIfExists()')
            ->assertFailed();

        expect(dataFingerprint())->toBe($before);
    });

    it('refuses without a verified backup newer than 60 minutes on a production database', function () {
        markDatabase('production');
        $names = pendingFixtures(['// additive']);

        // The default binding never reports a backup (the backup engine replaces it).
        $this->artisan('kasir:migrate', ['--expect' => PendingMigrations::hash($names), '--no-interaction' => true])
            ->expectsOutputToContain('no verified backup')
            ->assertFailed();

        FakeBackups::bind(false);
        $this->artisan('kasir:migrate', ['--expect' => PendingMigrations::hash($names), '--no-interaction' => true])
            ->expectsOutputToContain('no verified backup')
            ->assertFailed();
    });

    it('passes the backup gate with a fresh backup and then needs the migrator password', function () {
        markDatabase('production');
        FakeBackups::bind(true);
        $names = pendingFixtures(['// additive']);

        $this->artisan('kasir:migrate', ['--expect' => PendingMigrations::hash($names), '--no-interaction' => true])
            ->doesntExpectOutputToContain('no verified backup')
            ->expectsOutputToContain('no migrator password')
            ->assertFailed();
    });

    it('skips the backup gate on a disposable database with a warning', function () {
        markDatabase('disposable');
        $names = pendingFixtures(['// additive']);

        $this->artisan('kasir:migrate', ['--expect' => PendingMigrations::hash($names), '--no-interaction' => true])
            ->expectsOutputToContain('backup check is skipped')
            ->expectsOutputToContain('no migrator password')
            ->assertFailed();
    });

    it('does nothing when no migration is pending', function () {
        markDatabase('production');

        $this->artisan('kasir:migrate', ['--no-interaction' => true])->expectsOutputToContain('Nothing to migrate')->assertSuccessful();
    });
});

describe('commands that need no database (docs/09 §10)', function () {
    it('keeps kasir:backup-decrypt working on a machine without a database', function () {
        $package = sys_get_temp_dir().'/kasir-nodb-'.bin2hex(random_bytes(4)).'.klb';
        file_put_contents($package, 'not a backup package');
        // A real process, so that the whole boot runs (providers, the guarded command swap) with no server behind DB_*.
        $process = proc_open(
            [PHP_BINARY, base_path('artisan'), 'kasir:backup-decrypt', $package, $package.'.out', '--no-interaction'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            array_merge(getenv(), ['APP_ENV' => 'local', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_URL' => '', 'DB_SSLMODE' => 'disable']),
        );
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        @unlink($package);

        // It fails on the file (not a package), never on the missing database.
        expect($exit)->toBe(1)
            ->and($output)->not->toContain('SQLSTATE')
            ->and($output)->not->toContain('Connection refused')
            ->and($output)->not->toContain('QueryException');
    });

    it('refuses a destructive command with a clear message when the database cannot be read', function () {
        config(['database.connections.dp_dead' => array_merge(config('database.connections.pgsql'), ['url' => null, 'port' => 1, 'sslmode' => 'disable'])]);

        $this->artisan('migrate:fresh', ['--database' => 'dp_dead', '--force' => true])->expectsOutputToContain('cannot be read')->assertFailed();
        $this->artisan('db:wipe', ['--database' => 'dp_dead', '--force' => true])->assertFailed();
        $this->artisan('db:seed', ['--database' => 'dp_dead', '--force' => true])->assertFailed();
    });
});

describe('/up and the schema (FT-DB-02)', function () {
    beforeEach(fn () => Cache::forget(PendingMigrations::CACHE_KEY));

    it('answers 200 when every migration file has run', function () {
        $this->get('/up')->assertOk();
    });

    it('answers 503 while the image carries a migration the database lacks, and caches a healthy answer for 60 seconds', function () {
        $this->get('/up')->assertOk();
        pendingFixtures(['// additive']);

        $this->get('/up')->assertOk();
        Cache::forget(PendingMigrations::CACHE_KEY);
        $this->get('/up')->assertStatus(503)->assertHeader('Retry-After', '30');
        $this->get('/up')->assertStatus(503);
    });

    it('answers 503 when the database cannot be read', function () {
        $this->app->instance(PendingMigrations::class, new class extends PendingMigrations
        {
            public function pending(?string $connection = null): array
            {
                throw new RuntimeException('database down');
            }
        });
        $this->get('/up')->assertStatus(503);
    });

    it('does not touch other routes', function () {
        pendingFixtures(['// additive']);

        $this->get('/version')->assertOk();
    });
});

describe('system_identity (docs/09 §4)', function () {
    /** Runs a statement that must fail, inside a savepoint so the test transaction survives; returns its SQLSTATE. */
    function failsWith(string $sql, array $bindings = []): ?string
    {
        try {
            DB::transaction(fn () => DB::statement($sql, $bindings));

            return null;
        } catch (QueryException $e) {
            return $e->getPrevious()?->errorInfo[0] ?? null;
        }
    }

    it('holds one row whose app, instance and environment never change', function () {
        markDatabase('disposable');

        expect(failsWith("INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), 'production')"))->toBe('23505')
            ->and(failsWith("UPDATE system_identity SET environment = 'production'"))->toBe('23001')
            ->and(failsWith('UPDATE system_identity SET instance_id = gen_random_uuid()'))->toBe('23001')
            ->and(failsWith("UPDATE system_identity SET app = 'other'"))->toBeIn(['23001', '23514'])
            ->and(failsWith('DELETE FROM system_identity'))->toBe('23001')
            ->and(failsWith('TRUNCATE system_identity'))->toBe('23001')
            ->and(DB::table('system_identity')->count())->toBe(1);

        DB::statement('UPDATE system_identity SET numbering_blocked = true');
        expect(DB::table('system_identity')->value('numbering_blocked'))->toBeTrue();
    });

    it('rejects an unknown environment and another app', function () {
        expect(failsWith("INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), 'staging')"))->toBe('23514')
            ->and(failsWith("INSERT INTO system_identity (app, instance_id, environment) VALUES ('other', gen_random_uuid(), 'disposable')"))->toBe('23514');
    });

    it('is written once by kasir:install from APP_ENV and by nobody else', function () {
        $this->artisan('kasir:install', ['--outlet-code' => 'lts1', '--outlet-name' => 'Toko Uji', '--owner-username' => 'pemilik', '--owner-name' => 'Pemilik Uji'])->assertSuccessful();
        $row = DB::table('system_identity')->sole();
        expect($row->environment)->toBe('disposable')->and($row->app)->toBe('kasir-latansa');

        $this->artisan('kasir:install')->expectsOutputToContain('Sudah terpasang')->assertSuccessful();
        expect(DB::table('system_identity')->count())->toBe(1)
            ->and(DB::table('system_identity')->value('instance_id'))->toBe($row->instance_id);
    });

    it('is marked production by kasir:install under APP_ENV=production and when the database already holds sales', function () {
        $this->app['env'] = 'production';
        $this->artisan('kasir:install', ['--outlet-code' => 'lts1', '--outlet-name' => 'Toko Uji', '--owner-username' => 'pemilik', '--owner-name' => 'Pemilik Uji'])->assertSuccessful();
        expect(DB::table('system_identity')->value('environment'))->toBe('production');
    });

    it('is marked production by kasir:install on a populated database even under APP_ENV=local', function () {
        insertOneSale();
        $this->artisan('kasir:install', ['--owner-username' => 'pemilik', '--owner-name' => 'Pemilik Uji'])->assertSuccessful();
        expect(DB::table('system_identity')->value('environment'))->toBe('production');
    });
});
