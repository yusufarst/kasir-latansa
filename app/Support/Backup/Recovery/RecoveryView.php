<?php

namespace App\Support\Backup\Recovery;

use App\Models\BackupRun;
use App\Models\BackupUpload;
use App\Models\RecoveryRequest;
use App\Support\Backup\BackupFiles;
use App\Support\Backup\Uploads;
use Illuminate\Support\Carbon;

/**
 * What the Owner's pages are given about recovery (SCR-RECOVERY and the start form on SCR-BACKUP): plain
 * arrays, built from the model without its sealed key. Times are UTC ISO 8601 strings; the page formats them.
 */
final class RecoveryView
{
    public const WORKING = [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATING, RecoveryRequest::CONFIRMED, RecoveryRequest::RUNNING];

    /** @return array<string, mixed> */
    public static function for(RecoveryRequest $request): array
    {
        $request->loadMissing(['run:id,uuid,kind,file_name,size,finished_at', 'upload:id,uuid,original_name,size,header,completed_at']);
        $expired = in_array($request->status, [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATED], true) && $request->expires_at->isPast();
        $status = $expired ? RecoveryRequest::EXPIRED : $request->status;
        $result = (array) ($request->result ?? []);

        return [
            'uuid' => $request->uuid,
            'mode' => $request->mode,
            'status' => $status,
            'step' => $request->step,
            'steps' => self::steps($request, $status),
            'source' => self::source($request),
            'summary' => $request->summary,
            'checks' => array_values((array) ($result['checks'] ?? [])),
            'numbering' => $result['numbering'] ?? null,
            'backup_key' => isset($result['backup_key']) ? ['changed' => (bool) ($result['backup_key']['changed'] ?? false), 'active' => $result['backup_key']['active'] ?? null] : null,
            'pre_backup' => isset($result['pre_backup']['file_name']) ? ['file_name' => $result['pre_backup']['file_name']] : null,
            'previous_database' => $request->previous_database ?? ($result['previous_database'] ?? null),
            'previous_files' => $request->previous_files,
            'failure' => $status === RecoveryRequest::FAILED ? [
                'reason' => $request->failure_reason,
                'message' => RecoveryFailure::display($request->failure_reason, $request->failure_detail),
            ] : null,
            'can_confirm' => $status === RecoveryRequest::VALIDATED,
            'can_cancel' => in_array($status, [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATING, RecoveryRequest::VALIDATED], true),
            'working' => in_array($status, self::WORKING, true),
            'created_at' => self::iso($request->created_at),
            'validated_at' => self::iso($request->validated_at),
            'confirmed_at' => self::iso($request->confirmed_at),
            'finished_at' => self::iso($request->finished_at),
            'expires_at' => self::iso($request->expires_at),
        ];
    }

    /**
     * The steps this request goes through, with where it is. A drill has no maintenance and no backup first.
     *
     * @return list<array{key: string, label: string, status: string}>
     */
    private static function steps(RecoveryRequest $request, string $status): array
    {
        $keys = $request->mode === 'drill' ? ['extract', 'restore', 'validate', 'numbering'] : array_keys(RecoveryControl::STEPS);
        $at = $request->step === null ? null : array_search($request->step, $keys, true);
        $out = [];
        foreach ($keys as $i => $key) {
            $state = match (true) {
                $status === RecoveryRequest::COMPLETED => 'done',
                $at === null || $at === false => 'pending',
                $i < $at => 'done',
                $i === $at => $status === RecoveryRequest::FAILED ? 'failed' : 'running',
                default => 'pending',
            };
            $out[] = ['key' => $key, 'label' => RecoveryControl::STEPS[$key], 'status' => $state];
        }

        return $out;
    }

    /** @return array{type: string, label: string, size: ?int, created_at: ?string}|null */
    private static function source(RecoveryRequest $request): ?array
    {
        if ($request->run !== null) {
            return ['type' => 'backup', 'label' => (string) $request->run->file_name, 'size' => $request->run->size, 'created_at' => self::iso($request->run->finished_at)];
        }
        if ($request->upload !== null) {
            return ['type' => 'upload', 'label' => $request->upload->original_name, 'size' => $request->upload->size, 'created_at' => $request->upload->header['created_at'] ?? null];
        }

        return null;
    }

    /**
     * What the start form offers: verified packages on the server, finished uploads, the active request,
     * whether the worker can receive a code, and the date of the last passed drill.
     *
     * @return array<string, mixed>
     */
    public static function startForm(): array
    {
        $runs = BackupRun::query()->where('status', BackupRun::VERIFIED)->orderByDesc('finished_at')->orderByDesc('id')->limit(30)->get()
            ->filter(fn (BackupRun $run) => BackupFiles::availablePath($run) !== null)
            ->map(fn (BackupRun $run) => [
                'type' => 'backup', 'uuid' => $run->uuid, 'kind' => $run->kind, 'label' => $run->file_name, 'size' => $run->size,
                'key_id' => $run->key_id, 'created_at' => self::iso($run->finished_at),
            ])->values()->all();
        $uploads = BackupUpload::query()->where('status', BackupUpload::COMPLETE)->where('expires_at', '>', now())->orderByDesc('completed_at')->limit(10)->get()
            ->filter(fn (BackupUpload $upload) => Uploads::finalPathIfValid($upload) !== null)
            ->map(fn (BackupUpload $upload) => [
                'type' => 'upload', 'uuid' => $upload->uuid, 'kind' => $upload->header['kind'] ?? null, 'label' => $upload->original_name, 'size' => $upload->size,
                'key_id' => $upload->header['key_id'] ?? null, 'created_at' => $upload->header['created_at'] ?? null, 'expires_at' => self::iso($upload->expires_at),
            ])->values()->all();
        $active = RecoveryRequest::query()->safe()->whereIn('status', RecoveryRequest::ACTIVE)->orderBy('id')->first();
        $drill = RecoveryRequest::query()->safe()->where('mode', 'drill')->where('status', RecoveryRequest::COMPLETED)->orderByDesc('finished_at')->first();

        return [
            'sources' => $runs,
            'uploads' => $uploads,
            'active' => $active === null ? null : ['uuid' => $active->uuid, 'mode' => $active->mode, 'status' => $active->status],
            'last_drill_at' => self::iso($drill?->finished_at),
            'worker_ready' => RecoverySeal::current() !== null,
            'password_recent' => time() - (int) session('auth.password_confirmed_at', 0) <= (int) config('auth.password_timeout'),
            'upload' => ['max_bytes' => (int) config('backup.upload.max_bytes')],
        ];
    }

    private static function iso(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : Carbon::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
