<?php

namespace Tests\Support;

use App\Support\Backup\Package;
use App\Support\Ops\DatabaseRoles;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * A world for recovery tests (docs/09 §9): database roles of their own, a migrated template database,
 * and for each test a clone of it under a name that starts with `kasir_w4_`, next to a folder tree for
 * backups, files, the register, locks and the control files. The recovery creates and renames databases
 * named after the live one (`<live>_r_<stamp>`, `<live>_prev_<stamp>`), so every database a test can ever
 * produce starts with its live name and is dropped with it. Only databases and roles made here are dropped.
 */
final class RecoveryWorld
{
    private const PREFIX = 'kasir_w4_';

    public readonly DatabaseRoles $roles;

    /** @var array<string, string> role => password */
    public array $passwords = [];

    public readonly string $template;

    /** @var array<string, mixed> */
    private array $server;

    /** @var array<string, mixed> the connections as the suite had them, put back by release() */
    private array $saved = [];

    private static ?self $shared = null;

    private function __construct(public readonly string $suffix)
    {
        $this->template = self::PREFIX.'tpl_'.$suffix;
        $this->server = config('database.connections.pgsql');
        $c = config('kasir.db');
        $this->roles = new DatabaseRoles(
            owner: 'kasir_w4o_'.$suffix,
            migrator: 'kasir_w4m_'.$suffix,
            app: 'kasir_w4a_'.$suffix,
            ops: 'kasir_w4p_'.$suffix,
            recovery: 'kasir_w4r_'.$suffix,
            appDeleteTables: array_values($c['app_delete_tables']),
            appSequenceUpdate: array_values($c['app_sequence_update']),
            opsWriteTables: array_values($c['ops_write_tables']),
        );
    }

    /** One world per test file: the roles and the migrated template are made once. */
    public static function shared(): self
    {
        return self::$shared ??= self::create();
    }

    public static function destroyShared(): void
    {
        self::$shared?->destroy();
        self::$shared = null;
    }

    private static function create(): self
    {
        $world = new self(bin2hex(random_bytes(4)));
        try {
            $world->admin('postgres')->exec('CREATE DATABASE "'.$world->template.'"');
            $pdo = $world->admin($world->template);
            $pdo->exec($world->roles->bootstrapSql($world->template));
            foreach ($world->roles->logins() as $role) {
                $world->passwords[$role] = bin2hex(random_bytes(12));
                $pdo->exec('ALTER ROLE "'.$role.'" PASSWORD '.$pdo->quote($world->passwords[$role]));
            }

            // The schema is migrated as the suite's superuser, then the grants move everything under the owner.
            config(['database.connections.w4_template' => array_merge($world->server, ['url' => null, 'database' => $world->template])]);
            DB::purge('w4_template');
            Artisan::call('migrate', ['--database' => 'w4_template', '--force' => true, '--no-interaction' => true]);
            DB::purge('w4_template');
            $pdo->exec($world->roles->grantsSql());
            $pdo->exec("INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), 'disposable')");
            $pdo = null; // a template database must have no sessions
        } catch (Throwable $e) {
            $world->destroy();
            throw $e;
        }

        return $world;
    }

    /** The login of the suite's superuser. */
    public function superuser(): string
    {
        return (string) $this->server['username'];
    }

    public function admin(?string $database = null): PDO
    {
        $c = $this->server;

        return new PDO(
            "pgsql:host={$c['host']};port={$c['port']};dbname=".($database ?? 'postgres'),
            $c['username'],
            $c['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** A session of the web app's role on a database, as an admitted request holds one (VS16-A). */
    public function appPdo(string $database): PDO
    {
        $c = $this->server;

        return new PDO(
            "pgsql:host={$c['host']};port={$c['port']};dbname={$database}",
            $this->roles->app,
            $this->passwords[$this->roles->app],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** A Laravel connection config for the suite's superuser on a database (not fenced by CONNECT). */
    public function superuserConnection(string $database): array
    {
        return array_merge($this->server, ['url' => null, 'database' => $database]);
    }

    /** A new live database cloned from the template, with the database-level rights of docs/09 §2. */
    public function liveDatabase(): string
    {
        $name = self::PREFIX.bin2hex(random_bytes(4));
        $pdo = $this->admin();
        $pdo->exec('CREATE DATABASE "'.$name.'" TEMPLATE "'.$this->template.'" OWNER "'.$this->roles->recovery.'"');
        $pdo->exec(sprintf(
            'REVOKE ALL ON DATABASE "%1$s" FROM PUBLIC; GRANT CONNECT ON DATABASE "%1$s" TO "%2$s"; ALTER DATABASE "%1$s" SET statement_timeout = \'30s\'; ALTER DATABASE "%1$s" SET idle_in_transaction_session_timeout = \'60s\';',
            $name,
            implode('", "', $this->roles->logins()),
        ));

        return $name;
    }

    /**
     * Runs this release's pending migrations on a live database as the suite's superuser, then states the
     * grants again, as the template got them (a deploy does the same through kasir:migrate).
     */
    public function migrate(string $live): int
    {
        $this->assertOwn($live);
        config(['database.connections.w4_migrate' => array_merge($this->server, ['url' => null, 'database' => $live])]);
        DB::purge('w4_migrate');
        try {
            $exit = Artisan::call('migrate', ['--database' => 'w4_migrate', '--force' => true, '--no-interaction' => true]);
        } finally {
            DB::purge('w4_migrate');
        }
        $this->admin($live)->exec($this->roles->grantsSql());

        return $exit;
    }

    /** Every database of a test: the live one and the temporary and previous ones a recovery made from it. */
    public function databasesOf(string $live): array
    {
        $this->assertOwn($live);
        $rows = $this->admin()->prepare('SELECT datname FROM pg_database WHERE datname = ? OR datname ~ ? ORDER BY datname');
        $rows->execute([$live, '^'.$live.'_(r|prev)_[0-9]{14}$']);

        return $rows->fetchAll(PDO::FETCH_COLUMN);
    }

    public function dropLive(string $live): void
    {
        $pdo = $this->admin();
        foreach ($this->databasesOf($live) as $database) {
            $pdo->exec('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
        }
    }

    /**
     * Points the application at a live database: the default connection as the app role (the web app of the
     * test), `ops` and `recovery` as their own roles, the role names, and folders under a new root.
     * The RefreshDatabase transaction is dropped first, so every write is a real commit.
     *
     * @return string the root folder
     */
    public function configure(string $live): string
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->assertOwn($live);
        $root = sys_get_temp_dir().'/kasir-w4-'.bin2hex(random_bytes(6));
        foreach (['backups', 'incoming', 'files', 'ledger', 'locks', 'control'] as $dir) {
            mkdir("{$root}/{$dir}", 0700, true);
        }
        $base = array_merge($this->server, ['url' => null]);
        $this->saved = array_map(fn (string $name) => config('database.connections.'.$name), ['pgsql' => 'pgsql', 'ops' => 'ops', 'recovery' => 'recovery']);
        config([
            // The web app of the test is the app role, as in production: a superuser session could not be ended by the recovery.
            'database.connections.pgsql' => array_merge($base, ['database' => $live, 'username' => $this->roles->app, 'password' => $this->passwords[$this->roles->app]]),
            'database.connections.ops' => array_merge($base, ['database' => $live, 'username' => $this->roles->ops, 'password' => $this->passwords[$this->roles->ops]]),
            'database.connections.recovery' => array_merge($base, ['database' => 'postgres', 'username' => $this->roles->recovery, 'password' => $this->passwords[$this->roles->recovery]]),
            'kasir.db.owner_role' => $this->roles->owner,
            'kasir.db.migrator_username' => $this->roles->migrator,
            'kasir.db.app_role' => $this->roles->app,
            'kasir.db.ops_role' => $this->roles->ops,
            'kasir.db.recovery_role' => $this->roles->recovery,
            'backup.backups_path' => "{$root}/backups",
            'backup.incoming_path' => "{$root}/incoming",
            'backup.files_path' => "{$root}/files",
            'backup.ledger_path' => "{$root}/ledger",
            'backup.shared_lock_path' => "{$root}/locks",
            'backup.control_path' => "{$root}/control",
            'backup.lock_wait_seconds' => 5,
            'backup.lock_poll_seconds' => 1,
            'backup.min_free_bytes' => 1024,
            'backup.ops_connection' => 'ops',
        ]);
        DB::purge('pgsql');
        DB::purge('ops');
        DB::purge('recovery');

        return $root;
    }

    /** A read-only look at a database by name, as the suite's superuser, outside the app's connections. */
    public function query(string $database, string $sql, array $params = []): array
    {
        $this->assertOwn($database, derived: true);
        $statement = $this->admin($database)->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function scalar(string $database, string $sql, array $params = []): mixed
    {
        $row = $this->query($database, $sql, $params)[0] ?? null;

        return $row === null ? null : array_values($row)[0];
    }

    /** Puts the connections back, then removes the test's folders and every database made for it. */
    public function release(string $live, string $root): void
    {
        foreach ($this->saved as $name => $config) {
            config(['database.connections.'.$name => $config]);
        }
        foreach (['pgsql', 'ops', 'recovery', 'recovery_target', 'recovery_fence'] as $name) {
            DB::purge($name);
        }
        self::removeTree($root);
        $this->dropLive($live);
    }

    public static function removeTree(string $root): void
    {
        if (str_starts_with($root, sys_get_temp_dir().'/kasir-w4-')) {
            Package::removeTree($root);
        }
    }

    public function destroy(): void
    {
        try {
            $pdo = $this->admin();
            $pdo->exec('DROP DATABASE IF EXISTS "'.$this->template.'" WITH (FORCE)');
            foreach ([$this->roles->migrator, $this->roles->app, $this->roles->ops, $this->roles->recovery, $this->roles->owner] as $role) {
                $pdo->exec('DROP ROLE IF EXISTS "'.$role.'"');
            }
        } catch (Throwable) {
            // Best effort: everything made here has a unique name and touches no other database.
        }
    }

    private function assertOwn(string $name, bool $derived = false): void
    {
        if (preg_match('/^'.self::PREFIX.'[0-9a-f]{8}'.($derived ? '(_(r|prev)_[0-9]{14})?' : '').'$/', $name) !== 1) {
            throw new \InvalidArgumentException("{$name} is not a database of this test world.");
        }
    }
}
