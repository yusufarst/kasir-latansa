<?php

namespace App\Support\Backup\Recovery;

use App\Models\BackupRun;
use App\Models\BackupUpload;
use App\Models\OpsEvent;
use App\Models\RecoveryRequest;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Backup\BackupEngine;
use App\Support\Backup\BackupFailure;
use App\Support\Backup\BackupFiles;
use App\Support\Backup\BackupQueue;
use App\Support\Backup\OpsLock;
use App\Support\Backup\OpsWorker;
use App\Support\Backup\Package;
use App\Support\Backup\PackageException;
use App\Support\Backup\Pg;
use App\Support\Backup\Uploads;
use App\Support\Ops\DatabaseRoles;
use App\Support\Ops\DestructiveGuard;
use App\Support\Ops\PendingMigrations;
use App\Support\Ops\SystemIdentity;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The recovery half of the ops worker (docs/09 §9, §9.1). One request at a time, every step under the
 * shared ops.lock, every step an ops event:
 *
 *  - QUEUED  -> validation: the sealed key is opened in this process, the package is decrypted and every
 *               checksum verified, the schema and instance are checked, the contents and what would be
 *               lost are summarised -> VALIDATED (waits for the Owner).
 *  - CONFIRMED -> a restore drill (temporary database and folder, then removed) or a recovery:
 *               maintenance on, a verified pre-recovery backup, extraction into `.restore-<ts>/`, pg_restore
 *               into a new database, validation, numbering reconciliation, the switch (rename, keeping the
 *               previous database), the files swap, verification, maintenance off.
 *
 * Failure policy. Before the switch the live database and files are never touched: the temporary database
 * and folder are removed, maintenance is switched off once the live database answers and still has its
 * own identity. During or after the switch every move is undone (files, then the two renames), and
 * maintenance is switched off only when the live database is verified again. When that cannot be shown
 * (a rename that cannot be undone, a live database that does not answer) maintenance STAYS ON with the
 * state `attention` and a message for the operator: a wrong "all clear" is worse than a locked app.
 * The Owner's code lives only in this process (the sealed key is cleared as the run starts) and is wiped
 * when the request ends.
 */
final class RecoveryWorker
{
    private const ACTIVE_BEFORE_RUN = [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATING, RecoveryRequest::VALIDATED];

    private readonly RecoverySeal $seal;

    private ?RecoveryDatabase $database = null;

    private ?DatabaseRoles $roles = null;

    /** @var array<string, mixed> the control file as this run last wrote it */
    private array $control = [];

    private float $lastSweep = 0.0;

    public function __construct(private readonly OpsWorker $ops, private readonly BackupEngine $engine = new BackupEngine, ?RecoverySeal $seal = null)
    {
        $this->seal = $seal ?? new RecoverySeal;
    }

    public function seal(): RecoverySeal
    {
        return $this->seal;
    }

    /**
     * One iteration: publish the seal key, expire and recover, then validate or run the next request.
     *
     * @return list<string> what happened, for the command's output
     */
    public function process(): array
    {
        $notes = [];
        $this->seal->publish();
        $this->roles = DatabaseRoles::fromConfig();
        $this->database = new RecoveryDatabase($this->roles, (string) config('backup.recovery.connection'), $this->connection());

        $this->expire();
        array_push($notes, ...$this->recoverInterrupted());
        $this->sweepUploads();
        $this->tidyControl();

        while (($request = $this->claim()) !== null) {
            $notes[] = $request->status === RecoveryRequest::VALIDATING ? $this->validate($request) : $this->execute($request);
        }

        return $notes;
    }

    // -- the queue ---------------------------------------------------------------------------------

    /** A request nobody confirmed in time expires, and its sealed key goes with it. */
    private function expire(): void
    {
        DB::connection($this->connection())->update(
            "UPDATE recovery_requests SET status = 'EXPIRED', sealed_key = NULL, finished_at = now() WHERE status IN ('QUEUED', 'VALIDATED') AND expires_at < now()",
        );
    }

    /** CONFIRMED first (the Owner is waiting at the maintenance page), then QUEUED. */
    private function claim(): ?RecoveryRequest
    {
        $connection = $this->connection();

        return DB::connection($connection)->transaction(function () use ($connection) {
            $request = RecoveryRequest::on($connection)->whereIn('status', [RecoveryRequest::CONFIRMED, RecoveryRequest::QUEUED])
                ->orderByRaw("CASE status WHEN 'CONFIRMED' THEN 0 ELSE 1 END")->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($request === null) {
                return null;
            }
            $next = $request->status === RecoveryRequest::CONFIRMED ? RecoveryRequest::RUNNING : RecoveryRequest::VALIDATING;
            $request->newQuery()->whereKey($request->id)->update(['status' => $next, 'started_at' => DB::raw('coalesce(started_at, now())')]);

            return $request->refresh();
        });
    }

    // -- validation (docs/09 §9 steps 2 and 3) -------------------------------------------------------

    private function validate(RecoveryRequest $request): string
    {
        $connection = $this->connection();
        OpsEvent::record($connection, 'recovery.validating', null, ['request' => $request->uuid, 'mode' => $request->mode]);
        $lock = null;
        $pair = null;
        try {
            $lock = $this->takeLock($request);
            $pair = $this->openKey($request);
            ['path' => $path, 'header' => $header] = $this->source($request);
            $this->checkHeader($header);
            $manifest = $this->verifyPackage($path, $pair);
            $summary = $this->summary($header, $manifest, (int) filesize($path));
            if (! $summary['disk']['ok']) {
                throw new RecoveryFailure(RecoveryFailure::DISK_LOW, sprintf('Free %d bytes, needed %d bytes', $summary['disk']['free_bytes'], $summary['disk']['needed_bytes']));
            }
            $changed = DB::connection($connection)->update(
                "UPDATE recovery_requests SET status = 'VALIDATED', summary = ?::jsonb, key_id = ?, validated_at = now(), expires_at = now() + make_interval(mins => ?) WHERE id = ? AND status = 'VALIDATING'",
                [json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), (string) ($header['key_id'] ?? ''), (int) config('backup.recovery.request_ttl_minutes'), $request->id],
            );
            OpsEvent::record($connection, 'recovery.validated', null, ['request' => $request->uuid, 'applied' => $changed === 1]);

            return "recovery {$request->uuid}: validated";
        } catch (Throwable $e) {
            return $this->failRequest($request, $e);
        } finally {
            if ($pair !== null) {
                sodium_memzero($pair);
            }
            $lock?->release();
        }
    }

    /** Magic, format and app were read already; the schema and instance are checked before anything is decrypted. */
    private function checkHeader(array $header): void
    {
        $schema = (string) ($header['schema_version'] ?? '');
        $known = array_keys(app('migrator')->getMigrationFiles([...app('migrator')->paths(), database_path('migrations')]));
        if ($schema === '' || ! in_array($schema, $known, true)) {
            throw new RecoveryFailure(RecoveryFailure::SCHEMA_NEWER, "schema {$schema}");
        }
        $identity = app(SystemIdentity::class);
        $live = $identity->row($this->connection(), true);
        $instance = (string) ($header['instance_id'] ?? '');
        if ($live === null || $instance === '') {
            throw new RecoveryFailure(RecoveryFailure::INSTANCE_MISMATCH, 'no identity');
        }
        if (! hash_equals((string) $live->instance_id, $instance) && $identity->hasSales($this->connection())) {
            throw new RecoveryFailure(RecoveryFailure::INSTANCE_MISMATCH, 'another instance and the target has sales');
        }
    }

    /**
     * What the Owner sees before confirming (docs/09 §9 step 3): the package, its counts, the last number
     * per outlet, and what the live database holds that the package does not.
     *
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function summary(array $header, array $manifest, int $fileSize): array
    {
        $info = (array) ($manifest['info'] ?? []);
        $created = (string) ($header['created_at'] ?? '');
        $plain = 0;
        foreach ((array) ($manifest['members'] ?? []) as $member) {
            $plain += (int) ($member['size'] ?? 0);
        }
        $needed = (int) ceil((float) config('backup.recovery.disk_factor') * $plain);
        $free = BackupEngine::freeBytes($this->filesRoot());
        $db = DB::connection($this->connection());
        $lost = ['since' => $created];
        foreach (['sales' => 'created_at', 'sale_returns' => 'created_at', 'stock_documents' => 'created_at', 'cash_movements' => 'created_at', 'audit_logs' => 'occurred_at'] as $table => $column) {
            // Inclusive: the package time has one-second resolution and the dump is read a moment after it, so a row of that
            // second may or may not be inside. Counting it can only over-report what is lost, never hide it.
            $lost[$table] = (int) $db->selectOne("SELECT count(*) AS n FROM {$table} WHERE {$column} >= ?", [$created])->n;
        }

        return [
            'package' => [
                'created_at' => $created,
                'kind' => (string) ($header['kind'] ?? ''),
                'size' => $fileSize,
                'key_id' => (string) ($header['key_id'] ?? ''),
                'app_version' => (string) ($header['app_version'] ?? ''),
                'schema_version' => (string) ($header['schema_version'] ?? ''),
                'pg_version' => (string) ($header['pg_version'] ?? ''),
                'same_instance' => $this->sameInstance($header),
            ],
            'counts' => (array) ($info['counts'] ?? []),
            'last_numbers' => (array) ($info['numbering'] ?? []),
            'files' => (array) ($info['files'] ?? ['count' => 0, 'bytes' => 0]),
            'ledger' => (string) ($info['ledger'] ?? 'missing'),
            'plain_bytes' => $plain,
            'disk' => ['needed_bytes' => $needed, 'free_bytes' => $free === null ? 0 : (int) $free, 'ok' => $free !== null && $free >= $needed],
            'lost' => $lost,
        ];
    }

    private function sameInstance(array $header): bool
    {
        $live = app(SystemIdentity::class)->row($this->connection());

        return $live !== null && hash_equals((string) $live->instance_id, (string) ($header['instance_id'] ?? ''));
    }

    // -- a drill or a recovery (docs/09 §9 steps 4-13, §9.1) ------------------------------------------

    private function execute(RecoveryRequest $request): string
    {
        $connection = $this->connection();
        $restore = $request->mode === 'restore';
        $stamp = gmdate('YmdHis');
        $db = $this->db();
        $root = $this->filesRoot();
        $names = [
            'live_db' => $db->live(), 'temp_db' => $db->tempName($stamp), 'prev_db' => $db->prevName($stamp),
            'restore_dir' => "{$root}/.restore-{$stamp}", 'prev_dir' => "{$root}/.prev-{$stamp}",
            'live_instance' => (string) (app(SystemIdentity::class)->row($connection, true)?->instance_id ?? ''),
        ];
        $this->control = [];
        DB::connection($connection)->update('UPDATE recovery_requests SET result = ?::jsonb WHERE id = ?', [json_encode(['names' => $names], JSON_THROW_ON_ERROR), $request->id]);
        OpsEvent::record($connection, 'recovery.started', null, ['request' => $request->uuid, 'mode' => $request->mode]);

        $lock = null;
        $pair = null;
        $phase = 'start';
        $switched = false;
        $result = ['names' => $names, 'checks' => []];
        try {
            $lock = $this->takeLock($request);
            $pair = $this->openKey($request);
            // The key now lives only in this process: nothing sealed stays in the database, so neither the
            // pre-recovery backup nor the previous database ever holds it.
            DB::connection($connection)->update('UPDATE recovery_requests SET sealed_key = NULL WHERE id = ?', [$request->id]);
            ['path' => $path, 'header' => $header] = $this->source($request);
            $this->checkHeader($header);
            $this->checkDisk($request);

            if ($restore) {
                $this->controlStart($request, $names);
                $this->step($request, 'lock');
                $this->step($request, 'backup');
                $result['pre_backup'] = $this->preRecoveryBackup($request, $lock);
            }

            $this->step($request, 'extract');
            $phase = 'extract';
            $manifest = $this->extract($path, $pair, $names['restore_dir']);

            $this->step($request, 'restore');
            $phase = 'restore';
            $db->createTemp($names['temp_db']);
            $db->copySettings($names['temp_db']);
            $db->restore($names['temp_db'], $names['restore_dir'].'/'.Package::DB_DUMP, fn () => $this->tick());
            $target = $db->target($names['temp_db']);
            $this->migrateForward($target);
            $this->normalize($target, $names['temp_db']);

            $this->step($request, 'validate');
            $phase = 'validate';
            $result['checks'] = $this->validateRestored($target, $names, $header);

            $this->step($request, 'numbering');
            $phase = 'numbering';
            $result['numbering'] = $this->reconcileNumbering($target);

            if (! $restore) {
                $result['summary'] = ['counts' => (array) ($manifest['info']['counts'] ?? [])];

                return $this->finishDrill($request, $result, $header);
            }

            $db->lockDown($names['temp_db']);
            $this->step($request, 'switch');
            $phase = 'switch';
            $this->controlPatch(['phase' => 'switching']);
            $this->switchOver($names);
            $switched = true;
            $this->controlPatch(['phase' => 'files']);
            $this->swapFiles($names);

            $this->step($request, 'verify');
            $phase = 'verify';
            $result['checks'] = [...$result['checks'], ...$this->verifyLive($names, $header)];
            $result['carried'] = $this->carryBookkeeping($names);

            return $this->finishRestore($request, $result, $header, $names);
        } catch (Throwable $e) {
            return $this->abort($request, $e, $names, $phase, $switched, $restore);
        } finally {
            if ($pair !== null) {
                sodium_memzero($pair);
            }
            $this->db()->forgetTarget();
            $lock?->release();
        }
    }

    /** Free space on the files volume must hold 2.5 times the decrypted package (docs/09 §9 step 5). */
    private function checkDisk(RecoveryRequest $request): void
    {
        $need = (int) ($request->summary['disk']['needed_bytes'] ?? 0);
        $free = BackupEngine::freeBytes($this->filesRoot());
        if ($free === null || $free < $need) {
            throw new RecoveryFailure(RecoveryFailure::DISK_LOW, sprintf('Free %s bytes, needed %d bytes', $free === null ? 'unknown' : (string) (int) $free, $need));
        }
    }

    /** A verified backup of the live data and files, made while this request holds ops.lock. */
    private function preRecoveryBackup(RecoveryRequest $request, OpsLock $lock): array
    {
        $run = BackupQueue::push('pre-recovery', $request->requested_by, $this->connection());
        $run = $this->engine->run($run, fn () => $this->tick(), $lock);
        if ($run->status !== BackupRun::VERIFIED) {
            throw new RecoveryFailure(RecoveryFailure::PRE_BACKUP_FAILED, (string) $run->failure_reason);
        }

        return ['uuid' => $run->uuid, 'file_name' => $run->file_name, 'size' => $run->size];
    }

    /**
     * Decrypts and extracts into `.restore-<ts>/` on the files volume: db.dump, files/ and the register copy.
     *
     * @return array<string, mixed> the manifest
     */
    private function extract(string $path, string $pair, string $dir): array
    {
        try {
            return Package::extract($path, $pair, $dir, (int) config('backup.recovery.max_plain_bytes'));
        } catch (PackageException $e) {
            throw $this->packageFailure($e);
        }
    }

    private function verifyPackage(string $path, string $pair): array
    {
        try {
            return Package::verify($path, $pair, (int) config('backup.recovery.max_plain_bytes'));
        } catch (PackageException $e) {
            throw $this->packageFailure($e);
        }
    }

    private function packageFailure(PackageException $e): RecoveryFailure
    {
        return $e->reason === PackageException::KEY_MISMATCH
            ? new RecoveryFailure(RecoveryFailure::CODE_INVALID, $e->reason)
            : new RecoveryFailure(RecoveryFailure::PACKAGE_INVALID, $e->userMessage(), $e->userMessage());
    }

    /** Migrates an older restored database forward with this release's migrations (docs/09 §9 step 8). */
    private function migrateForward(string $target): void
    {
        if (app(PendingMigrations::class)->pending($target) === []) {
            return;
        }
        $exit = DestructiveGuard::allowingMigrate(fn () => Artisan::call('migrate', ['--database' => $target, '--force' => true]));
        if ($exit !== 0) {
            throw new RecoveryFailure(RecoveryFailure::RESTORE_FAILED, 'forward migration failed');
        }
    }

    /**
     * What the dump cannot carry: requests of the old database that were still active must not block the
     * new one (their keys are dead), the schema's rights are stated again, and the database gets the
     * live database's access rules.
     */
    private function normalize(string $target, string $database): void
    {
        $restored = DB::connection($target);
        $restored->update("UPDATE recovery_requests SET status = 'EXPIRED', sealed_key = NULL, finished_at = now() WHERE status IN ('QUEUED', 'VALIDATING', 'VALIDATED', 'CONFIRMED', 'RUNNING')");
        $roles = $this->roles();
        [$app, $ops, $recovery] = [$roles->app, $roles->ops, $roles->recovery];
        $restored->unprepared('REVOKE ALL ON SCHEMA public FROM PUBLIC; GRANT USAGE ON SCHEMA public TO "'.$app.'", "'.$ops.'", "'.$recovery.'"');
        $restored->unprepared($roles->grantsSql());
        $this->db()->lockDown($database);
        $this->db()->copySettings($database);
    }

    /**
     * docs/09 §9 step 9. Every check must pass.
     *
     * @param  array<string, mixed>  $header
     * @return list<array{id: string, ok: bool, detail: string}>
     */
    private function validateRestored(string $target, array $names, array $header): array
    {
        $checks = [$this->integrity($target, $names['restore_dir'].'/files')];
        $db = DB::connection($target);
        $identity = $db->selectOne('SELECT app, instance_id FROM system_identity LIMIT 1');
        $checks[] = [
            'id' => 'IDENTITY',
            'ok' => $identity !== null && $identity->app === SystemIdentity::APP && hash_equals((string) $identity->instance_id, (string) ($header['instance_id'] ?? '')),
            'detail' => 'system_identity of the restored database',
        ];
        $checks[] = ['id' => 'SCHEMA', 'ok' => app(PendingMigrations::class)->pending($target) === [], 'detail' => 'every migration of this release has run'];
        $checks[] = $this->grantsCheck($db, (string) $db->selectOne('SELECT current_database() AS name')->name);
        foreach ($checks as $check) {
            if (! $check['ok']) {
                throw new RecoveryFailure(RecoveryFailure::VALIDATION_FAILED, $check['id'].': '.$check['detail']);
            }
        }

        return $checks;
    }

    /** kasir:integrity against a connection (ledger, balances, costing, documents, shifts, photos). */
    private function integrity(string $connection, string $files): array
    {
        $code = Artisan::call('kasir:integrity', ['--json' => true, '--db-url' => $this->db()->url($connection), '--files' => $files]);
        $out = json_decode(trim(Artisan::output()), true);
        DB::purge('integrity');
        $failed = is_array($out) ? array_column(array_filter((array) ($out['checks'] ?? []), fn ($c) => ! $c['ok']), 'id') : ['unreadable'];

        return ['id' => 'INTEGRITY', 'ok' => $code === 0 && $failed === [], 'detail' => $failed === [] ? 'kasir:integrity passes' : 'failed: '.implode(', ', $failed)];
    }

    /** The app role keeps its rights after a restore: it reads and writes business tables, never deletes them. */
    private function grantsCheck(ConnectionInterface $db, string $database): array
    {
        $app = $this->roles()->app;
        if ($db->selectOne('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [$app]) === null) {
            return ['id' => 'GRANTS', 'ok' => true, 'detail' => "role {$app} does not exist on this server: not checked"];
        }
        $r = $db->selectOne(
            "SELECT has_table_privilege(?, 'public.sales', 'SELECT, INSERT, UPDATE') AS rw, has_table_privilege(?, 'public.sales', 'DELETE') AS del, has_database_privilege(?, ?, 'CONNECT') AS connect",
            [$app, $app, $app, $database],
        );

        return ['id' => 'GRANTS', 'ok' => $r->rw && ! $r->del && $r->connect, 'detail' => "rights of {$app}"];
    }

    /**
     * Floors from the restored counters, the live counters and the register (docs/09 §8).
     *
     * @return array<string, mixed>
     */
    private function reconcileNumbering(string $target): array
    {
        $live = null;
        try {
            $live = DB::connection($this->connection());
            $live->selectOne('SELECT 1');
        } catch (Throwable) {
            $live = null;
        }

        return (new NumberingReconciler)->reconcile(DB::connection($target), $live);
    }

    // -- the switch (docs/09 §9 step 11) --------------------------------------------------------------

    /**
     * No new connection, every other session ended, then live -> previous and temporary -> live. If the
     * second rename fails the first is undone at once.
     *
     * @param  array<string, string>  $names
     */
    private function switchOver(array $names): void
    {
        $db = $this->db();
        [$live, $temp, $prev] = [$names['live_db'], $names['temp_db'], $names['prev_db']];
        try {
            $db->allowConnections($live, false);
            DB::purge($this->connection()); // this worker's own sessions on the live database
            // A database cannot be renamed while anything is connected to it: not the live one (ended below) and
            // not the restored one that is about to become live, where this worker's own session must go first.
            $db->forgetTarget();
            $db->allowConnections($temp, false);
            $db->terminateSessions($temp);
            $renamed = false;
            for ($attempt = 1; $attempt <= (int) config('backup.recovery.switch_attempts'); $attempt++) {
                $db->terminateSessions($live);
                try {
                    $db->rename($live, $prev);
                    $renamed = true;
                    break;
                } catch (Throwable $e) {
                    if ($this->sqlState($e) !== '55006') { // object_in_use: a session slipped in, end it again
                        throw $e;
                    }
                    usleep(500_000);
                }
            }
            if (! $renamed) {
                throw new RecoveryFailure(RecoveryFailure::SWITCH_FAILED, 'the live sessions did not end');
            }
            try {
                $db->rename($temp, $live);
            } catch (Throwable $e) {
                $db->rename($prev, $live);
                throw $e;
            }
        } catch (Throwable $e) {
            try {
                $db->allowConnections($live, true);
            } catch (Throwable) {
                // the verification after the failure reports a live database that does not answer
            }

            throw $e instanceof RecoveryFailure ? $e : new RecoveryFailure(RecoveryFailure::SWITCH_FAILED, Pg::sanitize(class_basename($e).': '.$e->getMessage()));
        }
        $db->allowConnections($live, true);
        $db->allowConnections($prev, true);
    }

    /**
     * The live set moves to `.prev-<ts>/` and the restored set takes its place. Each entry moves with one
     * rename inside the files volume; if one fails the ones already moved are moved back.
     *
     * @param  array<string, string>  $names
     */
    private function swapFiles(array $names): void
    {
        $root = $this->filesRoot();
        $restored = $names['restore_dir'].'/files';
        $moved = [];
        try {
            if (! is_dir($names['prev_dir']) && ! mkdir($names['prev_dir'], 0700, true)) {
                throw new \RuntimeException('Cannot create the previous files folder');
            }
            foreach (self::entries($root) as $entry) {
                $this->move("{$root}/{$entry}", "{$names['prev_dir']}/{$entry}", $moved);
            }
            foreach (is_dir($restored) ? self::entries($restored) : [] as $entry) {
                $this->move("{$restored}/{$entry}", "{$root}/{$entry}", $moved);
            }
        } catch (Throwable $e) {
            foreach (array_reverse($moved) as [$from, $to]) {
                @rename($to, $from);
            }
            @rmdir($names['prev_dir']);

            throw new RecoveryFailure(RecoveryFailure::SWITCH_FAILED, 'files: '.Pg::sanitize($e->getMessage()));
        }
    }

    /**
     * Undoes the files swap and the two renames after the switch went wrong. Returns whether the previous
     * live database and files are back.
     *
     * @param  array<string, string>  $names
     */
    private function undoSwitch(array $names): bool
    {
        $db = $this->db();
        $ok = true;
        try {
            $this->restoreFiles($names);
        } catch (Throwable) {
            $ok = false;
        }
        try {
            if ($db->exists($names['prev_db'])) {
                DB::purge($this->connection());
                if ($db->exists($names['live_db'])) {
                    $db->allowConnections($names['live_db'], false);
                    $db->terminateSessions($names['live_db']);
                    $db->rename($names['live_db'], $names['temp_db']);
                }
                $db->rename($names['prev_db'], $names['live_db']);
                $db->allowConnections($names['live_db'], true);
            }
        } catch (Throwable) {
            $ok = false;
        }

        return $ok;
    }

    /** Moves the restored set back under `.restore-<ts>/files` and the previous set back into place. */
    private function restoreFiles(array $names): void
    {
        $root = $this->filesRoot();
        if (! is_dir($names['prev_dir'])) {
            return;
        }
        $parked = $names['restore_dir'].'/files';
        if (! is_dir($parked) && ! mkdir($parked, 0700, true)) {
            throw new \RuntimeException('Cannot park the restored files');
        }
        foreach (self::entries($root) as $entry) {
            $this->move("{$root}/{$entry}", "{$parked}/{$entry}");
        }
        foreach (self::entries($names['prev_dir']) as $entry) {
            $this->move("{$names['prev_dir']}/{$entry}", "{$root}/{$entry}");
        }
        @rmdir($names['prev_dir']);
    }

    /**
     * docs/09 §9 step 12: the new live database answers and is the restored one, this release's schema is
     * current, integrity passes, and the app role has its rights. The web app's own login (kasir_app) is
     * not available to the worker, so the rights are read from the catalog.
     *
     * @param  array<string, string>  $names
     * @param  array<string, mixed>  $header
     * @return list<array{id: string, ok: bool, detail: string}>
     */
    private function verifyLive(array $names, array $header): array
    {
        $connection = $this->connection();
        DB::purge($connection);
        $db = DB::connection($connection);
        $identity = $db->selectOne('SELECT app, instance_id FROM system_identity LIMIT 1');
        $checks = [
            ['id' => 'LIVE_IDENTITY', 'ok' => $identity !== null && $identity->app === SystemIdentity::APP && hash_equals((string) $identity->instance_id, (string) ($header['instance_id'] ?? '')), 'detail' => 'the live database is the restored one'],
            ['id' => 'LIVE_SCHEMA', 'ok' => app(PendingMigrations::class)->pending($connection) === [], 'detail' => 'this release\'s schema is current'],
            $this->integrity($connection, $this->filesRoot()),
            $this->grantsCheck($db, $names['live_db']),
        ];
        foreach ($checks as $check) {
            if (! $check['ok']) {
                throw new RecoveryFailure(RecoveryFailure::VERIFY_FAILED, $check['id'].': '.$check['detail']);
            }
        }

        return $checks;
    }

    /**
     * The restored database does not know the backups made since its package, nor the pre-recovery backup
     * that is the Owner's way back. The rows of the previous database are carried over so no package file
     * is orphaned. A failure here is recorded, not fatal: the recovery itself has succeeded.
     *
     * @param  array<string, string>  $names
     * @return array<string, int|string>
     */
    private function carryBookkeeping(array $names): array
    {
        $carried = ['backup_runs' => 0, 'backup_keys' => 0, 'backup_transfers' => 0];
        try {
            $prev = DB::connection($this->db()->target($names['prev_db']));
            $new = DB::connection($this->connection());
            $users = array_flip(array_map(fn ($r) => (int) $r->id, $new->select('SELECT id FROM users')));
            $firstUser = array_key_first($users);

            foreach ($prev->select('SELECT * FROM backup_keys ORDER BY id') as $key) {
                if ($new->selectOne('SELECT 1 AS found FROM backup_keys WHERE key_id = ?', [$key->key_id]) === null && isset($users[(int) $key->created_by])) {
                    $new->table('backup_keys')->insert(['id' => $key->id, 'key_id' => $key->key_id, 'public_key' => $key->public_key, 'salt' => $key->salt, 'opslimit' => $key->opslimit, 'memlimit' => $key->memlimit, 'active' => false, 'created_by' => $key->created_by, 'created_at' => $key->created_at]);
                    $carried['backup_keys']++;
                }
            }
            foreach ($prev->select('SELECT * FROM backup_runs ORDER BY id') as $run) {
                $row = (array) $run;
                $row['requested_by'] = isset($users[(int) $run->requested_by]) ? $run->requested_by : null;
                $existing = $new->selectOne('SELECT id, status FROM backup_runs WHERE uuid = ?', [$run->uuid]);
                if ($existing === null) {
                    $new->table('backup_runs')->insert($row);
                    $carried['backup_runs']++;
                } elseif (in_array($existing->status, ['QUEUED', 'RUNNING'], true) && ! in_array($run->status, ['QUEUED', 'RUNNING'], true)) {
                    // The package this recovery came from was still being finished when it was dumped.
                    unset($row['id'], $row['uuid']);
                    $new->table('backup_runs')->where('id', $existing->id)->update($row);
                }
            }
            foreach ($prev->select('SELECT t.*, r.uuid AS run_uuid FROM backup_transfers t JOIN backup_runs r ON r.id = t.backup_run_id ORDER BY t.id') as $t) {
                $runId = $new->selectOne('SELECT id FROM backup_runs WHERE uuid = ?', [$t->run_uuid])->id ?? null;
                $has = $runId !== null && $new->selectOne('SELECT 1 AS found FROM backup_transfers WHERE id = ?', [$t->id]) !== null;
                if ($runId !== null && ! $has && isset($users[(int) $t->user_id])) {
                    $new->table('backup_transfers')->insert(['id' => $t->id, 'backup_run_id' => $runId, 'user_id' => $t->user_id, 'method' => $t->method, 'stage' => $t->stage, 'sha256' => $t->sha256, 'drive_label' => $t->drive_label, 'reason' => $t->reason, 'created_at' => $t->created_at]);
                    $carried['backup_transfers']++;
                }
            }
            foreach (['backup_keys', 'backup_runs', 'backup_transfers'] as $table) {
                $new->selectOne("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), greatest((SELECT coalesce(max(id), 1) FROM {$table}), 1), true)");
            }
            unset($firstUser);
        } catch (Throwable $e) {
            $carried['error'] = Pg::sanitize(class_basename($e).': '.$e->getMessage());
        }

        return $carried;
    }

    // -- the end of a request ----------------------------------------------------------------------

    /** @param  array<string, mixed>  $result */
    private function finishDrill(RecoveryRequest $request, array $result, array $header): string
    {
        $names = $result['names'];
        $this->cleanup($names);
        $connection = $this->connection();
        DB::connection($connection)->update(
            "UPDATE recovery_requests SET status = 'COMPLETED', result = ?::jsonb, step = NULL, finished_at = now(), sealed_key = NULL WHERE id = ?",
            [json_encode($this->publicResult($result), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $request->id],
        );
        OpsEvent::record($connection, 'recovery.drill_passed', null, ['request' => $request->uuid, 'numbering_blocked' => $result['numbering']['blocked'] ?? null]);
        $this->audit($names['live_db'], 'recovery.drill_passed', $request->requested_by, ['request' => $request->uuid, 'package_created_at' => $header['created_at'] ?? null, 'numbering' => ['blocked' => $result['numbering']['blocked'], 'raised' => $result['numbering']['raised']]], $request->uuid);

        return "recovery {$request->uuid}: drill passed";
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, string>  $names
     */
    private function finishRestore(RecoveryRequest $request, array $result, array $header, array $names): string
    {
        $live = $names['live_db'];
        $blocked = (bool) ($result['numbering']['blocked'] ?? false);
        $public = $this->publicResult($result) + ['previous_database' => $names['prev_db']];
        $connection = $this->connection();
        $db = DB::connection($connection);
        $users = array_flip(array_map(fn ($r) => (int) $r->id, $db->select('SELECT id FROM users')));

        // The request row lived in the database that is now the previous one; the new database gets its record.
        $db->table('recovery_requests')->insert([
            'uuid' => $request->uuid, 'mode' => 'restore', 'status' => 'COMPLETED',
            'requested_by' => isset($users[(int) $request->requested_by]) ? $request->requested_by : null,
            'confirmed_by' => isset($users[(int) $request->confirmed_by]) ? $request->confirmed_by : null,
            'key_id' => $request->key_id, 'summary' => json_encode($request->summary), 'result' => json_encode($public),
            'previous_database' => $names['prev_db'], 'previous_files' => basename($names['prev_dir']),
            'created_at' => $request->created_at, 'validated_at' => $request->validated_at, 'confirmed_at' => $request->confirmed_at,
            'started_at' => $request->started_at, 'finished_at' => DB::raw('now()'), 'expires_at' => $request->expires_at,
        ]);
        OpsEvent::record($connection, 'recovery.completed', null, ['request' => $request->uuid, 'previous_database' => $names['prev_db'], 'numbering_blocked' => $blocked]);
        $this->audit($live, 'recovery.completed', $request->requested_by, [
            'request' => $request->uuid, 'package_created_at' => $header['created_at'] ?? null, 'previous_database' => $names['prev_db'],
            'previous_files' => basename($names['prev_dir']), 'pre_backup' => $result['pre_backup']['uuid'] ?? null,
            'numbering' => ['blocked' => $blocked, 'register' => $result['numbering']['register'], 'raised' => $result['numbering']['raised']],
        ], $request->uuid);
        // The previous database keeps its own copy of the request, finished too (no key is in it: it was cleared at the start).
        try {
            DB::connection($this->db()->target($names['prev_db']))->update("UPDATE recovery_requests SET status = 'COMPLETED', finished_at = now(), step = NULL WHERE uuid = ?", [$request->uuid]);
        } catch (Throwable) {
            // best effort; the new database holds the authoritative record
        }
        if (is_dir($names['restore_dir'])) {
            Package::removeTree($names['restore_dir']);
        }
        $this->controlEnd(RecoveryControl::COMPLETED, 'Pemulihan selesai. Semua pengguna perlu masuk lagi.'.($blocked ? ' '.ApiError::message('NUMBERING_BLOCKED') : ''), false, ['numbering_blocked' => $blocked]);

        return "recovery {$request->uuid}: restored, previous database {$names['prev_db']}";
    }

    /**
     * Anything that goes wrong lands here. Before the switch nothing live was touched; after it every
     * move is undone. Maintenance is lifted only when the live database is verified again.
     *
     * @param  array<string, string>  $names
     */
    private function abort(RecoveryRequest $request, Throwable $e, array $names, string $phase, bool $switched, bool $restore): string
    {
        $failure = $this->normalizeFailure($e);
        $undone = true;
        if ($switched) {
            $undone = $this->undoSwitch($names);
        }
        $this->cleanup($names);
        $liveOk = $undone && $this->liveIsIntact($names);
        $detail = $failure->detail;
        try {
            if ($liveOk) {
                $this->failRequest($request, $failure);
            } else {
                $detail = 'the live database could not be verified: '.$detail;
            }
        } catch (Throwable) {
            // the live database is unreachable: the control file below says so
        }
        if ($restore && ($this->control !== [])) {
            if ($liveOk) {
                $this->controlEnd(RecoveryControl::FAILED, 'Pemulihan gagal. '.$failure->getMessage(), false);
            } else {
                $this->controlEnd(RecoveryControl::ATTENTION, 'Pemulihan berhenti dan keadaan data belum bisa dipastikan. Aplikasi tetap terkunci sampai operator memeriksanya.', true);
            }
        }
        $this->quietEvent('recovery.failed', ['request' => $request->uuid, 'phase' => $phase, 'reason' => $failure->reason, 'detail' => $detail, 'live_intact' => $liveOk]);

        return "recovery {$request->uuid}: FAILED {$failure->reason} ({$phase})".($liveOk ? '' : ' MAINTENANCE KEPT');
    }

    /** Whether the live database answers and still carries its own identity. */
    private function liveIsIntact(array $names): bool
    {
        try {
            DB::purge($this->connection());
            $row = DB::connection($this->connection())->selectOne('SELECT instance_id FROM system_identity LIMIT 1');

            return $row !== null && ($names['live_instance'] ?? '') !== '' && hash_equals((string) $names['live_instance'], (string) $row->instance_id);
        } catch (Throwable) {
            return false;
        }
    }

    /** The temporary database and folder of a request, and nothing else. */
    private function cleanup(array $names): void
    {
        $db = $this->db();
        try {
            if ($db->exists($names['temp_db'])) {
                $db->dropTemp($names['temp_db']);
            }
        } catch (Throwable) {
            // an operator removes a database left behind; its name is in ops_events
        }
        $dir = $names['restore_dir'] ?? null;
        if (is_string($dir) && is_dir($dir) && str_starts_with($dir, $this->filesRoot().'/.restore-')) {
            try {
                Package::removeTree($dir);
            } catch (Throwable) {
                // same
            }
        }
        $db->forgetTarget();
    }

    // -- bookkeeping of a request -------------------------------------------------------------------

    /** Marks a request FAILED (only while it is not finished) and clears its key; ops event and audit. */
    private function failRequest(RecoveryRequest $request, Throwable $e): string
    {
        $failure = $e instanceof RecoveryFailure ? $e : $this->normalizeFailure($e);
        $connection = $this->connection();
        $detail = $failure->reason === RecoveryFailure::PACKAGE_INVALID ? $failure->getMessage() : Pg::sanitize($failure->detail, Pg::connectionConfig($connection));
        DB::connection($connection)->update(
            "UPDATE recovery_requests SET status = 'FAILED', failure_reason = ?, failure_detail = ?, sealed_key = NULL, step = NULL, finished_at = now() WHERE id = ? AND status IN ('QUEUED', 'VALIDATING', 'VALIDATED', 'CONFIRMED', 'RUNNING')",
            [$failure->reason, mb_substr($detail, 0, 300), $request->id],
        );
        OpsEvent::record($connection, 'recovery.failed', null, ['request' => $request->uuid, 'reason' => $failure->reason, 'detail' => $detail]);
        $this->audit($this->db()->live(), 'recovery.failed', $request->requested_by, ['request' => $request->uuid, 'mode' => $request->mode, 'reason' => $failure->reason], $request->uuid);

        return "recovery {$request->uuid}: FAILED {$failure->reason}";
    }

    private function normalizeFailure(Throwable $e): RecoveryFailure
    {
        return match (true) {
            $e instanceof RecoveryFailure => $e,
            $e instanceof BackupFailure => new RecoveryFailure($e->reason === BackupFailure::LOCK_TIMEOUT ? RecoveryFailure::LOCK_TIMEOUT : RecoveryFailure::UNEXPECTED, $e->reason),
            $e instanceof PackageException => $this->packageFailure($e),
            default => new RecoveryFailure(RecoveryFailure::UNEXPECTED, Pg::sanitize(class_basename($e).': '.$e->getMessage(), $this->safeConfig())),
        };
    }

    /** Opens the sealed key in this process. A key sealed to an earlier worker process cannot be opened. */
    private function openKey(RecoveryRequest $request): string
    {
        $blob = $request->sealed_key;
        $pair = $blob === null || $request->seal_id !== $this->seal->id() ? null : $this->seal->open($blob);
        if ($pair === null) {
            throw new RecoveryFailure(RecoveryFailure::WORKER_RESTART, 'sealed key not for this worker');
        }

        return $pair;
    }

    /** @return array{path: string, header: array<string, mixed>} */
    private function source(RecoveryRequest $request): array
    {
        $connection = $this->connection();
        $path = null;
        if ($request->backup_run_id !== null) {
            $run = BackupRun::on($connection)->find($request->backup_run_id);
            $path = $run === null ? null : BackupFiles::availablePath($run);
        } elseif ($request->backup_upload_id !== null) {
            $upload = BackupUpload::on($connection)->find($request->backup_upload_id);
            $path = $upload === null || $upload->status !== BackupUpload::COMPLETE ? null : Uploads::finalPathIfValid($upload);
        }
        if ($path === null) {
            throw new RecoveryFailure(RecoveryFailure::SOURCE_MISSING);
        }
        try {
            return ['path' => $path, 'header' => Package::header($path)];
        } catch (PackageException $e) {
            throw $this->packageFailure($e);
        }
    }

    private function takeLock(RecoveryRequest $request): OpsLock
    {
        $connection = $this->connection();
        try {
            return OpsLock::acquire(
                $connection,
                (int) config('backup.lock_wait_seconds'),
                (int) config('backup.lock_poll_seconds'),
                fn () => OpsEvent::record($connection, 'lock.waiting', null, ['request' => $request->uuid]),
                fn () => $this->tick(),
            );
        } catch (BackupFailure $e) {
            throw new RecoveryFailure(RecoveryFailure::LOCK_TIMEOUT, $e->reason);
        }
    }

    /**
     * What is stored with the finished request: checks, numbering and counts, never a path, a name that is
     * not meant for the Owner, or a secret.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function publicResult(array $result): array
    {
        unset($result['names']);

        return $result;
    }

    private function step(RecoveryRequest $request, string $key): void
    {
        $connection = $this->connection();
        if ($request->mode === 'restore' && $this->control !== []) {
            $this->controlStep($key);
        }
        if ($this->databaseAvailable()) {
            DB::connection($connection)->update('UPDATE recovery_requests SET step = ?, step_at = now() WHERE id = ?', [$key, $request->id]);
            OpsEvent::record($connection, 'recovery.'.$key, null, ['request' => $request->uuid]);
        }
        $this->tick();
    }

    private function databaseAvailable(): bool
    {
        return ($this->control['phase'] ?? '') !== 'switching' && ($this->control['phase'] ?? '') !== 'files';
    }

    private function quietEvent(string $kind, array $detail): void
    {
        try {
            OpsEvent::record($this->connection(), $kind, null, $detail);
        } catch (Throwable) {
            // the database may be the very thing that failed
        }
    }

    /** Appends an audit entry on the given database, as its owner role (kasir_ops has no right on audit_logs). */
    private function audit(string $database, string $event, ?int $userId, array $data, string $label): void
    {
        try {
            $conn = DB::connection($this->db()->target($database));
            $exists = $userId !== null && $conn->selectOne('SELECT 1 AS found FROM users WHERE id = ?', [$userId]) !== null;
            $conn->table('audit_logs')->insert([
                'event' => $event, 'user_id' => $exists ? $userId : null, 'subject_type' => 'recovery_request', 'subject_label' => $label,
                'data' => json_encode(Audit::clean($data), JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable $e) {
            $this->quietEvent('audit.failed', ['event' => $event, 'error' => class_basename($e)]);
        }
    }

    // -- the control file -----------------------------------------------------------------------------

    private function controlStart(RecoveryRequest $request, array $names): void
    {
        $this->control = [
            'request' => $request->uuid, 'mode' => 'restore', 'state' => RecoveryControl::RUNNING, 'maintenance' => true,
            'phase' => 'lock', 'steps' => RecoveryControl::pendingSteps(), 'names' => $names,
            'message' => 'Sedang memulihkan data. Aplikasi tidak bisa dipakai sampai selesai.',
            'started_at' => gmdate('Y-m-d\TH:i:s\Z'), 'numbering_blocked' => false,
        ];
        RecoveryControl::write($this->control);
    }

    private function controlStep(string $key): void
    {
        $seen = false;
        foreach ($this->control['steps'] as &$step) {
            if ($step['key'] === $key) {
                $step['status'] = 'running';
                $seen = true;
            } elseif (! $seen) {
                $step['status'] = 'done';
            }
        }
        unset($step);
        $this->control['phase'] = $key;
        RecoveryControl::write($this->control);
    }

    /** @param  array<string, mixed>  $patch */
    private function controlPatch(array $patch): void
    {
        if ($this->control !== []) {
            $this->control = array_merge($this->control, $patch);
            RecoveryControl::write($this->control);
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function controlEnd(string $state, string $message, bool $maintenance, array $extra = []): void
    {
        $steps = array_map(function ($step) use ($state) {
            if ($step['status'] === 'running') {
                $step['status'] = $state === RecoveryControl::COMPLETED ? 'done' : 'failed';
            } elseif ($step['status'] === 'pending' && $state === RecoveryControl::COMPLETED) {
                $step['status'] = 'done';
            }

            return $step;
        }, (array) ($this->control['steps'] ?? []));
        $this->control = array_merge($this->control, $extra, ['state' => $state, 'maintenance' => $maintenance, 'message' => $message, 'steps' => $steps, 'phase' => 'end']);
        RecoveryControl::write($this->control);
        $this->control = [];
    }

    /** The finished state stays on the public page for a while, then the file goes (the app is back to normal). */
    private function tidyControl(): void
    {
        $state = RecoveryControl::read();
        if ($state === null || ($state['maintenance'] ?? false) === true) {
            return;
        }
        $at = strtotime((string) ($state['updated_at'] ?? ''));
        if ($at === false || time() - $at > (int) config('backup.recovery.status_keep_minutes') * 60) {
            RecoveryControl::clear();
        }
    }

    // -- crash recovery -------------------------------------------------------------------------------

    /**
     * A worker that died mid-recovery leaves a control file with maintenance on and requests stuck in
     * VALIDATING or RUNNING. Only when no other worker holds ops.lock is that state really abandoned.
     *
     * @return list<string>
     */
    private function recoverInterrupted(): array
    {
        $state = RecoveryControl::read();
        $stuck = DB::connection($this->connection())->selectOne("SELECT count(*) AS n FROM recovery_requests WHERE status IN ('VALIDATING', 'RUNNING')")->n > 0;
        $running = $state !== null && ($state['state'] ?? '') === RecoveryControl::RUNNING;
        if (! $stuck && ! $running) {
            return [];
        }
        try {
            $lock = OpsLock::acquire($this->connection(), 0, 1);
        } catch (BackupFailure) {
            return []; // somebody is working: not abandoned
        }
        $notes = [];
        try {
            if ($running) {
                $notes[] = $this->recoverFromCrash((array) $state);
            }
            foreach (RecoveryRequest::on($this->connection())->whereIn('status', [RecoveryRequest::VALIDATING, RecoveryRequest::RUNNING])->get() as $request) {
                $names = (array) ($request->result['names'] ?? []);
                if ($names !== []) {
                    $this->cleanup($names);
                }
                $this->failRequest($request, new RecoveryFailure(RecoveryFailure::WORKER_RESTART));
                $notes[] = "recovery {$request->uuid}: FAILED WORKER_RESTART";
            }
        } finally {
            $lock->release();
        }

        return $notes;
    }

    /** @param  array<string, mixed>  $state */
    private function recoverFromCrash(array $state): string
    {
        $names = (array) ($state['names'] ?? []);
        $this->control = $state;
        if (! isset($names['live_db'], $names['temp_db'], $names['prev_db'], $names['restore_dir'], $names['prev_dir'])) {
            $this->controlEnd(RecoveryControl::ATTENTION, 'Pemulihan terhenti dan keadaan data belum bisa dipastikan. Aplikasi tetap terkunci sampai operator memeriksanya.', true);

            return 'recovery interrupted: names unknown, maintenance kept';
        }
        $db = $this->db();
        $undone = true;
        try {
            if ($db->exists($names['prev_db']) || ! $db->exists($names['live_db'])) {
                $undone = $this->undoSwitch($names);
            }
        } catch (Throwable) {
            $undone = false;
        }
        $this->cleanup($names);
        if ($undone && $this->liveIsIntact($names)) {
            $this->controlEnd(RecoveryControl::FAILED, 'Pemulihan terhenti karena pekerja dimulai ulang. Data lama tetap dipakai.', false);

            return 'recovery interrupted: rolled back, maintenance lifted';
        }
        $this->controlEnd(RecoveryControl::ATTENTION, 'Pemulihan terhenti dan keadaan data belum bisa dipastikan. Aplikasi tetap terkunci sampai operator memeriksanya.', true);

        return 'recovery interrupted: live state not verified, maintenance kept';
    }

    // -- uploads --------------------------------------------------------------------------------------

    /** Uploaded packages and half uploads are removed 24 hours after they were made (docs/09 §3). */
    private function sweepUploads(): void
    {
        if (microtime(true) - $this->lastSweep < 600) {
            return;
        }
        $this->lastSweep = microtime(true);
        Uploads::sweep($this->connection());
    }

    // -- small helpers --------------------------------------------------------------------------------

    private function tick(): void
    {
        try {
            $this->ops->heartbeat();
            $this->seal->publish();
        } catch (Throwable) {
            // during the switch the database name does not exist for a moment
        }
    }

    private function connection(): string
    {
        return (string) config('backup.ops_connection');
    }

    private function db(): RecoveryDatabase
    {
        return $this->database ??= new RecoveryDatabase($this->roles(), (string) config('backup.recovery.connection'), $this->connection());
    }

    private function roles(): DatabaseRoles
    {
        return $this->roles ??= DatabaseRoles::fromConfig();
    }

    private function filesRoot(): string
    {
        return rtrim((string) config('backup.files_path'), '/');
    }

    /** @return array<string, mixed> */
    private function safeConfig(): array
    {
        try {
            return Pg::connectionConfig($this->connection());
        } catch (Throwable) {
            return [];
        }
    }

    private function sqlState(Throwable $e): ?string
    {
        for ($c = $e; $c !== null; $c = $c->getPrevious()) {
            if ($c instanceof \PDOException && is_string($c->errorInfo[0] ?? null)) {
                return $c->errorInfo[0];
            }
        }

        return null;
    }

    /**
     * Names inside a folder that a swap moves: everything that does not start with a dot, so the
     * `.restore-*` and `.prev-*` folders of recoveries stay where they are.
     *
     * @return list<string>
     */
    private static function entries(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '' && $name[0] !== '.') {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** @param  list<array{0: string, 1: string}>  $moved  collects the moves made so far */
    private function move(string $from, string $to, array &$moved = []): void
    {
        if (! rename($from, $to)) {
            throw new \RuntimeException('Cannot move '.basename($from));
        }
        $moved[] = [$from, $to];
    }
}
