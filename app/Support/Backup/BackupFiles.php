<?php

namespace App\Support\Backup;

use App\Models\BackupRun;

/**
 * Where a backup package may be read from (docs/09 §7): only a regular file directly inside the
 * backups folder, named by `backup_runs.file_name`. A name that carries a path, a link in place of
 * the file, or a file that resolves outside the folder is treated as missing.
 */
final class BackupFiles
{
    /** A plain file name ending in `.klb`; no separator, no leading dot. */
    private const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,115}\.klb$/';

    /** The real path of the run's package, or null when it is not a readable regular file of the folder. */
    public static function pathFor(BackupRun $run): ?string
    {
        $name = $run->file_name;
        if ($name === null || $name !== basename($name) || preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $folder = realpath((string) config('backup.backups_path'));
        if ($folder === false) {
            return null;
        }
        $path = $folder.DIRECTORY_SEPARATOR.$name;
        if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $real = realpath($path);

        return $real !== false && dirname($real) === $folder ? $real : null;
    }

    /** The package a VERIFIED run says it has: present, and exactly the recorded size. */
    public static function availablePath(BackupRun $run): ?string
    {
        if ($run->status !== BackupRun::VERIFIED || $run->size === null) {
            return null;
        }
        $path = self::pathFor($run);

        return $path !== null && filesize($path) === $run->size ? $path : null;
    }
}
