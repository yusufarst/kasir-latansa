<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupQueue;
use Illuminate\Console\Command;

/**
 * kasir:backup-now (docs/09 §5 step 6, §6.4): queues a backup for the ops worker. The operator runs
 * it with `--kind=pre-migration` before an authorized migration; the owner's button does the same
 * for kind `manual`. It only queues: the worker makes and verifies the package.
 */
class KasirBackupNow extends Command
{
    protected $signature = 'kasir:backup-now {--kind=manual : manual, pre-migration or pre-recovery}';

    protected $description = 'Queue a backup for the ops worker and print its uuid';

    public function handle(): int
    {
        $kind = (string) $this->option('kind');
        if (! in_array($kind, ['manual', 'pre-migration', 'pre-recovery'], true)) {
            $this->error('Kind must be manual, pre-migration or pre-recovery.');

            return self::INVALID;
        }
        $run = BackupQueue::push($kind, null, (string) config('backup.ops_connection'));
        $this->line($run->uuid);
        $this->comment('Queued. The ops worker (kasir:ops) makes and verifies the package; a run is usable once its status is VERIFIED.');

        return self::SUCCESS;
    }
}
