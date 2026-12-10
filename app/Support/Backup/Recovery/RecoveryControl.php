<?php

namespace App\Support\Backup\Recovery;

/**
 * `control/recovery.json` (docs/09 §3, §9 step 6): the maintenance switch and the progress of a
 * recovery. The worker writes it (atomically: a temporary file in the same folder, then a rename); the
 * web app only reads it, from a read-only mount, on every request, so the answer follows the file and
 * never the database, which a recovery replaces. Nothing in it is business data: the public progress
 * page (SCR-MAINTENANCE) shows the step labels, the state and a generic message.
 *
 * `names` is for the worker's own crash recovery (the temporary and previous database names) and is
 * never sent to the browser.
 */
final class RecoveryControl
{
    public const FILE = 'recovery.json';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    /** Maintenance stays on: the live data is not known to be intact and an operator must look. */
    public const ATTENTION = 'attention';

    /** The steps of a restore, in order (generic labels for the public page). */
    public const STEPS = [
        'lock' => 'Mengunci aplikasi',
        'backup' => 'Membuat backup sebelum pemulihan',
        'extract' => 'Membuka paket backup',
        'restore' => 'Memulihkan ke database sementara',
        'validate' => 'Memeriksa hasil pemulihan',
        'numbering' => 'Menyesuaikan penomoran',
        'switch' => 'Mengganti data',
        'verify' => 'Memeriksa data baru',
    ];

    public static function path(): string
    {
        return rtrim((string) config('backup.control_path'), '/').'/'.self::FILE;
    }

    /**
     * The state, or null when there is no file. A file that cannot be read or parsed comes back as
     * `['state' => 'attention', 'maintenance' => true, 'unreadable' => true]`: an unknown state fails closed.
     *
     * @return array<string, mixed>|null
     */
    public static function read(): ?array
    {
        $path = self::path();
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $state = $raw === false ? null : json_decode($raw, true);
        if (! is_array($state) || ! is_string($state['state'] ?? null)) {
            return ['state' => self::ATTENTION, 'maintenance' => true, 'unreadable' => true, 'steps' => [], 'message' => 'Status pemulihan tidak terbaca. Hubungi operator.'];
        }

        return $state;
    }

    /** The state while the maintenance switch is on, else null. */
    public static function maintenance(): ?array
    {
        $state = self::read();

        return $state !== null && ($state['maintenance'] ?? false) === true ? $state : null;
    }

    /** @param  array<string, mixed>  $state */
    public static function write(array $state): void
    {
        $state['version'] = 1;
        $state['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
        self::atomic(self::path(), (string) json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Removes the file: no recovery is running and none is recent. */
    public static function clear(): void
    {
        $path = self::path();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * What the public page may see: the state, generic step labels and a message. No request id, no names.
     *
     * @return array{state: string, mode: ?string, steps: list<array{key: string, label: string, status: string}>, message: ?string, started_at: ?string, updated_at: ?string, numbering_blocked: bool}
     */
    public static function publicView(?array $state): array
    {
        if ($state === null) {
            return ['state' => 'idle', 'mode' => null, 'steps' => [], 'message' => null, 'started_at' => null, 'updated_at' => null, 'numbering_blocked' => false];
        }
        $steps = [];
        foreach ((array) ($state['steps'] ?? []) as $step) {
            if (is_array($step) && isset($step['key'], $step['label'], $step['status'])) {
                $steps[] = ['key' => (string) $step['key'], 'label' => (string) $step['label'], 'status' => (string) $step['status']];
            }
        }

        return [
            'state' => (string) $state['state'],
            'mode' => isset($state['mode']) ? (string) $state['mode'] : null,
            'steps' => $steps,
            'message' => isset($state['message']) ? (string) $state['message'] : null,
            'started_at' => isset($state['started_at']) ? (string) $state['started_at'] : null,
            'updated_at' => isset($state['updated_at']) ? (string) $state['updated_at'] : null,
            'numbering_blocked' => (bool) ($state['numbering_blocked'] ?? false),
        ];
    }

    /** @return list<array{key: string, label: string, status: string}> every step pending */
    public static function pendingSteps(): array
    {
        return array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'status' => 'pending'], array_keys(self::STEPS), array_values(self::STEPS));
    }

    /**
     * Writes $content to $path through a temporary file in the same folder, so a reader never sees half of
     * it, and makes it durable: the file is flushed to disk before the rename and the folder after it, so
     * after a power cut or a killed worker the file holds either the old or the new state, never neither.
     */
    public static function atomic(string $path, string $content, int $mode = 0644): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Cannot create the control folder');
        }
        $temp = $dir.'/.'.basename($path).'.'.bin2hex(random_bytes(4)).'.tmp';
        $out = @fopen($temp, 'xb');
        if ($out === false) {
            throw new \RuntimeException('Cannot write the control file');
        }
        $written = fwrite($out, $content) === strlen($content) && fflush($out) && fsync($out);
        fclose($out);
        if (! $written) {
            @unlink($temp);
            throw new \RuntimeException('Cannot write the control file');
        }
        @chmod($temp, $mode); // 0644: the web container reads the control file as another user
        if (! rename($temp, $path)) {
            @unlink($temp);
            throw new \RuntimeException('Cannot replace the control file');
        }
        $folder = @fopen($dir, 'r');
        if ($folder !== false) {
            @fsync($folder); // the rename itself; best effort where the platform cannot sync a folder
            fclose($folder);
        }
    }
}
