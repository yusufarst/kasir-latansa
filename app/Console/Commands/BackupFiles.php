<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * app:backup-files (COMMON-STANDARD §12.5, docs/07 §6): rclone sync of the files volume to
 * offsite:{KASIR_FILES_BUCKET}/files/current/. Files replaced or deleted since the last run move to
 * files/deleted/<date>/, and dated folders older than 90 days are purged. Until D-09 is configured
 * it logs a warning and copies nothing, so the gap stays visible.
 */
class BackupFiles extends Command
{
    protected $signature = 'app:backup-files';

    protected $description = 'Copy the files volume to the off-server bucket (rclone)';

    private const TIMEOUT = 3600;

    public function handle(): int
    {
        $bucket = trim((string) config('kasir.files_bucket'), " /\t\n");
        if ($bucket === '' || ! config('kasir.offsite_configured')) {
            Log::warning('app:backup-files skipped: the off-server bucket (D-09) is not configured.');
            $this->warn('Skipped: the off-server bucket (D-09) is not configured.');

            return self::SUCCESS;
        }

        $today = CarbonImmutable::now(config('kasir.business_tz'));
        $base = "offsite:{$bucket}/files";
        $source = storage_path('app/private');

        $sync = Process::timeout(self::TIMEOUT)->run([
            'rclone', 'sync', $source, "{$base}/current",
            '--backup-dir', "{$base}/deleted/{$today->toDateString()}",
            '--s3-no-check-bucket', '--stats-one-line', '--stats', '0', '--log-level', 'NOTICE',
        ]);
        if ($sync->failed()) {
            Log::error('app:backup-files failed: rclone sync exited with '.$sync->exitCode().'.', ['stderr' => mb_substr($sync->errorOutput(), -2000)]);
            $this->error('rclone sync failed.');

            return self::FAILURE;
        }

        // Retention of replaced and deleted files: dated folders older than 90 days.
        $cutoff = $today->subDays((int) config('kasir.deleted_files_days'))->toDateString();
        $list = Process::timeout(self::TIMEOUT)->run(['rclone', 'lsf', '--dirs-only', "{$base}/deleted"]);
        $purged = 0;
        if ($list->successful()) {
            foreach (preg_split('/\R/', trim($list->output())) ?: [] as $entry) {
                if (preg_match('#^(\d{4}-\d{2}-\d{2})/$#', trim($entry), $m) && $m[1] < $cutoff) {
                    $purge = Process::timeout(self::TIMEOUT)->run(['rclone', 'purge', "{$base}/deleted/{$m[1]}"]);
                    $purge->successful() ? $purged++ : Log::warning("app:backup-files could not purge files/deleted/{$m[1]}.");
                }
            }
        } elseif ($list->exitCode() !== 3) { // 3: no folder yet, nothing was ever replaced or deleted
            Log::warning('app:backup-files could not list files/deleted for retention.');
        }

        $this->info("Files copied to {$base}/current; {$purged} expired folder(s) purged.");

        return self::SUCCESS;
    }
}
