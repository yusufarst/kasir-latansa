<?php

namespace App\Support\Backup;

use App\Models\BackupRun;
use App\Models\OpsStatus;
use App\Support\Backup\Recovery\RecoveryWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One iteration of the ops worker (`kasir:ops`, docs/09 §3): heartbeat, orphaned runs, recovery
 * requests, the daily backup, queued backups and retention. The command only loops over iterate().
 * There is exactly one worker process; its database work all goes through the ops connection.
 */
final class OpsWorker
{
    private ?float $lastBeat = null;

    private ?RecoveryWorker $recovery = null;

    public function __construct(private readonly BackupEngine $engine = new BackupEngine) {}

    /** @return list<string> what happened, for the command's output */
    public function iterate(): array
    {
        // An interrupted recovery first: until it is settled the live database may be renamed or missing.
        $notes = $this->recovery()->resumeInterrupted();
        $this->heartbeat();
        if (($orphans = $this->recoverOrphans()) > 0) {
            $notes[] = "{$orphans} interrupted backup run(s) marked FAILED";
        }
        array_push($notes, ...$this->processRecoveryRequests());
        if (($daily = $this->scheduleDaily()) !== null) {
            $notes[] = "daily backup queued: {$daily->uuid}";
        }
        foreach ($this->runQueued() as $run) {
            $notes[] = "backup {$run->uuid} ({$run->kind}): {$run->status}".($run->failure_reason !== null ? " {$run->failure_reason}" : '');
        }

        return $notes;
    }

    /**
     * Writes the heartbeat and the backups volume's disk figures (docs/09 §11). Without $force it
     * writes at most once per `backup.worker.heartbeat_seconds`, so it can be called freely from long steps.
     */
    public function heartbeat(bool $force = false): void
    {
        $now = microtime(true);
        if (! $force && $this->lastBeat !== null && $now - $this->lastBeat < (int) config('backup.worker.heartbeat_seconds')) {
            return;
        }
        $this->lastBeat = $now;
        $volume = BackupEngine::existingDir((string) config('backup.backups_path'));
        $free = $volume === null ? false : @disk_free_space($volume);
        $total = $volume === null ? false : @disk_total_space($volume);
        DB::connection($this->connection())->statement(<<<'SQL'
            INSERT INTO ops_status (id, last_heartbeat_at, worker_version, backups_free_bytes, backups_total_bytes, updated_at)
            VALUES (?, now(), ?, ?, ?, now())
            ON CONFLICT (id) DO UPDATE SET last_heartbeat_at = now(), worker_version = EXCLUDED.worker_version,
                backups_free_bytes = EXCLUDED.backups_free_bytes, backups_total_bytes = EXCLUDED.backups_total_bytes, updated_at = now()
            SQL, [OpsStatus::ID, mb_substr((string) config('kasir.version'), 0, 40), $free === false ? null : (int) $free, $total === false ? null : (int) $total]);
    }

    /**
     * A RUNNING run with no worker behind it (the worker was stopped mid-run) would block the day's
     * backup for good. When the advisory lock is free nobody is running one, so such a run is failed.
     * The grace period covers a run that was just claimed and has not taken its locks yet.
     */
    public function recoverOrphans(): int
    {
        $db = DB::connection($this->connection());
        if (! OpsLock::tryAdvisory($db)) {
            return 0;
        }
        $count = 0;
        try {
            $cutoff = Carbon::now('UTC')->subSeconds((int) config('backup.worker.orphan_after_seconds'));
            foreach (BackupRun::on($this->connection())->where('status', BackupRun::RUNNING)->where('started_at', '<', $cutoff->toIso8601String())->get() as $run) {
                $this->engine->fail($run, BackupFailure::WORKER_RESTART, 'The worker stopped while this backup was running');
                $count++;
            }
        } finally {
            OpsLock::unlockAdvisory($db);
        }

        return $count;
    }

    /**
     * Picks up `recovery_requests` (validation, restore drill and recovery of docs/09 §9, §9.1) and runs
     * their fixed steps. The recovery worker is one object for the life of the process: it holds the
     * sealing key that the Owner's recovery code is sealed to.
     *
     * @return list<string> what happened, for the command's output
     */
    public function processRecoveryRequests(): array
    {
        return $this->recovery()->process();
    }

    public function recovery(): RecoveryWorker
    {
        return $this->recovery ??= new RecoveryWorker($this, $this->engine);
    }

    /**
     * Creates today's daily backup (business date) once the daily time has passed and none is queued,
     * running, verified or pruned for the date. After a failure it retries every
     * `daily_retry_minutes`, at most `daily_max_attempts` times per date.
     */
    public function scheduleDaily(?Carbon $now = null): ?BackupRun
    {
        $zone = (string) config('kasir.business_tz');
        $local = ($now ?? Carbon::now('UTC'))->copy()->setTimezone($zone);
        [$hour, $minute] = array_map('intval', explode(':', (string) config('backup.daily_at')));
        if ($local->lessThan($local->copy()->setTime($hour, $minute))) {
            return null;
        }
        $start = $local->copy()->startOfDay()->utc();
        $runs = BackupRun::on($this->connection())->where('kind', 'daily')
            ->where('queued_at', '>=', $start->toIso8601String())->where('queued_at', '<', $start->copy()->addDay()->toIso8601String())->get();
        if ($runs->contains(fn ($run) => $run->status !== BackupRun::FAILED)) {
            return null;
        }
        if ($runs->count() >= (int) config('backup.worker.daily_max_attempts')) {
            return null;
        }
        $lastFailure = $runs->max('finished_at');
        if ($lastFailure !== null && $lastFailure->greaterThan($local->copy()->subMinutes((int) config('backup.worker.daily_retry_minutes')))) {
            return null;
        }

        return BackupQueue::push('daily', null, $this->connection());
    }

    /**
     * Claims queued runs one at a time (`FOR UPDATE SKIP LOCKED`) and runs each; after a verified
     * one the retention policy is applied.
     *
     * @return list<BackupRun> the runs that were run
     */
    public function runQueued(): array
    {
        $done = [];
        while (($run = $this->claim()) !== null) {
            $done[] = $this->engine->run($run, fn () => $this->heartbeat());
            if ($run->status === BackupRun::VERIFIED) {
                Retention::apply($this->connection());
            }
            $this->heartbeat();
        }

        return $done;
    }

    private function claim(): ?BackupRun
    {
        $connection = $this->connection();

        return DB::connection($connection)->transaction(function () use ($connection) {
            $run = BackupRun::on($connection)->where('status', BackupRun::QUEUED)->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($run !== null) {
                $run->newQuery()->whereKey($run->id)->update(['status' => BackupRun::RUNNING, 'started_at' => DB::raw('now()')]);
                $run->refresh();
            }

            return $run;
        });
    }

    private function connection(): string
    {
        return (string) config('backup.ops_connection');
    }
}
