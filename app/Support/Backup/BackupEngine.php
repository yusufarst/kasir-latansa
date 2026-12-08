<?php

namespace App\Support\Backup;

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\OpsEvent;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Makes one verified, encrypted backup package (docs/09 §6.3).
 *
 *  1. Takes ops.lock and the database advisory lock (OpsLock).
 *  2. Needs an active backup key (public half only) and enough free disk before it writes anything.
 *  3. Dumps the database in one repeatable-read snapshot: the counts and numbering high-water marks
 *     of the manifest are read inside that same snapshot.
 *  4. Checks what it can without the owner's code: pg_restore reads the whole plain dump, and after
 *     writing, the file read back from disk must have the SHA-256 and size the writer produced.
 *  5. Only then renames the package to its final name and marks the run VERIFIED.
 *
 * Any failure removes every temporary file and leaves the run FAILED with a reason code and a short
 * sanitized detail. A temporary file is never listed as a backup, and a run is never VERIFIED before
 * the checks pass.
 */
final class BackupEngine
{
    private const COUNTED_TABLES = ['products', 'sales', 'stock_documents', 'users'];

    private const EXCLUDED_DATA = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    private const SNAPSHOT_CONNECTION = 'ops_snapshot';

    /**
     * Runs the backup to its end. $tick is called regularly during long steps (the worker's heartbeat).
     *
     * @param  BackupRun  $run  QUEUED or RUNNING; ends VERIFIED or FAILED
     * @param  OpsLock|null  $held  a lock the caller already holds (the recovery's pre-recovery backup); it is
     *                              neither taken again nor released here
     */
    public function run(BackupRun $run, ?\Closure $tick = null, ?OpsLock $held = null): BackupRun
    {
        $connection = (string) config('backup.ops_connection');
        $run->setConnection($connection);
        $this->begin($run);

        $lock = null;
        $dump = null;
        $part = null;
        $final = null;
        $writer = null;
        $recorded = false;
        $stage = 'lock';
        $config = Pg::connectionConfig($connection);
        try {
            $lock = $held ?? OpsLock::acquire(
                $connection,
                (int) config('backup.lock_wait_seconds'),
                (int) config('backup.lock_poll_seconds'),
                fn () => OpsEvent::record($connection, 'lock.waiting', $run->id),
                $tick,
            );
            $stage = 'key';
            $key = $this->activeKey($connection);
            $stage = 'disk';
            $this->checkDisk($run, $connection);

            $stage = 'prepare';
            $tmpDir = $this->prepareTempDir();
            $now = Carbon::now('UTC')->startOfSecond();
            $dump = $tmpDir.'/db-'.$run->uuid.'.dump';

            $stage = 'dump';
            $snapshot = $this->dumpDatabase($dump, $config, $tick);
            $this->listDump($dump);

            $stage = 'write';
            $instance = $snapshot['instance_id'];
            $name = $this->packageName($instance, $now, $run->kind);
            $final = (string) config('backup.backups_path').'/'.$name;
            $part = $tmpDir.'/'.$name.'.part';
            $header = [
                'instance_id' => $instance,
                'key_id' => $key->key_id,
                'kdf_salt' => base64_encode($key->salt),
                'kdf_opslimit' => (int) $key->opslimit,
                'kdf_memlimit' => (int) $key->memlimit,
                'created_at' => $now->format('Y-m-d\TH:i:s\Z'),
                'kind' => $run->kind,
                'app_version' => (string) config('kasir.version'),
                'schema_version' => $snapshot['schema_version'],
                'pg_version' => $snapshot['pg_version'],
            ];
            $writer = new PackageWriter($part, $header, $key->public_key);
            $info = $snapshot['info'];
            $info['dump_bytes'] = (int) filesize($dump);
            $this->writeMembers($writer, $dump, $info, $tick);
            $result = $writer->finish($info);

            $stage = 'verify';
            $this->verifyWritten($part, $result, $key->key_id);

            $stage = 'publish';
            if (file_exists($final)) {
                throw new BackupFailure(BackupFailure::WRITE_FAILED, 'A package with this name already exists');
            }
            if (! rename($part, $final)) {
                throw new BackupFailure(BackupFailure::WRITE_FAILED, 'Cannot move the package to its final name');
            }
            $part = null;
            DB::connection($connection)->transaction(function () use ($run, $key, $name, $result, $info, $connection) {
                $changed = $run->newQuery()->whereKey($run->id)->where('status', BackupRun::RUNNING)->update([
                    'status' => BackupRun::VERIFIED,
                    'key_id' => $key->key_id,
                    'file_name' => $name,
                    'size' => $result['size'],
                    'sha256' => $result['sha256'],
                    'info' => json_encode($info, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'finished_at' => DB::raw('now()'),
                ]);
                if ($changed !== 1) {
                    throw new BackupFailure(BackupFailure::WRITE_FAILED, 'The run is no longer running, so the package is discarded');
                }
                OpsEvent::record($connection, 'backup.verified', $run->id, ['file' => $name, 'size' => $result['size']]);
            });
            $recorded = true;
            $run->refresh();
        } catch (BackupFailure $e) {
            $this->fail($run, $e->reason, Pg::sanitize($e->detail, $config));
        } catch (\Throwable $e) {
            $reason = match ($stage) {
                'dump' => BackupFailure::DUMP_FAILED,
                'prepare', 'write', 'publish' => BackupFailure::WRITE_FAILED,
                'verify' => BackupFailure::VERIFY_FAILED,
                default => BackupFailure::UNEXPECTED,
            };
            $this->fail($run, $reason, Pg::sanitize(class_basename($e).': '.$e->getMessage(), $config));
        } finally {
            $writer?->abort();
            foreach ([$dump, $part] as $temp) {
                if ($temp !== null && is_file($temp)) {
                    @unlink($temp);
                }
            }
            if (! $recorded && $final !== null && $part === null && is_file($final)) {
                @unlink($final); // renamed but never recorded: it would be a package nobody knows about
            }
            if ($held === null) {
                $lock?->release();
            }
        }

        return $run;
    }

    /** Marks a run FAILED with a reason (a short code) and a sanitized detail; a finished run is left alone. */
    public function fail(BackupRun $run, string $reason, string $detail = ''): void
    {
        $connection = $run->getConnectionName();
        DB::connection($connection)->transaction(function () use ($run, $reason, $detail, $connection) {
            $changed = $run->newQuery()->whereKey($run->id)->whereIn('status', [BackupRun::QUEUED, BackupRun::RUNNING])->update([
                'status' => BackupRun::FAILED,
                'failure_reason' => $reason,
                'failure_detail' => $detail === '' ? null : mb_substr($detail, 0, Pg::DETAIL_MAX),
                'finished_at' => DB::raw('now()'),
            ]);
            if ($changed === 1) {
                if ($reason === BackupFailure::DISK_LOW) {
                    OpsEvent::record($connection, 'disk.low', $run->id, ['detail' => $detail]);
                }
                OpsEvent::record($connection, 'backup.failed', $run->id, ['reason' => $reason, 'detail' => $detail]);
            }
        });
        $run->refresh();
    }

    private function begin(BackupRun $run): void
    {
        $changed = $run->newQuery()->whereKey($run->id)->whereIn('status', [BackupRun::QUEUED, BackupRun::RUNNING])->update([
            'status' => BackupRun::RUNNING,
            'started_at' => DB::raw('coalesce(started_at, now())'),
        ]);
        if ($changed !== 1) {
            throw new \LogicException("Backup run {$run->id} is not queued or running");
        }
        $run->refresh();
        OpsEvent::record($run->getConnectionName(), 'backup.started', $run->id, ['kind' => $run->kind]);
    }

    private function activeKey(string $connection): BackupEncryptionKey
    {
        $key = BackupEncryptionKey::on($connection)->where('active', true)->first();
        if ($key === null) {
            throw new BackupFailure(BackupFailure::NO_KEY, 'No active backup key is set');
        }
        if (strlen($key->public_key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES || ! hash_equals($key->key_id, BackupKey::keyId($key->public_key))) {
            throw new BackupFailure(BackupFailure::NO_KEY, 'The stored backup key is not valid');
        }

        return $key;
    }

    /** Free space on the backups volume must cover 2 x the last package plus the reserve (docs/09 §6.3 step 2). */
    private function checkDisk(BackupRun $run, string $connection): void
    {
        $last = (int) BackupRun::on($connection)->where('status', BackupRun::VERIFIED)->orderByDesc('finished_at')->orderByDesc('id')->value('size');
        $need = 2 * $last + (int) config('backup.min_free_bytes');
        $free = self::freeBytes((string) config('backup.backups_path'));
        if ($free === null || $free < $need) {
            throw new BackupFailure(BackupFailure::DISK_LOW, sprintf('Free space %s bytes, needed %s bytes', $free === null ? 'unknown' : number_format($free, 0, '', ''), number_format($need, 0, '', '')));
        }
    }

    /** Free bytes of the volume holding $path, measured on its nearest existing folder (nothing is created). */
    public static function freeBytes(string $path): ?float
    {
        $dir = self::existingDir($path);
        $free = $dir === null ? false : @disk_free_space($dir);

        return $free === false ? null : (float) $free;
    }

    /** $path itself, or its nearest existing parent folder. */
    public static function existingDir(string $path): ?string
    {
        while (! is_dir($path)) {
            $parent = dirname($path);
            if ($parent === $path) {
                return null;
            }
            $path = $parent;
        }

        return $path;
    }

    /** `.tmp` inside the backups folder, owner only. Holding the lock, anything in it is left over from a crash. */
    private function prepareTempDir(): string
    {
        $base = (string) config('backup.backups_path');
        $tmp = $base.'/.tmp';
        foreach ([$base, $tmp] as $dir) {
            if (! is_dir($dir) && ! @mkdir($dir, $dir === $tmp ? 0700 : 0750, true) && ! is_dir($dir)) {
                throw new BackupFailure(BackupFailure::WRITE_FAILED, 'Cannot create the backups folder');
            }
        }
        chmod($tmp, 0700);
        foreach (new \FilesystemIterator($tmp, \FilesystemIterator::SKIP_DOTS) as $stale) {
            if ($stale->isFile() || $stale->isLink()) {
                @unlink($stale->getPathname());
            }
        }

        return $tmp;
    }

    /**
     * The snapshot, the facts read inside it and the dump taken from it.
     *
     * @param  array<string, mixed>  $config  the ops connection
     * @return array{info: array<string, mixed>, instance_id: string, schema_version: string, pg_version: string}
     */
    private function dumpDatabase(string $dump, array $config, ?\Closure $tick): array
    {
        // Its own session: the exporting transaction is READ ONLY and must stay open during pg_dump.
        config(['database.connections.'.self::SNAPSHOT_CONNECTION => $config]);
        $db = DB::connection(self::SNAPSHOT_CONNECTION);
        $db->beginTransaction();
        try {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $id = (string) $db->selectOne('SELECT pg_export_snapshot() AS id')->id;
            if (preg_match('/^[0-9A-F]+(-[0-9A-F]+)+$/', $id) !== 1) {
                throw new BackupFailure(BackupFailure::DUMP_FAILED, 'Unexpected snapshot id');
            }
            $facts = $this->readFacts($db);

            touch($dump);
            chmod($dump, 0600);
            $command = [Pg::binary('pg_dump'), '-Fc', '--snapshot='.$id, '--no-password'];
            foreach (self::EXCLUDED_DATA as $table) {
                $command[] = '--exclude-table-data='.$table;
            }
            $command[] = '--file='.$dump;
            $process = Pg::run($command, Pg::environment($config), $tick);
            if (! $process->isSuccessful()) {
                throw new BackupFailure(BackupFailure::DUMP_FAILED, 'pg_dump exit '.$process->getExitCode().': '.$process->getErrorOutput());
            }
            $db->commit();

            return $facts;
        } catch (\Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            throw $e;
        } finally {
            DB::purge(self::SNAPSHOT_CONNECTION);
        }
    }

    /**
     * Counts, numbering high-water marks and versions, read in the snapshot of the dump (docs/09 §9 step 3).
     *
     * @return array{info: array<string, mixed>, instance_id: string, schema_version: string, pg_version: string}
     */
    private function readFacts(ConnectionInterface $db): array
    {
        $counts = [];
        foreach (self::COUNTED_TABLES as $table) {
            $counts[$table] = (int) $db->selectOne("SELECT count(*) AS n FROM {$table}")->n;
        }
        $numbering = array_map(fn ($row) => [
            'outlet' => $row->outlet,
            'doc_type' => $row->doc_type,
            'business_date' => $row->business_date,
            'last_no' => (int) $row->last_no,
        ], $db->select(<<<'SQL'
            SELECT DISTINCT ON (s.outlet_id, s.doc_type) o.code AS outlet, s.doc_type, s.business_date, s.last_no
            FROM document_sequences s JOIN outlets o ON o.id = s.outlet_id
            ORDER BY s.outlet_id, s.doc_type, s.business_date DESC
            SQL));
        $sequence = $db->selectOne('SELECT last_value, is_called FROM product_code_seq');
        $schema = (string) ($db->selectOne('SELECT migration FROM migrations ORDER BY id DESC LIMIT 1')->migration ?? '');
        $version = (string) $db->selectOne('SHOW server_version')->server_version;
        $pg = explode(' ', trim($version))[0];

        $instance = 'unknown';
        if ($db->selectOne("SELECT to_regclass('public.system_identity') AS t")->t !== null) {
            $id = $db->selectOne('SELECT instance_id FROM system_identity LIMIT 1')->instance_id ?? null;
            $instance = $id === null || $id === '' ? 'unknown' : (string) $id;
        }

        return [
            'instance_id' => $instance,
            'schema_version' => $schema,
            'pg_version' => $pg,
            'info' => [
                'counts' => $counts,
                'numbering' => $numbering,
                'product_code_seq' => $sequence->is_called ? (int) $sequence->last_value : 0,
                'schema_version' => $schema,
                'app_version' => (string) config('kasir.version'),
                'pg_version' => $pg,
            ],
        ];
    }

    /**
     * pg_restore must read the whole plain dump (docs/09 §6.3 step 4): rendering it as a script to
     * /dev/null parses the table of contents and decompresses every data block, which `--list` alone
     * (table of contents only) would not.
     */
    private function listDump(string $dump): void
    {
        $process = Pg::run([Pg::binary('pg_restore'), '--file=/dev/null', $dump]);
        if (! $process->isSuccessful()) {
            throw new BackupFailure(BackupFailure::DUMP_FAILED, 'pg_restore exit '.$process->getExitCode().': '.$process->getErrorOutput());
        }
    }

    /**
     * Adds the dump, every allowed stored file and the issuance register, in that order.
     *
     * @param  array<string, mixed>  $info  completed here with file counts and the register status
     */
    private function writeMembers(PackageWriter $writer, string $dump, array &$info, ?\Closure $tick): void
    {
        $writer->addFile(Package::DB_DUMP, $dump);

        $count = 0;
        $bytes = 0;
        $skipped = 0;
        foreach ($this->storedFiles((string) config('backup.files_path')) as $name => $path) {
            $tick?->__invoke();
            $probe = @fopen($path, 'rb'); // a file that vanished since the listing is skipped, not fatal
            if ($probe === false) {
                $skipped++;

                continue;
            }
            $size = (int) fstat($probe)['size'];
            try {
                $writer->addFile($name, $path);
            } finally {
                fclose($probe);
            }
            $count++;
            $bytes += $size;
        }
        $info['files'] = ['count' => $count, 'bytes' => $bytes];
        $info['skipped_files'] = $skipped;

        $ledger = rtrim((string) config('backup.ledger_path'), '/').'/issuance.log';
        $handle = is_file($ledger) ? @fopen($ledger, 'rb') : false;
        if ($handle === false) {
            $info['ledger'] = 'missing';

            return;
        }
        try {
            flock($handle, LOCK_SH); // the web app appends under an exclusive lock: read a whole file
            $writer->addFile(Package::LEDGER, $ledger);
            $info['ledger'] = 'included';
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Regular files of the files volume whose package name is allowed; dot folders (`.restore-*`,
     * `.prev-*`) and links are never entered.
     *
     * @return array<string, string> package member name => path, sorted by name
     */
    private function storedFiles(string $root): array
    {
        if (! is_dir($root)) {
            return [];
        }
        $root = rtrim($root, '/');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            fn (\SplFileInfo $item) => ! $item->isLink() && ($item->isFile() || ($item->isDir() && ! str_starts_with($item->getFilename(), '.'))),
        ), \RecursiveIteratorIterator::LEAVES_ONLY);
        $files = [];
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }
            $name = 'files/'.substr($item->getPathname(), strlen($root) + 1);
            if (Package::isAllowedName($name)) {
                $files[$name] = $item->getPathname();
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * The written file, read back from disk, must be the bytes the writer produced.
     *
     * @param  array{sha256: string, size: int}  $result
     */
    private function verifyWritten(string $part, array $result, string $keyId): void
    {
        clearstatcache(true, $part);
        $size = filesize($part);
        $sha = hash_file('sha256', $part);
        if ($size !== $result['size'] || $sha === false || ! hash_equals($result['sha256'], $sha)) {
            throw new BackupFailure(BackupFailure::VERIFY_FAILED, 'The stored file does not match what was written');
        }
        $header = Package::header($part);
        if (($header['key_id'] ?? null) !== $keyId) {
            throw new BackupFailure(BackupFailure::VERIFY_FAILED, 'The package header does not carry the expected key id');
        }
    }

    /** `kasir-latansa_<instance8>_<YYYYMMDD-HHmmss in WIB>_<kind>.klb` (docs/09 §6.1). */
    private function packageName(string $instanceId, Carbon $at, string $kind): string
    {
        $instance8 = substr(strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $instanceId)), 0, 8);

        return sprintf('kasir-latansa_%s_%s_%s.klb', $instance8 === '' ? 'unknown' : $instance8, $at->copy()->setTimezone((string) config('kasir.business_tz'))->format('Ymd-His'), $kind);
    }
}
