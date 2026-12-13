<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductPack;
use App\Support\Catalog\ReferenceData;
use App\Support\Ops\DatabaseRoles;
use App\Support\Ops\PendingMigrations;
use App\Support\Ops\SystemIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeBackups;
use Tests\Support\MigrationFixtures;
use Tests\Support\RoleSandbox;

/*
 * FT-DB-01 (docs/09 §2, §2.1, §12): the database roles with exactly their rights, on a throwaway
 * database with its own roles on the real PostgreSQL cluster. The roles are created by the bootstrap
 * SQL as the superuser, every migration runs through kasir:migrate as the migrator acting as the owner,
 * and the app and ops roles are then tried with statements they must and must not be able to run.
 * FT-DB-02 (tests/Feature/DestructiveGuardTest.php) covers the code layer.
 */

/** What kasir:migrate printed and returned when it built the sandbox schema the first time. */
function migratedSandbox(): array
{
    static $result = null;
    $sandbox = RoleSandbox::shared();
    $sandbox->useRoleNames();
    foreach (['dp_ops' => $sandbox->roles->ops, 'dp_app' => $sandbox->roles->app] as $name => $role) {
        $sandbox->connection($name, $role);
    }
    if ($result !== null) {
        return $result;
    }

    $lockDir = sys_get_temp_dir().'/kasir-lock-'.bin2hex(random_bytes(4));
    config(['backup.shared_lock_path' => $lockDir]);
    $names = array_keys(withSandboxDefault(fn () => app(PendingMigrations::class)->pending()));
    putenv('KASIR_MIGRATOR_PASSWORD='.$sandbox->passwords[$sandbox->roles->migrator]);
    try {
        $exit = withSandboxDefault(fn () => Artisan::call('kasir:migrate', ['--expect' => PendingMigrations::hash($names), '--no-interaction' => true]));
    } finally {
        putenv('KASIR_MIGRATOR_PASSWORD');
    }

    return $result = ['exit' => $exit, 'output' => Artisan::output(), 'names' => $names];
}

/** Runs the callback with the default connection pointed at the sandbox as kasir_ops, like the ops container. */
function withSandboxDefault(Closure $callback): mixed
{
    $previous = config('database.default');
    config(['database.default' => 'dp_ops']);
    try {
        return $callback();
    } finally {
        config(['database.default' => $previous]);
    }
}

function sqlStateAs(string $role, string $sql): ?string
{
    return RoleSandbox::sqlState(RoleSandbox::shared()->pdo($role), $sql);
}

beforeEach(function () {
    $this->sandbox = RoleSandbox::shared();
    $this->migrated = migratedSandbox();
    $this->roles = $this->sandbox->roles;
    $this->admin = $this->sandbox->admin();
});

afterAll(fn () => RoleSandbox::destroyShared());

describe('database roles (FT-DB-01)', function () {
    it('creates the roles of docs/09 §2 with exactly their attributes and memberships', function () {
        $r = $this->roles;
        $attributes = $this->admin->query(
            "SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolcanlogin, rolreplication, rolbypassrls FROM pg_roles WHERE rolname IN ('{$r->owner}', '{$r->migrator}', '{$r->app}', '{$r->ops}', '{$r->recovery}')"
        )->fetchAll(PDO::FETCH_ASSOC);
        $byName = array_column($attributes, null, 'rolname');

        expect($byName)->toHaveCount(5);
        foreach ($byName as $name => $row) {
            expect($row['rolsuper'])->toBeFalse("{$name} superuser")
                ->and($row['rolcreaterole'])->toBeFalse("{$name} createrole")
                ->and($row['rolreplication'])->toBeFalse("{$name} replication")
                ->and($row['rolbypassrls'])->toBeFalse("{$name} bypassrls");
        }
        expect($byName[$r->owner]['rolcanlogin'])->toBeFalse()
            ->and($byName[$r->migrator]['rolcanlogin'])->toBeTrue()
            ->and($byName[$r->app]['rolcanlogin'])->toBeTrue()
            ->and($byName[$r->ops]['rolcanlogin'])->toBeTrue()
            ->and($byName[$r->recovery]['rolcanlogin'])->toBeTrue()
            ->and($byName[$r->recovery]['rolcreatedb'])->toBeTrue()
            ->and($byName[$r->owner]['rolcreatedb'])->toBeFalse()
            ->and($byName[$r->migrator]['rolcreatedb'])->toBeFalse()
            ->and($byName[$r->app]['rolcreatedb'])->toBeFalse()
            ->and($byName[$r->ops]['rolcreatedb'])->toBeFalse();

        $member = fn (string $who, string $of) => (bool) $this->admin->query("SELECT pg_has_role('{$who}', '{$of}', 'MEMBER')")->fetchColumn();
        expect($member($r->migrator, $r->owner))->toBeTrue()
            ->and($member($r->recovery, $r->owner))->toBeTrue()
            ->and($member($r->recovery, 'pg_signal_backend'))->toBeTrue()
            ->and($member($r->ops, 'pg_read_all_data'))->toBeTrue()
            ->and($member($r->app, $r->owner))->toBeFalse()
            ->and($member($r->ops, $r->owner))->toBeFalse()
            ->and($member($r->app, 'pg_read_all_data'))->toBeFalse();

        $schemaOwner = $this->admin->query("SELECT pg_get_userbyid(nspowner) FROM pg_namespace WHERE nspname = 'public'")->fetchColumn();
        $dbOwner = $this->admin->query("SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname = '{$this->sandbox->database}'")->fetchColumn();
        $dbAcl = (string) $this->admin->query("SELECT datacl::text FROM pg_database WHERE datname = '{$this->sandbox->database}'")->fetchColumn();
        expect($schemaOwner)->toBe($r->owner)
            ->and($dbOwner)->toBe($r->recovery)
            ->and($dbAcl)->not->toMatch('/(^\{|,)=/'); // no entry for PUBLIC: no CONNECT and no TEMP
        // The database-level timeouts the first migration cannot set under these roles come from the bootstrap.
        $settings = (string) $this->admin->query("SELECT setconfig::text FROM pg_db_role_setting s JOIN pg_database d ON d.oid = s.setdatabase WHERE d.datname = '{$this->sandbox->database}' AND s.setrole = 0")->fetchColumn();
        expect($settings)->toContain('statement_timeout=30s')->and($settings)->toContain('idle_in_transaction_session_timeout=60s');
    });

    it('migrates from empty through kasir:migrate as the migrator acting as the owner', function () {
        ['exit' => $exit, 'output' => $output, 'names' => $names] = $this->migrated;
        $files = glob(database_path('migrations/*.php'));

        expect($exit)->toBe(0)
            ->and($output)->toContain('never been migrated')
            ->and($output)->toContain('Hash: '.PendingMigrations::hash($names))
            ->and($output)->toContain('Migrated '.count($names))
            ->and($names)->toHaveCount(count($files));

        $count = fn (string $sql) => (int) $this->admin->query($sql)->fetchColumn();
        $owner = $this->roles->owner;
        expect($count('SELECT count(*) FROM migrations'))->toBe(count($files))
            ->and($count("SELECT count(*) FROM pg_tables WHERE schemaname = 'public'"))->toBeGreaterThan(20)
            ->and($count("SELECT count(*) FROM pg_tables WHERE schemaname = 'public' AND tableowner <> '{$owner}'"))->toBe(0)
            ->and($count("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'S' AND pg_get_userbyid(c.relowner) <> '{$owner}'"))->toBe(0)
            ->and($count("SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND pg_get_userbyid(p.proowner) <> '{$owner}'"))->toBe(0);

        // schema.migrated was written through the migrator connection (kasir_ops cannot write audit_logs).
        $audit = $this->admin->query("SELECT data FROM audit_logs WHERE event = 'schema.migrated'")->fetchAll(PDO::FETCH_COLUMN);
        expect($audit)->toHaveCount(1);
        $data = json_decode($audit[0], true);
        expect($data['hash'])->toBe(PendingMigrations::hash($names))
            ->and($data['migrations'])->toBe($names);

        // A second run finds nothing to do and needs neither password nor lock.
        $exit = withSandboxDefault(fn () => Artisan::call('kasir:migrate', ['--no-interaction' => true]));
        expect($exit)->toBe(0)->and(Artisan::output())->toContain('Nothing to migrate');
    });

    it('lets kasir_app select, insert and update but never delete business records', function () {
        $app = $this->roles->app;
        $pdo = $this->sandbox->pdo($app);
        $pdo->exec("INSERT INTO outlets (code, name) VALUES ('DB1', 'Toko Uji')");
        $pdo->exec("UPDATE outlets SET name = 'Toko Uji 2' WHERE code = 'DB1'");
        expect($pdo->query("SELECT name FROM outlets WHERE code = 'DB1'")->fetchColumn())->toBe('Toko Uji 2');

        foreach (['outlets', 'sales', 'sale_lines', 'sale_payments', 'sale_returns', 'shifts', 'cash_movements', 'shift_counts', 'stock_movements', 'stock_documents', 'stock_document_lines', 'stock_balances', 'document_sequences', 'audit_logs', 'users', 'products', 'categories', 'units', 'payment_methods', 'approvals', 'migrations', 'system_identity'] as $table) {
            expect(sqlStateAs($app, "DELETE FROM {$table}"))->toBe('42501', "DELETE FROM {$table}");
        }
        expect(sqlStateAs($app, 'TRUNCATE audit_logs'))->toBe('42501');
    });

    it('lets kasir_app delete only the working tables of docs/09 §2.1', function () {
        $app = $this->roles->app;
        $pdo = $this->sandbox->pdo($app);
        $pdo->exec("INSERT INTO sessions (id, payload, last_activity) VALUES ('dp-s1', 'x', 1)");
        $pdo->exec("DELETE FROM sessions WHERE id = 'dp-s1'");
        expect((int) $pdo->query("SELECT count(*) FROM sessions WHERE id = 'dp-s1'")->fetchColumn())->toBe(0);

        $allowed = config('kasir.db.app_delete_tables');
        $tables = $this->admin->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $canDelete = (bool) $this->admin->query("SELECT has_table_privilege('{$app}', 'public.{$table}', 'DELETE')")->fetchColumn();
            expect($canDelete)->toBe(in_array($table, $allowed, true), "kasir_app DELETE on {$table}");
        }
        // The allowlist names real tables, apart from the framework's password reset table that this app dropped.
        expect(array_values(array_diff($allowed, $tables)))->toBe(['password_reset_tokens']);
    });

    it('keeps every table that the code deletes from in the allowlist', function () {
        // Every call site of app/ that deletes or detaches rows, by a fragment of its line, and the table it
        // writes to (KASIR-DEF-007). A new site, in a known file or not, fails here until it is mapped and its
        // table is in config kasir.db.app_delete_tables (or the site is removed).
        $known = [
            'app/Support/Stock/StockCount.php' => ["DB::table('stock_count_lines')" => 'stock_count_lines'],
            'app/Support/Catalog/ProductWriter.php' => [
                "ProductBarcode::query()->where('product_id', \$locked->id)->whereNull('pack_id')" => 'product_barcodes',
                "ProductBarcode::query()->where('pack_id', \$pack->id)->delete()" => 'product_barcodes',
                '$current->delete()' => 'product_barcodes', // $current is the pack's ProductBarcode (syncPackBarcode)
            ],
            'app/Support/Sessions.php' => [
                "DB::table('sessions')->where('user_id', \$user->id)->delete()" => 'sessions',
                "DB::table('sessions')->where('user_id', \$user->id)->where('id', '!=', " => 'sessions',
            ],
            'app/Http/Controllers/Admin/UserController.php' => [
                '$user->outlets()->sync(' => 'user_outlets',
                '$locked->outlets()->sync(' => 'user_outlets',
            ],
        ];
        // Not business data: the files volume (PruneFiles), the ops worker's own files and bookkeeping, and this guard.
        $ignored = ['app/Console/Commands/PruneFiles.php', 'app/Console/Guarded/', 'app/Support/Ops/', 'app/Support/Backup/'];

        $sites = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(base_path().'/', '', $file->getPathname());
            foreach ($ignored as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match('/(->|::)(delete|forceDelete|detach|sync|syncWithoutDetaching|destroy|truncate)\(|DELETE\s+FROM|TRUNCATE\s/i', $line)) {
                    $sites[$relative][] = [$n + 1, $line];
                }
            }
        }
        ksort($sites);

        $expectedFiles = array_keys($known);
        sort($expectedFiles);
        expect(array_keys($sites))->toBe($expectedFiles);
        foreach ($sites as $file => $lines) {
            expect($lines)->toHaveCount(count($known[$file]), "delete sites in {$file}");
            foreach ($lines as [$n, $line]) {
                $tables = array_values(array_filter($known[$file], fn ($fragment) => str_contains($line, $fragment), ARRAY_FILTER_USE_KEY));
                expect($tables)->toHaveCount(1, "{$file}:{$n} maps to one table")
                    ->and(config('kasir.db.app_delete_tables'))->toContain($tables[0]);
            }
        }
        // Business records are deactivated, never deleted: product packs among them (docs/09 §2.1).
        expect(config('kasir.db.app_delete_tables'))->not->toContain('product_packs');
        // What the framework drivers delete: sessions, the database cache and its locks, the queue tables.
        expect(config('kasir.db.app_delete_tables'))->toContain('sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens');
    });

    it('removes an unused pack under the production role (KASIR-DEF-007)', function () {
        // The whole product form request runs as kasir_app, which may not DELETE from product_packs.
        $this->withoutVite();
        $previous = config('database.default');
        config(['database.default' => 'dp_app']);
        try {
            ReferenceData::install();
            $outlet = Outlet::factory()->create();
            $admin = userWithRole('admin', [$outlet]);
            $this->actingAs($admin);
            $name = 'Pack sandbox '.bin2hex(random_bytes(3));
            $code = 'DPK'.bin2hex(random_bytes(4));
            $this->post('/products', productPayload(['name' => $name, 'packs' => [['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => $code]], 'sync_packs' => true]))
                ->assertSessionHasNoErrors();
            $product = Product::query()->where('name', $name)->sole();
            $pack = ProductPack::query()->where('product_id', $product->id)->sole();

            $payload = productPayload(['name' => $name, 'packs' => [], 'sync_packs' => true]);
            unset($payload['client_uuid']);
            $this->put("/products/{$product->id}", $payload + ['version' => $product->fresh()->version])->assertSessionHasNoErrors()->assertRedirect();

            expect($pack->fresh()->is_active)->toBeFalse()
                ->and(ProductBarcode::query()->where('code', $code)->exists())->toBeFalse()
                ->and(ProductPack::query()->where('product_id', $product->id)->count())->toBe(1);
        } finally {
            config(['database.default' => $previous]);
        }
    });

    it('stops kasir_app from creating, dropping, truncating or altering anything', function () {
        $app = $this->roles->app;
        foreach ([
            'CREATE TABLE dp_x (id int)',
            'CREATE TEMP TABLE dp_t (id int)',
            'CREATE SCHEMA dp_s',
            'CREATE FUNCTION dp_f() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$',
            'CREATE INDEX dp_i ON outlets (name)',
            'DROP TABLE outlets',
            'DROP TABLE sales',
            'TRUNCATE outlets',
            'ALTER TABLE outlets ADD COLUMN dp_c int',
            'ALTER TABLE outlets RENAME TO dp_outlets',
            'ALTER TABLE audit_logs DISABLE TRIGGER ALL',
            'DROP SCHEMA public CASCADE',
            'DROP TRIGGER audit_logs_forbid_change ON audit_logs',
            'ALTER TABLE outlets OWNER TO CURRENT_USER',
        ] as $sql) {
            expect(sqlStateAs($app, $sql))->toBe('42501', $sql);
        }
    });

    it('makes kasir_app no superuser, no createdb, no createrole and the owner of nothing', function () {
        $app = $this->roles->app;
        $row = $this->admin->query("SELECT rolsuper, rolcreatedb, rolcreaterole FROM pg_roles WHERE rolname = '{$app}'")->fetch(PDO::FETCH_ASSOC);
        $owned = (int) $this->admin->query("SELECT count(*) FROM pg_class WHERE relowner = (SELECT oid FROM pg_roles WHERE rolname = '{$app}')")->fetchColumn();

        expect($row)->toBe(['rolsuper' => false, 'rolcreatedb' => false, 'rolcreaterole' => false])
            ->and($owned)->toBe(0)
            ->and(sqlStateAs($app, 'CREATE DATABASE dp_nope'))->toBe('42501')
            ->and(sqlStateAs($app, 'CREATE ROLE dp_nope'))->toBe('42501');
        foreach (['TRUNCATE', 'REFERENCES', 'TRIGGER'] as $privilege) {
            $has = (bool) $this->admin->query("SELECT bool_or(has_table_privilege('{$app}', c.oid, '{$privilege}')) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r'")->fetchColumn();
            expect($has)->toBeFalse($privilege);
        }
    });

    it('lets kasir_app use sequences and raise only the product code sequence', function () {
        $app = $this->roles->app;
        $pdo = $this->sandbox->pdo($app);

        expect((int) $pdo->query("SELECT nextval('product_code_seq')")->fetchColumn())->toBeGreaterThan(0)
            ->and((int) $pdo->query("SELECT setval('product_code_seq', 1000, true)")->fetchColumn())->toBe(1000)
            ->and(sqlStateAs($app, "SELECT setval('outlets_id_seq', 1000)"))->toBe('42501');
    });

    it('protects the identity and the migration history from kasir_app', function () {
        $app = $this->roles->app;
        $identity = app(SystemIdentity::class);

        expect($identity->ensure('disposable', 'dp_app'))->toBeTrue()
            ->and($identity->ensure('production', 'dp_app'))->toBeFalse()
            ->and($identity->state('dp_app', fresh: true))->toBe('disposable')
            ->and(sqlStateAs($app, "UPDATE system_identity SET environment = 'production'"))->toBe('42501')
            ->and(sqlStateAs($app, 'UPDATE system_identity SET numbering_blocked = true'))->toBeNull()
            ->and(sqlStateAs($app, 'UPDATE system_identity SET numbering_blocked = false'))->toBeNull()
            ->and(sqlStateAs($app, "INSERT INTO migrations (migration, batch) VALUES ('x', 1)"))->toBe('42501')
            ->and(sqlStateAs($app, 'UPDATE migrations SET batch = 9'))->toBe('42501');
        // Even the owner role cannot change the environment: the trigger refuses it for everybody.
        expect(RoleSandbox::sqlState($this->admin, "UPDATE system_identity SET environment = 'production'"))->toBe('23001');
    });

    it('makes migrate:fresh as kasir_app fail and change nothing', function () {
        app(SystemIdentity::class)->ensure('disposable', 'dp_app'); // the code guard allows it: only permissions stop it
        $tables = fn () => (int) $this->admin->query("SELECT count(*) FROM pg_tables WHERE schemaname = 'public'")->fetchColumn();
        $before = $tables();
        $rows = (int) $this->admin->query('SELECT count(*) FROM outlets')->fetchColumn();

        $state = null;
        try {
            Artisan::call('migrate:fresh', ['--database' => 'dp_app', '--force' => true]);
        } catch (QueryException $e) {
            $state = $e->getPrevious()?->errorInfo[0] ?? null;
        }

        expect($state)->toBe('42501')
            ->and($tables())->toBe($before)
            ->and((int) $this->admin->query('SELECT count(*) FROM outlets')->fetchColumn())->toBe($rows);
    });

    it('lets kasir_ops read everything but write no business table', function () {
        $ops = $this->roles->ops;
        $pdo = $this->sandbox->pdo($ops);
        foreach (['outlets', 'sales', 'audit_logs', 'sessions', 'system_identity', 'migrations'] as $table) {
            expect($pdo->query("SELECT count(*) FROM {$table}")->fetchColumn())->not->toBeFalse();
        }
        expect($pdo->query('SELECT last_value FROM product_code_seq')->fetchColumn())->not->toBeFalse();

        foreach ([
            "INSERT INTO outlets (code, name) VALUES ('DB2', 'Toko')",
            "UPDATE outlets SET name = 'x'",
            'DELETE FROM outlets',
            'DELETE FROM sessions',
            'TRUNCATE outlets',
            'CREATE TABLE dp_x (id int)',
            'DROP TABLE outlets',
            "SELECT nextval('product_code_seq')",
            "INSERT INTO audit_logs (event) VALUES ('x')",
        ] as $sql) {
            expect(RoleSandbox::sqlState($pdo, $sql))->toBe('42501', $sql);
        }
    });

    it('lets kasir_ops write exactly the bookkeeping tables of config, with their sequences', function () {
        $ops = $this->roles->ops;
        $pdo = $this->sandbox->pdo($ops);
        $tables = config('kasir.db.ops_write_tables');
        expect($tables)->toContain('backup_runs', 'recovery_requests', 'ops_events', 'ops_status');

        foreach ($this->admin->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $can = fn (string $privilege) => (bool) $this->admin->query("SELECT has_table_privilege('{$ops}', 'public.{$table}', '{$privilege}')")->fetchColumn();
            expect([$can('INSERT'), $can('UPDATE')])->toBe(in_array($table, $tables, true) ? [true, true] : [false, false], "kasir_ops INSERT/UPDATE on {$table}")
                ->and([$can('DELETE'), $can('TRUNCATE')])->toBe([false, false], "kasir_ops DELETE/TRUNCATE on {$table}");
        }
        // pg_read_all_data only selects; the sequences of the written tables need USAGE, and no other one gets it.
        foreach (['backup_runs_id_seq', 'recovery_requests_id_seq', 'ops_events_id_seq'] as $sequence) {
            expect((bool) $this->admin->query("SELECT has_sequence_privilege('{$ops}', 'public.{$sequence}', 'USAGE')")->fetchColumn())->toBeTrue($sequence);
        }
        expect((bool) $this->admin->query("SELECT has_sequence_privilege('{$ops}', 'public.product_code_seq', 'USAGE')")->fetchColumn())->toBeFalse()
            ->and((bool) $this->admin->query("SELECT has_sequence_privilege('{$ops}', 'public.outlets_id_seq', 'USAGE')")->fetchColumn())->toBeFalse();

        $pdo->exec("INSERT INTO backup_runs (uuid, kind) VALUES (gen_random_uuid(), 'manual')");
        $pdo->exec("INSERT INTO ops_events (kind) VALUES ('probe')");
        $pdo->exec('INSERT INTO ops_status (id, last_heartbeat_at) VALUES (1, now())');
        $pdo->exec("UPDATE backup_runs SET status = 'RUNNING'");
        expect(RoleSandbox::sqlState($pdo, 'DELETE FROM backup_runs'))->toBe('42501')
            ->and(RoleSandbox::sqlState($pdo, 'DELETE FROM ops_events'))->toBe('42501');
        // The web app queues runs and reads the worker's status through its ordinary rights.
        $app = $this->sandbox->pdo($this->roles->app);
        $app->exec("INSERT INTO backup_runs (uuid, kind) VALUES (gen_random_uuid(), 'manual')");
        expect($app->query('SELECT count(*) FROM ops_status')->fetchColumn())->toBe(1)
            ->and(RoleSandbox::sqlState($app, 'DELETE FROM backup_runs'))->toBe('42501');
    });

    it('moves strays under the owner, grants kasir_ops its configured tables and is idempotent', function () {
        $r = $this->roles;
        $this->admin->exec('CREATE TABLE dp_ops_probe (id serial PRIMARY KEY, note text)');
        $withProbe = new DatabaseRoles($r->owner, $r->migrator, $r->app, $r->ops, $r->recovery, $r->appDeleteTables, $r->appSequenceUpdate, ['dp_ops_probe', 'dp_missing_table']);
        $acl = fn () => $this->admin->query("SELECT string_agg(relname || ':' || coalesce(relacl::text, '') || ':' || pg_get_userbyid(relowner), ';' ORDER BY relname) FROM pg_class WHERE relname IN ('dp_ops_probe', 'dp_ops_probe_id_seq', 'outlets', 'sales')")->fetchColumn();

        try {
            $this->admin->exec($withProbe->grantsSql());
            $first = $acl();
            $this->admin->exec($withProbe->grantsSql());

            expect($acl())->toBe($first)
                ->and($this->admin->query("SELECT pg_get_userbyid(relowner) FROM pg_class WHERE relname IN ('dp_ops_probe', 'dp_ops_probe_id_seq')")->fetchAll(PDO::FETCH_COLUMN))->toBe([$r->owner, $r->owner]);

            $ops = $this->sandbox->pdo($r->ops);
            $ops->exec("INSERT INTO dp_ops_probe (note) VALUES ('a')");
            $ops->exec("UPDATE dp_ops_probe SET note = 'b'");
            expect(RoleSandbox::sqlState($ops, 'DELETE FROM dp_ops_probe'))->toBe('42501')
                ->and(RoleSandbox::sqlState($ops, "INSERT INTO outlets (code, name) VALUES ('DB3', 'x')"))->toBe('42501');
            $app = $this->sandbox->pdo($r->app);
            $app->exec("INSERT INTO dp_ops_probe (note) VALUES ('c')");
            expect(RoleSandbox::sqlState($app, 'DELETE FROM dp_ops_probe'))->toBe('42501');

            // Dropping the table from the configured list takes the write rights back at the next run.
            $this->admin->exec($r->grantsSql());
            expect(RoleSandbox::sqlState($ops, "INSERT INTO dp_ops_probe (note) VALUES ('d')"))->toBe('42501');
        } finally {
            $this->admin->exec('DROP TABLE IF EXISTS dp_ops_probe');
        }
    });

    it('runs a pending migration on a production database only through kasir:migrate, then regrants', function () {
        $r = $this->roles;
        // The identity row is immutable for everybody but a superuser who switches triggers off for the session.
        $this->admin->exec("SET session_replication_role = replica; DELETE FROM system_identity; INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), 'production'); SET session_replication_role = origin");
        $lockDir = sys_get_temp_dir().'/kasir-lock-'.bin2hex(random_bytes(4));
        config(['backup.shared_lock_path' => $lockDir]);
        ['names' => $names] = MigrationFixtures::write(["Schema::create('dp_probe', function (Blueprint \$table) { \$table->id(); \$table->string('note')->nullable(); });"]);
        app('migrator')->path(MigrationFixtures::lastDirectory());
        $hash = PendingMigrations::hash($names);
        $run = fn (array $options = []) => withSandboxDefault(fn () => Artisan::call('kasir:migrate', ['--expect' => $hash, '--no-interaction' => true] + $options));
        $tableExists = fn () => $this->admin->query("SELECT to_regclass('public.dp_probe') IS NOT NULL")->fetchColumn();
        putenv('KASIR_MIGRATOR_PASSWORD='.$this->sandbox->passwords[$r->migrator]);

        try {
            // Plain migrate is refused on the production identity, even for the owner of the schema.
            $exit = withSandboxDefault(fn () => Artisan::call('migrate', ['--database' => 'dp_ops', '--force' => true]));
            expect($exit)->toBe(1)->and(Artisan::output())->toContain('Use kasir:migrate')->and($tableExists())->toBeFalse();

            // No verified backup: refused before the password is used.
            FakeBackups::bind(false);
            expect($run())->toBe(1)->and(Artisan::output())->toContain('no verified backup')->and($tableExists())->toBeFalse();

            // A held ops.lock (a backup or recovery is running): refused, nothing changes.
            FakeBackups::bind(true);
            mkdir($lockDir, 0775, true);
            $held = fopen($lockDir.'/ops.lock', 'c');
            flock($held, LOCK_EX | LOCK_NB);
            expect($run())->toBe(1)->and(Artisan::output())->toContain('ops.lock is held')->and($tableExists())->toBeFalse();
            flock($held, LOCK_UN);
            fclose($held);

            // Not the migrator role (kasir_app cannot act as the owner): refused at connect.
            putenv('KASIR_MIGRATOR_PASSWORD='.$this->sandbox->passwords[$r->app]);
            config(['kasir.db.migrator_username' => $r->app]);
            expect($run())->toBe(1)->and(Artisan::output())->toContain('Cannot connect')->and($tableExists())->toBeFalse();
            config(['kasir.db.migrator_username' => $r->migrator]);
            putenv('KASIR_MIGRATOR_PASSWORD='.$this->sandbox->passwords[$r->migrator]);

            // Verified backup, free lock, the right role: the migration runs and the grants are applied again.
            expect($run())->toBe(0)->and(Artisan::output())->toContain('Migrated 1')->and($tableExists())->toBeTrue();
        } finally {
            putenv('KASIR_MIGRATOR_PASSWORD');
            $this->admin->exec("SET session_replication_role = replica; DELETE FROM system_identity; INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), 'disposable'); SET session_replication_role = origin");
            MigrationFixtures::cleanup();
        }

        $q = fn (string $sql) => $this->admin->query($sql)->fetchColumn();
        expect($q("SELECT pg_get_userbyid(relowner) FROM pg_class WHERE relname = 'dp_probe'"))->toBe($r->owner)
            ->and($q("SELECT count(*) FROM audit_logs WHERE event = 'schema.migrated'"))->toBe(2)
            ->and($q("SELECT count(*) FROM migrations WHERE migration = '{$names[0]}'"))->toBe(1);
        $app = $this->sandbox->pdo($r->app);
        $app->exec("INSERT INTO dp_probe (note) VALUES ('a')");
        $app->exec("UPDATE dp_probe SET note = 'b'");
        // A new table is never deletable by the app until it is added to the allowlist.
        expect(RoleSandbox::sqlState($app, 'DELETE FROM dp_probe'))->toBe('42501')
            ->and(RoleSandbox::sqlState($app, 'DROP TABLE dp_probe'))->toBe('42501')
            ->and(RoleSandbox::sqlState($this->sandbox->pdo($r->ops), "INSERT INTO dp_probe (note) VALUES ('c')"))->toBe('42501');
    });

    it('prints the bootstrap and grants SQL with kasir:db-roles-sql, with no password in it', function () {
        $this->sandbox->useRoleNames();
        $exit = Artisan::call('kasir:db-roles-sql', ['--database' => $this->sandbox->database]);
        $sql = Artisan::output();

        expect($exit)->toBe(0)
            ->and($sql)->toBe($this->roles->bootstrapSql($this->sandbox->database)."\n".$this->roles->grantsSql())
            ->and($sql)->toContain('\\password '.$this->roles->app)
            ->and($sql)->not->toMatch('/\bPASSWORD\s+\'/i');
        foreach ($this->sandbox->passwords as $password) {
            expect($sql)->not->toContain($password);
        }
        expect(Artisan::call('kasir:db-roles-sql', ['--database' => 'Bad-Name']))->not->toBe(0);
    });

    it('replays the bootstrap and the grants without error (idempotent)', function () {
        $this->admin->exec($this->roles->bootstrapSql($this->sandbox->database));
        $this->admin->exec($this->roles->grantsSql());

        expect(sqlStateAs($this->roles->app, 'TRUNCATE outlets'))->toBe('42501')
            ->and($this->sandbox->pdo($this->roles->app)->query('SELECT count(*) FROM outlets')->fetchColumn())->not->toBeFalse();
    });
});
