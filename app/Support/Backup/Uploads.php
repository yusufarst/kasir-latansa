<?php

namespace App\Support\Backup;

use App\Models\BackupUpload;
use App\Models\RecoveryRequest;
use Illuminate\Support\Facades\DB;

/**
 * Where uploaded packages live (docs/09 §3, §9 step 1): `incoming/`, named from the upload's uuid and
 * never from the client's file name. While it is being sent the file is `upload-<uuid>.part` with a
 * `.ctx` holding the SHA-256 state; once complete it is `upload-<uuid>.klb`. The ops worker removes
 * whatever is older than the upload's expiry and is not named by an active recovery request.
 */
final class Uploads
{
    private const FILE = '/^upload-([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.(part|klb|ctx)$/';

    public static function folder(): string
    {
        return rtrim((string) config('backup.incoming_path'), '/');
    }

    public static function partPath(string $uuid): string
    {
        return self::folder().'/upload-'.$uuid.'.part';
    }

    public static function ctxPath(string $uuid): string
    {
        return self::folder().'/upload-'.$uuid.'.ctx';
    }

    public static function finalPath(string $uuid): string
    {
        return self::folder().'/upload-'.$uuid.'.klb';
    }

    /** Creates the folder (owner only) when it is missing. */
    public static function ensureFolder(): void
    {
        $dir = self::folder();
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Cannot create the incoming folder');
        }
    }

    /** The finished package of a COMPLETE, unexpired upload: a regular file of exactly the declared size. */
    public static function finalPathIfValid(BackupUpload $upload): ?string
    {
        if ($upload->status !== BackupUpload::COMPLETE || $upload->expires_at->isPast()) {
            return null;
        }
        $path = self::finalPath($upload->uuid);

        return is_file($path) && ! is_link($path) && filesize($path) === $upload->size ? $path : null;
    }

    /** Removes expired, unreferenced upload files; returns how many files went. */
    public static function sweep(string $connection): int
    {
        $dir = self::folder();
        if (! is_dir($dir)) {
            return 0;
        }
        $ttl = (int) config('backup.upload.ttl_hours') * 3600;
        $removed = 0;
        foreach (scandir($dir) ?: [] as $name) {
            if (preg_match(self::FILE, $name, $m) !== 1) {
                continue;
            }
            $path = $dir.'/'.$name;
            $row = DB::connection($connection)->selectOne('SELECT id, expires_at < now() AS expired FROM backup_uploads WHERE uuid = ?', [$m[1]]);
            $expired = $row !== null ? (bool) $row->expired : (@filemtime($path) ?: 0) < time() - $ttl;
            if (! $expired) {
                continue;
            }
            $active = $row !== null && DB::connection($connection)->selectOne(
                'SELECT 1 AS found FROM recovery_requests WHERE backup_upload_id = ? AND status = ANY(?)',
                [$row->id, '{'.implode(',', RecoveryRequest::ACTIVE).'}'],
            ) !== null;
            if (! $active && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
