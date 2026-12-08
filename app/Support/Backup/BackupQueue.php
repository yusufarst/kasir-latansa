<?php

namespace App\Support\Backup;

use App\Models\BackupRun;
use App\Models\OpsEvent;
use Illuminate\Support\Str;

/** Puts a backup run in the queue for the ops worker to pick up (docs/09 §6.4, §7 step 1). */
final class BackupQueue
{
    /** @param string|null $connection null = the default connection (the web app) */
    public static function push(string $kind, ?int $requestedBy = null, ?string $connection = null): BackupRun
    {
        if (! in_array($kind, BackupRun::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown backup kind: {$kind}");
        }
        $run = BackupRun::on($connection)->create([
            'uuid' => (string) Str::uuid(),
            'kind' => $kind,
            'status' => BackupRun::QUEUED,
            'requested_by' => $requestedBy,
        ]);
        OpsEvent::record($connection, 'backup.queued', $run->id, ['kind' => $kind]);

        return $run->refresh();
    }
}
