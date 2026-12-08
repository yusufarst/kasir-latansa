<?php

namespace App\Console\Commands;

use App\Support\Backup\OpsWorker;
use App\Support\Backup\Pg;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * kasir:ops (docs/09 §3): the ops worker. A long-running loop with no port and no HTTP: heartbeat,
 * the daily backup, queued backups, retention and (later) recovery requests, one iteration every
 * few seconds. SIGTERM and SIGINT end it between iterations. It runs as `kasir_ops`.
 */
class KasirOps extends Command
{
    protected $signature = 'kasir:ops {--once : Run one iteration and exit (tests, diagnostics)}';

    protected $description = 'Run the ops worker: daily backup, queued backups, retention and the heartbeat';

    private bool $stop = false;

    public function handle(OpsWorker $worker): int
    {
        DB::connection((string) config('backup.ops_connection'))->disableQueryLog();
        $once = (bool) $this->option('once');
        if (! $once && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function () {
                    $this->stop = true;
                });
            }
        }

        $failed = false;
        do {
            try {
                foreach ($worker->iterate() as $note) {
                    $this->line($note);
                }
            } catch (\Throwable $e) {
                $failed = true;
                report($e);
                $this->error('Ops iteration failed: '.Pg::sanitize(class_basename($e).': '.$e->getMessage(), DB::connection((string) config('backup.ops_connection'))->getConfig()));
                DB::purge((string) config('backup.ops_connection')); // reconnect on the next iteration
            }
            if (! $once) {
                $this->nap((float) config('backup.worker.tick_seconds'));
            }
        } while (! $once && ! $this->stop);

        return $once && $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Sleeps in short slices so a signal ends the wait within a fraction of a second. */
    private function nap(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (! $this->stop && microtime(true) < $until) {
            usleep(200_000);
        }
    }
}
