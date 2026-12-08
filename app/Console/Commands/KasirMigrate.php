<?php

namespace App\Console\Commands;

use App\Support\Audit;
use App\Support\Ops\BackupFreshness;
use App\Support\Ops\DatabaseRoles;
use App\Support\Ops\DestructiveGuard;
use App\Support\Ops\MigrationGuard;
use App\Support\Ops\PendingMigrations;
use App\Support\Ops\SystemIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * kasir:migrate (docs/09 §5 step 7): the only way to change a production schema. The operator runs it
 * in a one-off container of the new image and types the migrator password; without --expect it only
 * prints the pending migrations and their hash.
 *
 * Checks, all before any password is asked and all on the default (read-only) connection:
 *  1. --expect equals the hash of the pending migration names;
 *  2. no pending migration holds a destructive statement (MigrationGuard);
 *  3. a verified backup newer than 60 minutes exists (BackupFreshness), unless the database says
 *     `disposable` or has never been migrated (nothing to lose).
 * Then it connects as kasir_migrator with the typed password, requires membership of kasir_owner, runs
 * everything as kasir_owner (`role` start-up option, so a reconnect keeps it), holds the shared
 * ops.lock and a database advisory lock, re-checks the hash under the lock, runs `migrate`, applies
 * DatabaseRoles::grantsSql() and records schema.migrated. The password is never logged or stored.
 */
class KasirMigrate extends Command
{
    private const CONNECTION = 'migrator';

    /** pg_advisory_lock key seed: one kasir:migrate per database at a time. */
    private const ADVISORY_SEED = 'kasir:migrate';

    protected $signature = 'kasir:migrate
        {--expect= : SHA-256 of the pending migration names, printed by a run without it}';

    protected $description = 'Run the pending migrations as the migrator role after the hash, backup and destructive checks (docs/09 §5)';

    /** @var resource|null */
    private $opsLock = null;

    public function handle(PendingMigrations $migrations, MigrationGuard $scanner, SystemIdentity $identity, BackupFreshness $backups): int
    {
        $roles = DatabaseRoles::fromConfig();

        try {
            $pending = $migrations->pending();
            $state = $identity->state(fresh: true);
            $everMigrated = $identity->hasBeenMigrated();
        } catch (Throwable $e) {
            $this->error('The database cannot be read: '.class_basename($e).'.');

            return self::FAILURE;
        }
        if ($pending === []) {
            $this->info('Nothing to migrate.');

            return self::SUCCESS;
        }

        $names = array_keys($pending);
        sort($names, SORT_STRING);
        $hash = PendingMigrations::hash($names);
        $this->line('Pending migrations ('.count($names).'):');
        foreach ($names as $name) {
            $this->line("  {$name}");
        }
        $this->line("Hash: {$hash}");
        $findings = $scanner->scan(array_values($pending));

        $expect = strtolower(trim((string) $this->option('expect')));
        if ($expect === '') {
            $this->warn('Dry run: nothing changed. Run again with --expect='.$hash.' to migrate.');

            return self::FAILURE;
        }
        if (! hash_equals($hash, $expect)) {
            $this->error('Refused: --expect does not match the pending migrations. Compare it with the hash of the release pull request.');

            return self::FAILURE;
        }
        if ($findings !== []) {
            $this->error('Refused: a pending migration is destructive (docs/09 §5.1).');
            foreach ($findings as $f) {
                $this->line('  '.basename($f['file']).':'.$f['line'].'  '.$f['detail']);
            }

            return self::FAILURE;
        }

        $minutes = (int) config('kasir.db.migration_backup_max_minutes', 60);
        if ($state === SystemIdentity::DISPOSABLE) {
            $this->warn('Disposable database: the backup check is skipped.');
        } elseif (! $everMigrated) {
            $this->warn('The database has never been migrated and holds no data: the backup check is skipped.');
        } elseif (! $backups->hasVerifiedBackupWithin($minutes)) {
            $this->error("Refused: no verified backup newer than {$minutes} minutes exists. Make one from Backup & Pemulihan first.");

            return self::FAILURE;
        }

        $password = $this->migratorPassword();
        if ($password === null) {
            $this->error('Refused: no migrator password. Type it when asked; without a terminal only KASIR_MIGRATOR_PASSWORD (tests) is read.');

            return self::FAILURE;
        }

        try {
            return $this->migrate($migrations, $roles, $password, $names, $hash);
        } finally {
            $this->releaseLocks();
            DB::purge(self::CONNECTION);
            config(['database.connections.'.self::CONNECTION => null]);
        }
    }

    /** @param  list<string>  $names */
    private function migrate(PendingMigrations $migrations, DatabaseRoles $roles, string $password, array $names, string $hash): int
    {
        $base = config('database.connections.'.config('database.default'));
        config(['database.connections.'.self::CONNECTION => array_merge($base, [
            'url' => null,
            'username' => $roles->migrator,
            'password' => $password,
            'server_options' => [...($base['server_options'] ?? []), 'role' => $roles->owner],
        ])]);
        DB::purge(self::CONNECTION);
        $db = DB::connection(self::CONNECTION);

        try {
            $who = $db->selectOne("SELECT session_user AS login, current_user AS acting, pg_has_role(session_user, ?::name, 'MEMBER') AS member", [$roles->owner]);
        } catch (Throwable $e) {
            $this->error("Cannot connect as {$roles->migrator} acting as {$roles->owner} (".class_basename($e).'). Check the password and that the role is a member of the owner role.');

            return self::FAILURE;
        }
        if ($who->login !== $roles->migrator || $who->acting !== $roles->owner || ! $who->member) {
            $this->error("Refused: the connection must be {$roles->migrator}, a member of {$roles->owner}, acting as {$roles->owner}.");

            return self::FAILURE;
        }

        if (! $this->takeOpsLock()) {
            $this->error('Refused: ops.lock is held, so a backup or recovery is running. Wait for it to end and run again.');

            return self::FAILURE;
        }
        if (! $db->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [self::ADVISORY_SEED])->ok) {
            $this->error('Refused: another kasir:migrate holds the database lock.');

            return self::FAILURE;
        }

        // The pending set is read again under the locks: it must still be the one the operator approved.
        $now = array_keys($migrations->pending(self::CONNECTION));
        if (PendingMigrations::hash($now) !== $hash) {
            $this->error('Refused: the pending migrations changed since the hash was computed. Run again without --expect.');

            return self::FAILURE;
        }

        $exit = DestructiveGuard::allowingMigrate(fn () => $this->call('migrate', ['--database' => self::CONNECTION, '--force' => true]));
        if ($exit !== self::SUCCESS) {
            $this->error('The migration failed; each migration runs in its own transaction, so the failed one left nothing behind. Fix forward with a new migration.');

            return self::FAILURE;
        }

        try {
            $db->unprepared($roles->grantsSql());
            DB::usingConnection(self::CONNECTION, fn () => Audit::record('schema.migrated', null, ['migrations' => $names, 'hash' => $hash], 'schema'));
        } catch (Throwable $e) {
            $this->error('The migrations ran but the grants or the audit entry failed ('.class_basename($e).'). Run kasir:db-roles-sql grants as the owner and record schema.migrated by hand.');

            return self::FAILURE;
        }

        $this->info('Migrated '.count($names)." migration(s). Hash: {$hash}");

        return self::SUCCESS;
    }

    /** Typed with a hidden prompt; only a run without a terminal reads KASIR_MIGRATOR_PASSWORD (tests). */
    private function migratorPassword(): ?string
    {
        if ($this->input->isInteractive()) {
            $typed = (string) $this->secret('Password of the migrator role');

            return $typed === '' ? null : $typed;
        }
        $env = getenv('KASIR_MIGRATOR_PASSWORD');

        return is_string($env) && $env !== '' ? $env : null;
    }

    /** The exclusive, non-waiting flock on the shared ops.lock (docs/09 §6.3), released in releaseLocks(). */
    private function takeOpsLock(): bool
    {
        $dir = (string) config('backup.shared_lock_path', storage_path('app/locks'));
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }
        $handle = @fopen($dir.'/ops.lock', 'c');
        if ($handle === false) {
            return false;
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->opsLock = $handle;

        return true;
    }

    private function releaseLocks(): void
    {
        try {
            DB::connection(self::CONNECTION)->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [self::ADVISORY_SEED]);
        } catch (Throwable) {
            // The session ends with the command; a lost connection drops the lock with it.
        }
        if (is_resource($this->opsLock)) {
            flock($this->opsLock, LOCK_UN);
            fclose($this->opsLock);
        }
        $this->opsLock = null;
    }
}
