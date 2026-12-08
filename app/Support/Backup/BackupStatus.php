<?php

namespace App\Support\Backup;

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\BackupTransfer;
use App\Models\OpsStatus;
use Illuminate\Support\Carbon;

/**
 * What Backup & Pemulihan shows (docs/09 §6.4, §11), read with the web app's own login. Times are
 * UTC ISO 8601 strings ("2026-12-05T19:00:00Z"); the page formats them in the business time zone.
 */
final class BackupStatus
{
    public const NO_KEY = 'NO_KEY';

    public const BACKUP_FAILED = 'BACKUP_FAILED';

    public const BACKUP_OVERDUE = 'BACKUP_OVERDUE';

    public const EXTERNAL_OVERDUE = 'EXTERNAL_OVERDUE';

    public const DISK_HIGH = 'DISK_HIGH';

    public const WORKER_STALE = 'WORKER_STALE';

    public const PER_PAGE = 20;

    public function __construct(private readonly ?Carbon $now = null) {}

    /**
     * The status cards and warnings.
     *
     * @return array{
     *     key: array{set: bool, key_id: ?string},
     *     last_automatic: ?array<string, mixed>,
     *     last_external: ?array<string, mixed>,
     *     last_verified: ?array<string, mixed>,
     *     disk: array{free_bytes: ?int, total_bytes: ?int, used_percent: ?float},
     *     worker: array{last_heartbeat_at: ?string, version: ?string},
     *     warnings: list<string>
     * }
     */
    public function summary(): array
    {
        $now = $this->now();
        $key = BackupEncryptionKey::query()->where('active', true)->first(['key_id']);
        $automatic = BackupRun::query()->where('kind', 'daily')->orderByDesc('id')->first();
        $verified = BackupRun::query()->where('status', BackupRun::VERIFIED)->orderByDesc('finished_at')->orderByDesc('id')->first();
        $external = BackupTransfer::query()->with('run:id,uuid')->whereIn('stage', ['FILE_VERIFIED', 'EXTERNAL_CONFIRMED'])->orderByDesc('created_at')->orderByDesc('id')->first();
        $latestFinished = BackupRun::query()->whereIn('status', [BackupRun::VERIFIED, BackupRun::FAILED])->orderByDesc('finished_at')->orderByDesc('id')->first(['id', 'status']);
        $ops = OpsStatus::query()->find(OpsStatus::ID);

        $free = $ops?->backups_free_bytes;
        $total = $ops?->backups_total_bytes;
        $used = $free !== null && $total !== null && $total > 0 ? round(($total - $free) / $total * 100, 1) : null;

        $warnings = [];
        if ($key === null) {
            $warnings[] = self::NO_KEY;
        }
        if ($latestFinished?->status === BackupRun::FAILED) {
            $warnings[] = self::BACKUP_FAILED;
        }
        if ($verified === null || $verified->finished_at->lessThan($now->copy()->subHours((int) config('backup.warn.backup_overdue_hours')))) {
            $warnings[] = self::BACKUP_OVERDUE;
        }
        if ($external === null || $external->created_at->lessThan($now->copy()->subDays((int) config('backup.warn.external_overdue_days')))) {
            $warnings[] = self::EXTERNAL_OVERDUE;
        }
        if ($used !== null && $used > (int) config('backup.warn.disk_high_percent')) {
            $warnings[] = self::DISK_HIGH;
        }
        $beat = $ops?->last_heartbeat_at;
        if ($beat === null || $beat->lessThan($now->copy()->subSeconds((int) config('backup.warn.worker_stale_seconds')))) {
            $warnings[] = self::WORKER_STALE;
        }

        return [
            'key' => ['set' => $key !== null, 'key_id' => $key?->key_id],
            'last_automatic' => $automatic === null ? null : $this->runSummary($automatic),
            'last_verified' => $verified === null ? null : $this->runSummary($verified),
            'last_external' => $external === null ? null : [
                'stage' => $external->stage,
                'method' => $external->method,
                'drive_label' => $external->drive_label,
                'at' => $this->iso($external->created_at),
                'backup_uuid' => $external->run?->uuid,
            ],
            'disk' => ['free_bytes' => $free, 'total_bytes' => $total, 'used_percent' => $used],
            'worker' => ['last_heartbeat_at' => $this->iso($beat), 'version' => $ops?->worker_version],
            'warnings' => $warnings,
        ];
    }

    /**
     * Backups, newest first, 20 to a page, each with its transfer stages in order.
     *
     * @return array{data: list<array<string, mixed>>, page: int, per_page: int, total: int, last_page: int}
     */
    public function history(int $page = 1): array
    {
        $paginator = BackupRun::query()->with('transfers')->orderByDesc('id')->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'data' => $paginator->getCollection()->map(fn (BackupRun $run) => $this->runSummary($run) + [
                'transfers' => $run->transfers->map(fn (BackupTransfer $t) => [
                    'id' => $t->id,
                    'method' => $t->method,
                    'stage' => $t->stage,
                    'sha256' => $t->sha256,
                    'drive_label' => $t->drive_label,
                    'reason' => $t->reason,
                    'user_id' => $t->user_id,
                    'at' => $this->iso($t->created_at),
                ])->all(),
            ])->all(),
            'page' => $paginator->currentPage(),
            'per_page' => self::PER_PAGE,
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    /** @return array<string, mixed> */
    private function runSummary(BackupRun $run): array
    {
        return [
            'uuid' => $run->uuid,
            'kind' => $run->kind,
            'status' => $run->status,
            'key_id' => $run->key_id,
            'file_name' => $run->file_name,
            'size' => $run->size,
            'sha256' => $run->sha256,
            'failure_reason' => $run->failure_reason,
            'queued_at' => $this->iso($run->queued_at),
            'started_at' => $this->iso($run->started_at),
            'finished_at' => $this->iso($run->finished_at),
        ];
    }

    private function iso(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : Carbon::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function now(): Carbon
    {
        return $this->now ?? Carbon::now('UTC');
    }
}
