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
use App\Support\Backup\PackageSignature;
use App\Support\Backup\Pg;
use App\Support\Backup\Uploads;
use App\Support\NumberingFence;
use App\Support\Ops\DatabaseRoles;
use App\Support\Ops\DestructiveGuard;
use App\Support\Ops\PendingMigrations;
use App\Support\Ops\SystemIdentity;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The recovery half of the ops worker (docs/09 §9, §9.1). One request at a time, every step under the
 * shared ops.lock, every step an ops event:
 *
 *  - QUEUED  -> validation: the sealed key is opened in this process, the package is decrypted and every
 *               checksum verified, the schema and instance are checked, the contents and what would be
 *               lost are summarised -> VALIDATED (waits for the Owner).
 *  - CONFIRMED -> a restore drill (temporary database and folder, then removed) or a recovery:
 *               maintenance on, the drain (the numbering fence, then every open transaction of the app),
 *               a verified pre-recovery backup, extraction into `.restore-<ts>/`, pg_restore into a new
 *               database, validation, numbering reconciliation, a new restore generation, the switch
 *               (rename, keeping the previous database), the files swap, verification, the commit,
 *               maintenance off.
 *
 * Durability. Each phase of a recovery is written to the control file (fsync) before it starts, the files
 * swap keeps its own journal (FileSwap), and the databases are told apart by their oid, which a rename
 * keeps, and by the restore generation in system_identity. A worker that dies at any point is settled by
 * the next one from those records alone, before anything touches the live database:
 *  - not committed: every move is undone (files, then databases), each one checked on disk or by oid;
 *  - committed (`phase = committed`, written only once the new live database and files are verified): it
 *    is finished, never undone.
 *
 * Failure policy. Before the switch the live database and files are never touched: the temporary database
 * and folder are removed and maintenance is switched off once the live database answers with its own oid,
 * identity and generation. During or after the switch every move is undone, and maintenance is switched
 * off only when the previous database is back under the live name and every file is back. When that
 * cannot be shown nothing more is moved or removed: the temporary and previous databases and folders stay,
 * maintenance STAYS ON with the state `attention`, and each later iteration tries the undo again, acting
 * only on a state it can prove. A wrong "all clear" is worse than a locked app.
 * The Owner's code lives only in this process (the sealed key is cleared as the run starts) and is wiped
 * when the request ends.
 */
final class RecoveryWorker
{
    private const ACTIVE_BEFORE_RUN = [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATING, RecoveryRequest::VALIDATED];

    /** The worker's own session on the live database that holds the numbering fence during a recovery. */
    private const FENCE = 'recovery_fence';

    /** Phases in which the live database or files may already differ from before the recovery. */
    private const SWITCH_PHASES = ['switch', 'files', 'verify'];

    private const ATTENTION_MESSAGE = 'Pemulihan berhenti dan keadaan data belum bisa dipastikan. Aplikasi tetap terkunci sampai operator memeriksanya.';

    private readonly RecoverySeal $seal;

    private ?RecoveryDatabase $database = null;

    private ?DatabaseRoles $roles = null;

    /** @var array<string, mixed> the control file as this run last wrote it */
    private array $control = [];

    private float $lastSweep = 0.0;

    private bool $fenceHeld = false;

    /** Set as the switch begins: from then on the request's own row is in a database that may not be live. */
    private bool $switchStarted = false;

    public function __construct(private readonly OpsWorker $ops, private readonly BackupEngine $engine = new BackupEngine, ?RecoverySeal $seal = null)
    {
        $this->seal = $seal ?? new RecoverySeal;
    }

    public function seal(): RecoverySeal
    {
        return $this->seal;
    }

    /**
     * One iteration: publish the seal key, settle an interrupted recovery, expire and recover, then
     * validate or run the next request.
     *
     * @return list<string> what happened, for the command's output
     */
    public function process(): array
    {
        $notes = [];
        $this->seal->publish();
        $this->roles = DatabaseRoles::fromConfig();
        $this->database = new RecoveryDatabase($this->roles, (string) config('backup.recovery.connection'), $this->connection());

        // Until an interrupted recovery is settled the live database may be renamed or missing.
        array_push($notes, ...$this->resumeInterrupted());
        if (RecoveryControl::maintenance() !== null) {
            return $notes; // a recovery runs in another worker, or is not settled: nothing new starts
        }
        $this->expire();
        array_push($notes, ...$this->failStuck());
        $this->sweepUploads();
        $this->tidyControl();

        // A recovery that ends in `attention` keeps maintenance on, and may leave no live database to claim from.
        while (RecoveryControl::maintenance() === null && ($request = $this->claim()) !== null) {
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
                // KASIR-NEW-08: made by this installation (signed), or not; anything else needs the Owner's word.
                'origin' => PackageSignature::status($manifest),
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

    /**
     * KASIR-NEW-08: a package this installation did not sign is restored only when the Owner confirmed its origin
     * (RecoveryController::confirm records who); checked on the extracted manifest, right before pg_restore.
     */
    private function checkOrigin(RecoveryRequest $request, array $manifest): void
    {
        if (PackageSignature::status($manifest) === PackageSignature::SIGNED) {
            return;
        }
        $summary = json_decode((string) DB::connection($this->connection())->table('recovery_requests')->where('id', $request->id)->value('summary'), true);
        $accepted = is_array($summary) ? ($summary['origin_accepted_by'] ?? null) : null;
        if ($accepted === null) {
            throw new RecoveryFailure(RecoveryFailure::ORIGIN_UNCONFIRMED, 'package '.PackageSignature::status($manifest));
        }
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
        $live = $db->live();
        $names = [
            'live_db' => $live, 'temp_db' => $db->tempName($stamp), 'prev_db' => $db->prevName($stamp),
            'restore_dir' => "{$root}/.restore-{$stamp}", 'prev_dir' => "{$root}/.prev-{$stamp}",
            'live_instance' => (string) (app(SystemIdentity::class)->row($connection, true)?->instance_id ?? ''),
            // What tells the databases apart during and after the switch (docs/09 §9.1): the oid, which a rename
            // keeps, the live database's generation, and the new generation the restored database gets.
            'live_oid' => $db->oid($live),
            'live_generation' => $this->generationOf($connection),
            'temp_oid' => null,
            'generation' => (string) Str::uuid(),
        ];
        $this->control = [];
        $this->switchStarted = false;
        DB::connection($connection)->update('UPDATE recovery_requests SET result = ?::jsonb WHERE id = ?', [json_encode(['names' => $names], JSON_THROW_ON_ERROR), $request->id]);
        OpsEvent::record($connection, 'recovery.started', null, ['request' => $request->uuid, 'mode' => $request->mode]);

        $lock = null;
        $pair = null;
        $phase = 'start';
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
                $this->controlStart($request, $names, $header);
                $this->step($request, 'lock');
                $phase = 'drain';
                $this->drain();
                $this->step($request, 'backup');
                $phase = 'backup';
                RecoveryFaults::check('phase.backup');
                $result['pre_backup'] = $this->preRecoveryBackup($request, $lock);
            }

            $this->step($request, 'extract');
            $phase = 'extract';
            $manifest = $this->extract($path, $pair, $names['restore_dir']);
            $this->checkOrigin($request, $manifest);
            $db->checkScript($names['restore_dir'].'/'.Package::DB_DUMP);

            $this->step($request, 'restore');
            $phase = 'restore';
            $db->createTemp($names['temp_db']);
            $names['temp_oid'] = $db->oid($names['temp_db']);
            $result['names'] = $names;
            $this->controlPatch(['names' => $names]);
            RecoveryFaults::check('phase.restore');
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
            RecoveryFaults::check('phase.numbering');
            $result['numbering'] = $this->reconcileNumbering($target, $restore);

            if (! $restore) {
                $result['summary'] = ['counts' => (array) ($manifest['info']['counts'] ?? [])];

                return $this->finishDrill($request, $result, $header);
            }

            $result['backup_key'] = $this->keepAccess($target, $request);
            $this->stampGeneration($target, $names['generation']);
            $db->lockDown($names['temp_db']);
            $this->step($request, 'switch');
            $phase = 'switch';
            $this->controlPatch(['phase' => 'switching', 'result' => $this->publicResult($result)]);
            $this->switchOver($names);

            $phase = 'files';
            $this->controlPatch(['phase' => 'files']);
            RecoveryFaults::check('phase.files');
            FileSwap::begin($root, $names['prev_dir'], $names['restore_dir'].'/files', $request->uuid)->swap();

            $this->step($request, 'verify');
            $phase = 'verify';
            RecoveryFaults::check('phase.verify');
            $result['checks'] = [...$result['checks'], ...$this->verifyLive($names, $header)];

            // The commit point: once this is on disk the recovery is finished, never undone, by this worker or
            // by the next one if this one dies.
            RecoveryFaults::check('phase.commit');
            $this->controlPatch(['phase' => 'committed', 'result' => $this->publicResult($result)]);
            $phase = 'committed';
            RecoveryFaults::check('phase.committed');

            return $this->finishCommitted($this->control);
        } catch (SimulatedCrash $e) {
            throw $e; // the test suite's stand-in for a killed worker: nothing is undone or finished here
        } catch (Throwable $e) {
            if ($phase === 'committed') {
                $this->quietEvent('recovery.finish_deferred', ['request' => $request->uuid, 'error' => class_basename($e)]);

                return "recovery {$request->uuid}: committed, finished on the next iteration";
            }

            return $this->abort($request, $e, $names, $phase, $restore);
        } finally {
            if ($pair !== null) {
                sodium_memzero($pair);
            }
            $this->releaseFence();
            $this->db()->forgetTarget();
            $lock?->release();
            $this->control = [];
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
     * What a package must not bring back (docs/09 §9 step 10a), settled on the restored database before the
     * switch: the backup key that was active before the recovery stays the active one, whatever key the
     * package had (a key replaced since the package is never active again), and every "remember me" token is
     * cleared, so every device signs in again. The key's
     * creator is kept when the restored data knows them, else the requester, else the first Owner.
     *
     * @return array{restored: ?string, active: ?string, changed: bool}
     */
    private function keepAccess(string $target, RecoveryRequest $request): array
    {
        $live = DB::connection($this->connection());
        $restored = DB::connection($target);
        $before = $live->selectOne("SELECT id, key_id, encode(public_key, 'hex') AS public_hex, encode(salt, 'hex') AS salt_hex, opslimit, memlimit, created_by, created_at FROM backup_keys WHERE active");
        $packaged = $restored->selectOne('SELECT key_id FROM backup_keys WHERE active')->key_id ?? null;
        // With no key set before (a new server recovering its first package) nothing was replaced: the package's key stays.
        $active = $before === null ? $packaged : null;

        $restored->transaction(function () use ($restored, $before, $request, &$active) {
            if ($before !== null) {
                $restored->update('UPDATE backup_keys SET active = false WHERE active');
                if ($restored->selectOne('SELECT 1 AS found FROM backup_keys WHERE key_id = ?', [$before->key_id]) !== null) {
                    $restored->update('UPDATE backup_keys SET active = true WHERE key_id = ?', [$before->key_id]);
                    $active = $before->key_id;
                } else {
                    $known = fn ($id) => $id !== null && $restored->selectOne('SELECT 1 AS found FROM users WHERE id = ?', [(int) $id]) !== null ? (int) $id : null;
                    $creator = $known($before->created_by) ?? $known($request->requested_by)
                        ?? $restored->selectOne("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1")->id ?? null;
                    if ($creator !== null) {
                        // The previous database's id when it is free, so carryBookkeeping() can copy the other keys by id.
                        $id = $restored->selectOne('SELECT 1 AS found FROM backup_keys WHERE id = ?', [$before->id]) === null ? (int) $before->id : null;
                        $restored->insert(
                            "INSERT INTO backup_keys (id, key_id, public_key, salt, opslimit, memlimit, active, created_by, created_at) VALUES (coalesce(?::bigint, nextval(pg_get_serial_sequence('backup_keys', 'id'))), ?, decode(?, 'hex'), decode(?, 'hex'), ?, ?, true, ?, ?)",
                            [$id, $before->key_id, $before->public_hex, $before->salt_hex, $before->opslimit, $before->memlimit, $creator, $before->created_at],
                        );
                        $restored->selectOne("SELECT setval(pg_get_serial_sequence('backup_keys', 'id'), greatest((SELECT max(id) FROM backup_keys), 1), true)");
                        $active = $before->key_id;
                    }
                }
            }
            $restored->update('UPDATE users SET remember_token = NULL WHERE remember_token IS NOT NULL');
        });

        return ['restored' => $packaged, 'active' => $active, 'changed' => $packaged !== $active];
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
     * Floors from the restored counters, the live counters and the register (docs/09 §8). In a recovery the
     * numbering fence must still be held (nothing was allocated since the drain) and the live database must
     * be readable; anything that goes wrong here is NUMBERING_FAILED, before anything live was touched.
     *
     * @return array<string, mixed>
     */
    private function reconcileNumbering(string $target, bool $restore): array
    {
        try {
            $live = null;
            try {
                $live = DB::connection($this->connection());
                $live->selectOne('SELECT 1');
            } catch (Throwable) {
                $live = null;
            }
            if ($restore) {
                $this->assertFence();
                if ($live === null) {
                    throw new RecoveryFailure(RecoveryFailure::NUMBERING_FAILED, 'the live database cannot be read');
                }
            }
            RecoveryFaults::check('numbering.reconcile');

            return (new NumberingReconciler)->reconcile(DB::connection($target), $live);
        } catch (SimulatedCrash $e) {
            throw $e;
        } catch (RecoveryFailure $e) {
            throw $e->reason === RecoveryFailure::NUMBERING_FAILED ? $e : new RecoveryFailure(RecoveryFailure::NUMBERING_FAILED, $e->detail);
        } catch (Throwable $e) {
            throw new RecoveryFailure(RecoveryFailure::NUMBERING_FAILED, Pg::sanitize(class_basename($e).': '.$e->getMessage(), $this->safeConfig()));
        }
    }

    // -- the drain (docs/09 §9 step 6a) -------------------------------------------------------------

    /**
     * Maintenance is on, so the web app starts no new request; what is already running finishes first. The
     * web app's role loses CONNECT on the live database (no new session), the numbering fence is taken (it
     * waits for every allocation in flight, and from then on an allocation fails BUSY instead of issuing a
     * number this recovery would not see), then the worker waits until no session of the app or ops roles has
     * a transaction open on the live database. Last, the app role's remaining sessions are ended (VS16-A): a
     * request admitted before maintenance may sit between two transactions, and without this it could commit
     * a write after the drain, into a database the switch then retires, after the pre-recovery backup. From
     * here no write of the web app reaches the live database until CONNECT is given back when maintenance
     * ends. Every wait is bounded by `drain_seconds`; DRAIN_TIMEOUT changes no data.
     */
    private function drain(): void
    {
        $seconds = max(1, (int) config('backup.recovery.drain_seconds'));
        $deadline = microtime(true) + $seconds;
        $live = $this->db()->live();
        $this->db()->appConnect($live, false);
        RecoveryFaults::check('drain.app_fenced');
        config(['database.connections.'.self::FENCE => config('database.connections.'.$this->connection())]);
        DB::purge(self::FENCE);
        if (! NumberingFence::close(DB::connection(self::FENCE), $seconds)) {
            throw new RecoveryFailure(RecoveryFailure::DRAIN_TIMEOUT, "number allocations still running after {$seconds} s");
        }
        $this->fenceHeld = true;
        RecoveryFaults::check('drain.fenced');
        $roles = [$this->roles()->app, $this->roles()->ops];
        while (($open = $this->db()->openTransactions($this->db()->live(), $roles, $this->ownPids())) > 0) {
            if (microtime(true) >= $deadline) {
                throw new RecoveryFailure(RecoveryFailure::DRAIN_TIMEOUT, "{$open} transaction(s) still open after {$seconds} s");
            }
            $this->tick();
            usleep(200_000);
        }
        while (($left = $this->db()->endAppSessions($live)) > 0) {
            if (microtime(true) >= $deadline) {
                throw new RecoveryFailure(RecoveryFailure::DRAIN_TIMEOUT, "{$left} session(s) of the web app did not end after {$seconds} s");
            }
            usleep(100_000);
        }
        RecoveryFaults::check('drain.sessions_ended');
    }

    /** NUMBERING_FAILED unless this worker's session still holds the fence. */
    private function assertFence(): void
    {
        try {
            $held = $this->fenceHeld && NumberingFence::heldBy(DB::connection(self::FENCE));
        } catch (Throwable) {
            $held = false;
        }
        if (! $held) {
            throw new RecoveryFailure(RecoveryFailure::NUMBERING_FAILED, 'the numbering fence was lost');
        }
    }

    /** The fence goes with its session. */
    private function releaseFence(): void
    {
        if (config('database.connections.'.self::FENCE) !== null) {
            try {
                if ($this->fenceHeld) {
                    NumberingFence::open(DB::connection(self::FENCE));
                }
            } catch (Throwable) {
                // a lost session has released it already
            }
            DB::purge(self::FENCE);
        }
        $this->fenceHeld = false;
    }

    /** @return list<int> this worker's own sessions on the live database */
    private function ownPids(): array
    {
        $pids = [];
        foreach ([$this->connection(), self::FENCE] as $name) {
            try {
                if (config('database.connections.'.$name) !== null) {
                    $pids[] = (int) DB::connection($name)->selectOne('SELECT pg_backend_pid() AS pid')->pid;
                }
            } catch (Throwable) {
                // not connected: nothing to leave out
            }
        }

        return $pids;
    }

    /** @return list<int> the session that holds the fence, when it is held */
    private function fencePids(): array
    {
        if (! $this->fenceHeld) {
            return [];
        }
        try {
            return [(int) DB::connection(self::FENCE)->selectOne('SELECT pg_backend_pid() AS pid')->pid];
        } catch (Throwable) {
            return [];
        }
    }

    private function generationOf(string $connection): string
    {
        return (string) (DB::connection($connection)->selectOne('SELECT generation::text AS generation FROM system_identity LIMIT 1')->generation ?? '');
    }

    /** The restored database gets a generation of its own, read back before the switch. */
    private function stampGeneration(string $target, string $generation): void
    {
        $db = DB::connection($target);
        $db->update('UPDATE system_identity SET generation = ?::uuid', [$generation]);
        if ($this->generationOf($target) !== $generation) {
            throw new RecoveryFailure(RecoveryFailure::VALIDATION_FAILED, 'the restore generation could not be set');
        }
    }

    // -- the switch (docs/09 §9 step 11) --------------------------------------------------------------

    /**
     * No new connection to either database; every other session on the live database ends while the
     * numbering fence is still held (an allocation that waited on it dies with its session instead of
     * committing a number this recovery did not see); the fence goes; then live -> previous and temporary ->
     * live, each recorded. Nothing is undone here: a failure goes to abort(), whose undo works from what the
     * catalog shows.
     *
     * @param  array<string, mixed>  $names
     */
    private function switchOver(array $names): void
    {
        $db = $this->db();
        [$live, $temp, $prev] = [$names['live_db'], $names['temp_db'], $names['prev_db']];
        $this->switchStarted = true;
        try {
            $db->allowConnections($live, false);
            $db->allowConnections($temp, false);
            DB::purge($this->connection()); // this worker's own sessions on the live database
            $db->forgetTarget(); // and on the restored one
            $this->endSessions($live, $this->fencePids());
            $this->endSessions($temp, []);
            $this->assertFence();
            $this->releaseFence();

            RecoveryFaults::check('switch.rename_live');
            $this->renameWhenFree($live, $prev);
            $this->controlPatch(['switch' => 'live_renamed']);
            RecoveryFaults::check('switch.rename_temp');
            $this->renameWhenFree($temp, $live);
            $this->controlPatch(['switch' => 'switched']);
            $db->allowConnections($live, true);
            $db->allowConnections($prev, true);
        } catch (SimulatedCrash|RecoveryFailure $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RecoveryFailure(RecoveryFailure::SWITCH_FAILED, Pg::sanitize(class_basename($e).': '.$e->getMessage(), $this->safeConfig()));
        }
    }

    /**
     * Ends every session on a database but the given ones and waits until they are gone (bounded).
     *
     * @param  list<int>  $except
     */
    private function endSessions(string $database, array $except): void
    {
        $db = $this->db();
        $deadline = microtime(true) + max(1, (int) config('backup.recovery.switch_attempts')) * 0.5;
        while (true) {
            $db->terminateSessions($database, $except);
            if ($db->sessionCount($database, $except) === 0) {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new RecoveryFailure(RecoveryFailure::SWITCH_FAILED, 'the sessions on the database did not end');
            }
            usleep(100_000);
        }
    }

    /** A rename, retried while a session slipped in (object_in_use). */
    private function renameWhenFree(string $from, string $to): void
    {
        $db = $this->db();
        $attempts = max(1, (int) config('backup.recovery.switch_attempts'));
        for ($attempt = 1; ; $attempt++) {
            $db->terminateSessions($from);
            try {
                $db->rename($from, $to);

                return;
            } catch (Throwable $e) {
                if ($this->sqlState($e) !== '55006' || $attempt >= $attempts) {
                    throw $e;
                }
                usleep(500_000);
            }
        }
    }

    /**
     * Undoes the files swap and the renames. Returns true only when every file is back and the previous
     * live database is back under the live name; each step acts only on a state it can prove.
     *
     * @param  array<string, mixed>  $names
     */
    private function undoSwitch(array $names, string $request): bool
    {
        $files = $this->undoFiles($request);
        $databases = $this->undoDatabases($names);

        return $files && $databases;
    }

    /** The files journal of this request, rolled back and checked on disk; no journal means no file moved. */
    private function undoFiles(string $request): bool
    {
        try {
            $swap = FileSwap::load();
            if ($swap === null || $swap->request() !== $request) {
                return true; // the journal is written before the first move
            }
            if (! $swap->rollback()) {
                return false;
            }
            $swap->forget();

            return true;
        } catch (SimulatedCrash $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Brings the previous live database back under the live name, by oid: the restored database is moved
     * off the live name only to its own free temporary name, the previous one back only from the previous
     * name. Anything else (a database nobody expects under one of the names, the previous one nowhere) is
     * left as it is and reported.
     *
     * @param  array<string, mixed>  $names
     */
    private function undoDatabases(array $names): bool
    {
        $db = $this->db();
        [$live, $temp, $prev] = [(string) $names['live_db'], (string) $names['temp_db'], (string) $names['prev_db']];
        $liveOid = isset($names['live_oid']) ? (int) $names['live_oid'] : null;
        $tempOid = isset($names['temp_oid']) ? (int) $names['temp_oid'] : null;
        if ($liveOid === null) {
            return false;
        }
        $attempts = max(1, (int) config('backup.recovery.undo_attempts'));
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                DB::purge($this->connection());
                $db->forgetTarget();
                for ($move = 0; $move < 3; $move++) {
                    $atLive = $db->oid($live);
                    if ($atLive === $liveOid) {
                        $db->allowConnections($live, true);

                        return true;
                    }
                    if ($atLive !== null) {
                        if ($tempOid === null || $atLive !== $tempOid || $db->oid($temp) !== null) {
                            return false;
                        }
                        $db->allowConnections($live, false);
                        $db->terminateSessions($live);
                        RecoveryFaults::check('undo.rename_live');
                        $db->rename($live, $temp);

                        continue;
                    }
                    if ($db->oid($prev) !== $liveOid) {
                        return false;
                    }
                    RecoveryFaults::check('undo.rename_prev');
                    $db->rename($prev, $live);
                }

                return false;
            } catch (SimulatedCrash $e) {
                throw $e;
            } catch (Throwable) {
                if ($attempt < $attempts) {
                    usleep(500_000);
                }
            }
        }

        return false;
    }

    /**
     * docs/09 §9 step 12: the live name holds the restored database (its oid and its restore generation, not
     * only the instance it shares with the previous one), this release's schema is current, integrity passes
     * on the new files, and the app role has its rights. The web app's own login (kasir_app) is not
     * available to the worker, so the rights are read from the catalog.
     *
     * @param  array<string, mixed>  $names
     * @param  array<string, mixed>  $header
     * @return list<array{id: string, ok: bool, detail: string}>
     */
    private function verifyLive(array $names, array $header): array
    {
        $connection = $this->connection();
        DB::purge($connection);
        $db = DB::connection($connection);
        $identity = $db->selectOne('SELECT app, instance_id, generation::text AS generation FROM system_identity LIMIT 1');
        $checks = [
            ['id' => 'LIVE_DATABASE', 'ok' => $names['temp_oid'] !== null && $this->db()->oid($names['live_db']) === (int) $names['temp_oid'], 'detail' => 'the live name holds the restored database'],
            [
                'id' => 'LIVE_IDENTITY',
                'ok' => $identity !== null && $identity->app === SystemIdentity::APP && hash_equals((string) $identity->instance_id, (string) ($header['instance_id'] ?? ''))
                    && hash_equals((string) $names['generation'], (string) $identity->generation),
                'detail' => 'the live database is the restored one: its instance and its restore generation',
            ],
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
            // Read the previous database first, then write as the databases' owner: the ops role may neither
            // insert keys or transfers nor set a sequence (docs/09 §2), and the target connection holds one database.
            $prev = DB::connection($this->db()->target($names['prev_db']));
            $keys = $prev->select("SELECT id, key_id, encode(public_key, 'hex') AS public_hex, encode(salt, 'hex') AS salt_hex, opslimit, memlimit, created_by, created_at FROM backup_keys ORDER BY id");
            $runs = $prev->select('SELECT * FROM backup_runs ORDER BY id');
            $transfers = $prev->select('SELECT t.*, r.uuid AS run_uuid FROM backup_transfers t JOIN backup_runs r ON r.id = t.backup_run_id ORDER BY t.id');
            $new = DB::connection($this->db()->target($names['live_db']));
            $users = array_flip(array_map(fn ($r) => (int) $r->id, $new->select('SELECT id FROM users')));

            foreach ($keys as $key) {
                if ($new->selectOne('SELECT 1 AS found FROM backup_keys WHERE key_id = ? OR id = ?', [$key->key_id, $key->id]) === null && isset($users[(int) $key->created_by])) {
                    $new->insert(
                        "INSERT INTO backup_keys (id, key_id, public_key, salt, opslimit, memlimit, active, created_by, created_at) VALUES (?, ?, decode(?, 'hex'), decode(?, 'hex'), ?, ?, false, ?, ?)",
                        [$key->id, $key->key_id, $key->public_hex, $key->salt_hex, $key->opslimit, $key->memlimit, $key->created_by, $key->created_at],
                    );
                    $carried['backup_keys']++;
                }
            }
            foreach ($runs as $run) {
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
            foreach ($transfers as $t) {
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
        } catch (Throwable $e) {
            $carried['error'] = Pg::sanitize(class_basename($e).': '.$e->getMessage());
        } finally {
            $this->db()->forgetTarget();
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
     * Finishes a committed recovery: the bookkeeping the restored database lacks, the request's record, ops
     * event and audit entry in the new live database, the previous database's copy of the request, the
     * restore folder, the files journal, then maintenance off. Every step may run again (a worker that dies
     * here is finished by the next one), and none of them undoes anything.
     *
     * @param  array<string, mixed>  $state  the control file
     */
    private function finishCommitted(array $state): string
    {
        $this->control = $state;
        $names = (array) $state['names'];
        $uuid = (string) $state['request'];
        $result = (array) ($state['result'] ?? []);
        $row = (array) ($state['request_row'] ?? []);
        $blocked = (bool) ($result['numbering']['blocked'] ?? false);
        $db = $this->db();

        $swap = FileSwap::load();
        if ($swap !== null && $swap->request() === $uuid && $swap->state() === 'swapped') {
            $swap->commit();
        }

        $connection = $this->connection();
        DB::purge($connection);
        $live = DB::connection($connection);
        if ($live->selectOne('SELECT 1 AS found FROM recovery_requests WHERE uuid = ?', [$uuid]) === null) {
            $summary = null;
            try {
                $summary = DB::connection($db->target($names['prev_db']))->table('recovery_requests')->where('uuid', $uuid)->value('summary');
            } catch (Throwable) {
                // the summary is only shown again later; the record is written without it
            }
            $db->forgetTarget();
            $result['carried'] = $this->carryBookkeeping($names);
            $users = array_flip(array_map(fn ($r) => (int) $r->id, $live->select('SELECT id FROM users')));
            $user = fn ($id) => $id !== null && isset($users[(int) $id]) ? (int) $id : null;
            // The request's row lived in the database that is now the previous one; the new database gets its record.
            $live->table('recovery_requests')->insert([
                'uuid' => $uuid, 'mode' => 'restore', 'status' => 'COMPLETED',
                'requested_by' => $user($row['requested_by'] ?? null), 'confirmed_by' => $user($row['confirmed_by'] ?? null),
                'key_id' => $row['key_id'] ?? null, 'summary' => $summary,
                'result' => json_encode($this->publicResult($result) + ['previous_database' => $names['prev_db']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'previous_database' => $names['prev_db'], 'previous_files' => basename((string) $names['prev_dir']),
                'created_at' => $row['created_at'] ?? DB::raw('now()'), 'validated_at' => $row['validated_at'] ?? null,
                'confirmed_at' => $row['confirmed_at'] ?? null, 'started_at' => $row['started_at'] ?? null,
                'finished_at' => DB::raw('now()'), 'expires_at' => $row['expires_at'] ?? DB::raw('now()'),
            ]);
        }
        if ($live->selectOne("SELECT 1 AS found FROM ops_events WHERE kind = 'recovery.completed' AND detail->>'request' = ?", [$uuid]) === null) {
            OpsEvent::record($connection, 'recovery.completed', null, ['request' => $uuid, 'previous_database' => $names['prev_db'], 'numbering_blocked' => $blocked]);
        }
        if ($live->selectOne("SELECT 1 AS found FROM audit_logs WHERE event = 'recovery.completed' AND subject_label = ?", [$uuid]) === null) {
            $this->audit($names['live_db'], 'recovery.completed', isset($row['requested_by']) ? (int) $row['requested_by'] : null, [
                'request' => $uuid, 'package_created_at' => $state['package_created_at'] ?? null, 'previous_database' => $names['prev_db'],
                'previous_files' => basename((string) $names['prev_dir']), 'pre_backup' => $result['pre_backup']['uuid'] ?? null,
                'numbering' => ['blocked' => $blocked, 'register' => $result['numbering']['register'] ?? null, 'raised' => $result['numbering']['raised'] ?? null],
                'backup_key' => $result['backup_key'] ?? null,
            ], $uuid);
        }
        $key = (array) ($result['backup_key'] ?? []);
        if (($key['changed'] ?? false) && $live->selectOne("SELECT 1 AS found FROM audit_logs WHERE event = 'backup.key_kept' AND subject_label = ?", [$uuid]) === null) {
            $this->audit($names['live_db'], 'backup.key_kept', isset($row['requested_by']) ? (int) $row['requested_by'] : null, [
                'request' => $uuid, 'package_key_id' => $key['restored'] ?? null, 'active_key_id' => $key['active'] ?? null,
            ], $uuid);
        }
        RecoveryFaults::check('finish.recorded');
        // The previous database keeps its own copy of the request, finished too (no key is in it: it was cleared at the start).
        try {
            DB::connection($db->target($names['prev_db']))->update("UPDATE recovery_requests SET status = 'COMPLETED', finished_at = coalesce(finished_at, now()), step = NULL WHERE uuid = ? AND status <> 'COMPLETED'", [$uuid]);
        } catch (Throwable) {
            // best effort; the new database holds the authoritative record
        }
        $db->forgetTarget();
        $dir = (string) $names['restore_dir'];
        if (is_dir($dir) && str_starts_with($dir, $this->filesRoot().'/.restore-')) {
            Package::removeTree($dir);
        }
        if ($swap !== null && $swap->request() === $uuid) {
            $swap->forget();
        }
        $this->controlEnd(RecoveryControl::COMPLETED, 'Pemulihan selesai. Semua pengguna perlu masuk lagi.'.($blocked ? ' '.ApiError::message('NUMBERING_BLOCKED') : ''), false, ['numbering_blocked' => $blocked, 'undo_pending' => false]);

        return "recovery {$uuid}: restored, previous database {$names['prev_db']}";
    }

    /**
     * Anything that goes wrong before the commit lands here. Before the switch nothing live was touched;
     * from the switch on every move is undone. Maintenance is lifted, and the temporary database and folder
     * removed, only when the live database is proven to be the previous one again and every file is back;
     * otherwise everything stays for the operator and the next iteration tries the undo again.
     *
     * @param  array<string, mixed>  $names
     */
    private function abort(RecoveryRequest $request, Throwable $e, array $names, string $phase, bool $restore): string
    {
        $failure = $this->normalizeFailure($e);
        $touched = $restore && in_array($phase, self::SWITCH_PHASES, true);
        $undone = ! $touched || $this->undoSwitch($names, $request->uuid);
        $liveOk = $undone && $this->liveIsIntact($names);
        $detail = $failure->detail;
        if ($liveOk || ! $touched) {
            $this->cleanup($names); // the live data and files were not touched, or are back: only the request's own copies go
        }
        if ($liveOk) {
            try {
                $this->failRequest($request, $failure);
            } catch (Throwable) {
                // the control file below carries the outcome
            }
        } else {
            $detail = 'the live database or files could not be verified: '.$detail;
        }
        if ($restore && $this->control !== []) {
            if ($liveOk) {
                $this->controlEnd(RecoveryControl::FAILED, 'Pemulihan gagal. '.$failure->getMessage(), false, ['undo_pending' => false]);
            } else {
                $this->controlEnd(RecoveryControl::ATTENTION, self::ATTENTION_MESSAGE, true, [
                    'undo_pending' => true, 'failure' => $failure->reason, 'failure_detail' => mb_substr(Pg::sanitize($failure->detail, $this->safeConfig()), 0, 300),
                ]);
            }
        }
        $this->quietEvent('recovery.failed', ['request' => $request->uuid, 'phase' => $phase, 'reason' => $failure->reason, 'detail' => $detail, 'live_intact' => $liveOk]);

        return "recovery {$request->uuid}: FAILED {$failure->reason} ({$phase})".($liveOk ? '' : ' MAINTENANCE KEPT');
    }

    /**
     * Whether the live name holds the database that was live before the recovery: its oid, and inside it
     * the instance and the generation it had (never the restore generation of this recovery).
     *
     * @param  array<string, mixed>  $names
     */
    private function liveIsIntact(array $names): bool
    {
        try {
            DB::purge($this->connection());
            if (! isset($names['live_oid']) || $this->db()->oid((string) $names['live_db']) !== (int) $names['live_oid']) {
                return false;
            }
            $row = DB::connection($this->connection())->selectOne('SELECT instance_id, generation::text AS generation FROM system_identity LIMIT 1');
            $instance = (string) ($names['live_instance'] ?? '');
            $generation = (string) ($names['live_generation'] ?? '');

            return $row !== null && $instance !== '' && $generation !== ''
                && hash_equals($instance, (string) $row->instance_id)
                && hash_equals($generation, (string) $row->generation)
                && ! hash_equals((string) ($names['generation'] ?? ''), (string) $row->generation);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The temporary database and folder of a request, and nothing else: the temporary name is dropped only
     * while it holds the database this request created there.
     *
     * @param  array<string, mixed>  $names
     */
    private function cleanup(array $names): void
    {
        $db = $this->db();
        try {
            $oid = $db->oid((string) $names['temp_db']);
            if ($oid !== null && (($names['temp_oid'] ?? null) === null || $oid === (int) $names['temp_oid'])) {
                $db->dropTemp((string) $names['temp_db']);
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
            $e instanceof FileSwapFailed => new RecoveryFailure(RecoveryFailure::SWITCH_FAILED, 'files: '.Pg::sanitize($e->getMessage(), $this->safeConfig())),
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
        if (! $this->switchStarted) {
            DB::connection($connection)->update('UPDATE recovery_requests SET step = ?, step_at = now() WHERE id = ?', [$key, $request->id]);
            OpsEvent::record($connection, 'recovery.'.$key, null, ['request' => $request->uuid]);
        }
        $this->tick();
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

    /**
     * @param  array<string, mixed>  $names
     * @param  array<string, mixed>  $header
     */
    private function controlStart(RecoveryRequest $request, array $names, array $header): void
    {
        $at = fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : null;
        $this->control = [
            'request' => $request->uuid, 'mode' => 'restore', 'state' => RecoveryControl::RUNNING, 'maintenance' => true,
            'phase' => 'lock', 'steps' => RecoveryControl::pendingSteps(), 'names' => $names,
            'message' => 'Sedang memulihkan data. Aplikasi tidak bisa dipakai sampai selesai.',
            'started_at' => gmdate('Y-m-d\TH:i:s\Z'), 'numbering_blocked' => false,
            // What finishing needs if this worker dies after the commit, when the request's row is in the
            // previous database only. No secret and no business data.
            'request_row' => [
                'requested_by' => $request->requested_by, 'confirmed_by' => $request->confirmed_by, 'key_id' => $request->key_id,
                'created_at' => $at($request->created_at), 'validated_at' => $at($request->validated_at), 'confirmed_at' => $at($request->confirmed_at),
                'started_at' => $at($request->started_at), 'expires_at' => $at($request->expires_at),
            ],
            'package_created_at' => (string) ($header['created_at'] ?? ''),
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
        if (! $maintenance) {
            // The web app gets CONNECT on the live database back before maintenance lifts (VS16-A); if that
            // fails, maintenance stays on and the operator sees attention instead of an app that cannot connect.
            try {
                $this->db()->appConnect($this->db()->live(), true);
            } catch (Throwable $e) {
                $this->quietEvent('recovery.app_connect_failed', ['error' => class_basename($e)]);
                [$state, $message, $maintenance] = [RecoveryControl::ATTENTION, self::ATTENTION_MESSAGE, true];
            }
        }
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
     * A worker that died mid-recovery leaves the control file RUNNING with maintenance on; an undo that
     * could not be proven leaves it in `attention` with the undo still to do. Only when no other worker holds
     * ops.lock is that state abandoned. This runs before anything touches the live database, which may be
     * renamed or missing until it is done, so only the file lock is taken (every worker holds it for the
     * whole of a recovery). A committed recovery is finished; anything else is undone.
     *
     * @return list<string>
     */
    public function resumeInterrupted(): array
    {
        if (! self::unsettled(RecoveryControl::read())) {
            return [];
        }
        $lock = null;
        try {
            $lock = OpsLock::acquireFile();
            if ($lock === null) {
                return []; // another worker is at work
            }
            $state = RecoveryControl::read();

            return self::unsettled($state) ? [$this->resume((array) $state)] : [];
        } catch (SimulatedCrash $e) {
            throw $e;
        } catch (Throwable $e) {
            return ['recovery interrupted: '.Pg::sanitize(class_basename($e).': '.$e->getMessage(), $this->safeConfig()).'; maintenance kept'];
        } finally {
            $this->control = [];
            $this->db()->forgetTarget();
            $lock?->release();
        }
    }

    /** @param  array<string, mixed>|null  $state */
    private static function unsettled(?array $state): bool
    {
        if ($state === null || ($state['unreadable'] ?? false) === true) {
            return false; // nothing to do, or a file only an operator can read
        }

        return ($state['state'] ?? '') === RecoveryControl::RUNNING
            || (($state['state'] ?? '') === RecoveryControl::ATTENTION && ($state['undo_pending'] ?? false) === true);
    }

    /** @param  array<string, mixed>  $state */
    private function resume(array $state): string
    {
        $this->control = $state;
        $names = (array) ($state['names'] ?? []);
        $uuid = (string) ($state['request'] ?? '');
        foreach (['live_db', 'temp_db', 'prev_db', 'restore_dir', 'prev_dir', 'live_oid', 'live_instance', 'live_generation', 'generation'] as $key) {
            if (! isset($names[$key]) || $names[$key] === '' || $uuid === '') {
                $this->controlEnd(RecoveryControl::ATTENTION, self::ATTENTION_MESSAGE, true, ['undo_pending' => false]);

                return 'recovery interrupted: names unknown, maintenance kept';
            }
        }
        if (($state['phase'] ?? '') === 'committed') {
            return $this->finishCommitted($state);
        }

        $retry = ($state['state'] ?? '') === RecoveryControl::ATTENTION;
        $reason = (string) ($state['failure'] ?? RecoveryFailure::WORKER_RESTART);
        if (! $this->undoSwitch($names, $uuid) || ! $this->liveIsIntact($names)) {
            $this->controlEnd(RecoveryControl::ATTENTION, self::ATTENTION_MESSAGE, true, ['undo_pending' => true, 'failure' => $reason]);

            return 'recovery interrupted: live state not verified, maintenance kept';
        }
        $this->cleanup($names);
        try {
            $request = RecoveryRequest::on($this->connection())->where('uuid', $uuid)->first();
            if ($request !== null) {
                $this->failRequest($request, new RecoveryFailure($reason, (string) ($state['failure_detail'] ?? '')));
            }
        } catch (Throwable) {
            // the request's record is bookkeeping; the live data is verified
        }
        $this->controlEnd(
            RecoveryControl::FAILED,
            $retry ? 'Pemulihan gagal dan sudah dibatalkan. Data lama tetap dipakai.' : 'Pemulihan terhenti karena pekerja dimulai ulang. Data lama tetap dipakai.',
            false,
            ['undo_pending' => false],
        );

        return 'recovery interrupted: rolled back, maintenance lifted';
    }

    /**
     * Requests left in VALIDATING or RUNNING by a worker that died; their recovery, if any, is settled by
     * now (process() goes no further while it is not). They fail with WORKER_RESTART and their temporary
     * database and folder go.
     *
     * @return list<string>
     */
    private function failStuck(): array
    {
        $connection = $this->connection();
        if ((int) DB::connection($connection)->selectOne("SELECT count(*) AS n FROM recovery_requests WHERE status IN ('VALIDATING', 'RUNNING')")->n === 0) {
            return [];
        }
        try {
            $lock = OpsLock::acquire($connection, 0, 1);
        } catch (BackupFailure) {
            return []; // somebody is working: not abandoned
        }
        $notes = [];
        try {
            foreach (RecoveryRequest::on($connection)->whereIn('status', [RecoveryRequest::VALIDATING, RecoveryRequest::RUNNING])->get() as $request) {
                $names = (array) ($request->result['names'] ?? []);
                if (isset($names['temp_db'], $names['restore_dir'])) {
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
}
