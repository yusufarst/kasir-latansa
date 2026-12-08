<?php

namespace Tests\Support;

use App\Support\Ops\DatabaseRoles;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * A throwaway database with its own database roles (docs/09 §2) on the cluster the tests already use.
 * Roles are cluster-wide, so the names carry a random suffix; only the database and roles created here
 * are ever dropped. The suite's superuser creates everything and plays the operator who runs the
 * bootstrap SQL; passwords are set (random, never printed) so the same code passes where the server
 * checks them (CI uses scram) and where it trusts local connections.
 */
final class RoleSandbox
{
    public readonly string $database;

    public readonly DatabaseRoles $roles;

    /** @var array<string, string> role => password */
    public array $passwords = [];

    /** @var list<string> */
    private array $registered = [];

    private static ?self $shared = null;

    /** @var array<string, mixed> the suite's superuser connection, kept so destroy() works in afterAll without the app */
    private array $server;

    private function __construct(public readonly string $suffix)
    {
        $this->database = 'kasir_roles_'.$suffix;
        $this->server = config('database.connections.pgsql');
        $c = config('kasir.db');
        $this->roles = new DatabaseRoles(
            owner: 'kasir_owner_'.$suffix,
            migrator: 'kasir_migrator_'.$suffix,
            app: 'kasir_app_'.$suffix,
            ops: 'kasir_ops_'.$suffix,
            recovery: 'kasir_recovery_'.$suffix,
            appDeleteTables: array_values($c['app_delete_tables']),
            appSequenceUpdate: array_values($c['app_sequence_update']),
            opsWriteTables: array_values($c['ops_write_tables']),
        );
    }

    /** One sandbox for a whole test file: created on first use, dropped by destroyShared() in afterAll. */
    public static function shared(): self
    {
        return self::$shared ??= self::create();
    }

    public static function destroyShared(): void
    {
        self::$shared?->destroy();
        self::$shared = null;
    }

    /** Creates the database, runs the bootstrap SQL as the superuser and gives every login role a random password. */
    public static function create(): self
    {
        $sandbox = new self(bin2hex(random_bytes(4)));
        try {
            $sandbox->admin('postgres')->exec('CREATE DATABASE "'.$sandbox->database.'"');
            $pdo = $sandbox->admin($sandbox->database);
            $pdo->exec($sandbox->roles->bootstrapSql($sandbox->database));
            foreach ($sandbox->roles->logins() as $role) {
                $sandbox->passwords[$role] = bin2hex(random_bytes(12));
                $pdo->exec('ALTER ROLE "'.$role.'" PASSWORD '.$pdo->quote($sandbox->passwords[$role]));
            }
        } catch (Throwable $e) {
            $sandbox->destroy();
            throw $e;
        }

        return $sandbox;
    }

    /** The suite's superuser on the given database of the cluster. */
    public function admin(?string $database = null): PDO
    {
        $c = $this->server;

        return new PDO(
            "pgsql:host={$c['host']};port={$c['port']};dbname=".($database ?? $this->database),
            $c['username'],
            $c['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** A plain PDO as the given sandbox role. */
    public function pdo(string $role): PDO
    {
        $c = $this->server;

        return new PDO(
            "pgsql:host={$c['host']};port={$c['port']};dbname={$this->database}",
            $role,
            $this->passwords[$role] ?? throw new RuntimeException("No password for {$role}."),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** Points config('kasir.db') at the sandbox role names. */
    public function useRoleNames(): void
    {
        config([
            'kasir.db.owner_role' => $this->roles->owner,
            'kasir.db.migrator_username' => $this->roles->migrator,
            'kasir.db.app_role' => $this->roles->app,
            'kasir.db.ops_role' => $this->roles->ops,
            'kasir.db.recovery_role' => $this->roles->recovery,
        ]);
    }

    /** Registers a Laravel connection `$name` that logs in as `$role` to the sandbox database. */
    public function connection(string $name, string $role): string
    {
        config(["database.connections.{$name}" => array_merge(config('database.connections.pgsql'), [
            'url' => null,
            'database' => $this->database,
            'username' => $role,
            'password' => $this->passwords[$role],
        ])]);
        $this->registered[] = $name;

        return $name;
    }

    /** The SQLSTATE a statement fails with as `$pdo`, or null when it succeeds. */
    public static function sqlState(PDO $pdo, string $sql): ?string
    {
        try {
            $pdo->exec($sql);

            return null;
        } catch (\PDOException $e) {
            return (string) ($e->errorInfo[0] ?? $e->getCode());
        }
    }

    /** Drops the sandbox database and the roles created for it, and nothing else. */
    public function destroy(): void
    {
        try {
            foreach ($this->registered as $name) {
                DB::purge($name);
            }
        } catch (Throwable) {
            // afterAll runs without the application; its connections died with it.
        }
        $this->registered = [];
        try {
            $pdo = $this->admin('postgres');
            $pdo->exec('DROP DATABASE IF EXISTS "'.$this->database.'" WITH (FORCE)');
            foreach ([$this->roles->migrator, $this->roles->app, $this->roles->ops, $this->roles->recovery, $this->roles->owner] as $role) {
                $pdo->exec('DROP ROLE IF EXISTS "'.$role.'"');
            }
        } catch (Throwable) {
            // Best effort: a leftover has a unique suffix and never touches another database.
        }
    }
}
