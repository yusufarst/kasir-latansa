<?php

namespace App\Support\Backup;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * The PostgreSQL client tools, run without ever putting a credential on a command line: the login
 * travels in PG* environment variables of the child process only (docs/09 §2.2).
 */
final class Pg
{
    public const DETAIL_MAX = 300;

    /** Path of a client tool: backup.pg_bin when set, else found on PATH. */
    public static function binary(string $tool): string
    {
        $dir = (string) config('backup.pg_bin');

        return $dir === '' ? $tool : rtrim($dir, '/').'/'.$tool;
    }

    /**
     * @param  array<string, mixed>  $config  a resolved connection config (DB::connection()->getConfig())
     * @return array<string, string>
     */
    public static function environment(array $config): array
    {
        $env = [
            'PGHOST' => (string) ($config['host'] ?? ''),
            'PGPORT' => (string) ($config['port'] ?? '5432'),
            'PGDATABASE' => (string) ($config['database'] ?? ''),
            'PGUSER' => (string) ($config['username'] ?? ''),
            'PGPASSWORD' => (string) ($config['password'] ?? ''),
            'PGCONNECT_TIMEOUT' => '15',
            'PGAPPNAME' => 'kasir-backup',
        ];
        if (! empty($config['sslmode'])) {
            $env['PGSSLMODE'] = (string) $config['sslmode'];
        }

        return $env;
    }

    /** @return array<string, mixed> */
    public static function connectionConfig(string $connection): array
    {
        return DB::connection($connection)->getConfig();
    }

    /**
     * Runs a client tool to the end and returns the process. The optional $tick is called about
     * once a second while it runs (the worker's heartbeat), so a long dump never looks like a dead worker.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    public static function run(array $command, array $env = [], ?\Closure $tick = null): Process
    {
        $process = new Process($command, null, $env, null, (float) config('backup.process_timeout'));
        $process->start();
        $lastTick = microtime(true);
        while ($process->isRunning()) {
            $process->checkTimeout();
            if ($tick !== null && microtime(true) - $lastTick >= 1.0) {
                $tick();
                $lastTick = microtime(true);
            }
            usleep(50_000);
        }

        return $process;
    }

    /**
     * A short, single-line message that is safe to store and show: the database password and any
     * user:password@ part of a URL are masked, control characters removed, length capped.
     *
     * @param  array<string, mixed>  $config
     */
    public static function sanitize(string $text, array $config = []): string
    {
        $text = mb_scrub($text);
        $password = (string) ($config['password'] ?? '');
        if ($password !== '') {
            $text = str_replace($password, '***', $text);
        }
        $text = preg_replace('~(\w+://[^:@/\s]+:)[^@\s]*@~', '$1***@', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', trim($text)) ?? '';
        $text = preg_replace('/[^\PC]/u', '', $text) ?? '';

        return mb_substr($text, 0, self::DETAIL_MAX);
    }
}
