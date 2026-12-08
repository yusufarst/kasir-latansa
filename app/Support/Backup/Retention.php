<?php

namespace App\Support\Backup;

use App\Models\BackupRun;
use App\Models\OpsEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which verified packages are kept (docs/09 §6.4).
 *
 * Kept: the newest `daily` package of each of the last 7 dates, 4 ISO weeks and 12 months that have
 * one (business time zone); every other kind (manual, pre-migration, pre-recovery) for 30 days;
 * and always the newest verified package of any kind, so a prune can never leave none.
 */
final class Retention
{
    /**
     * Pure selection over verified runs.
     *
     * @param  iterable<array{id: int, kind: string, finished_at: \DateTimeInterface|string}>  $runs  VERIFIED runs only
     * @param  array{daily: int, weekly: int, monthly: int, other_days: int}  $policy
     * @return list<int> the ids that may be deleted
     */
    public static function select(iterable $runs, \DateTimeInterface $now, array $policy, string $timezone): array
    {
        $items = [];
        foreach ($runs as $run) {
            $items[] = [
                'id' => (int) $run['id'],
                'kind' => (string) $run['kind'],
                'at' => Carbon::parse($run['finished_at'])->setTimezone($timezone),
            ];
        }
        if ($items === []) {
            return [];
        }
        usort($items, fn ($a, $b) => [$b['at']->getTimestamp(), $b['id']] <=> [$a['at']->getTimestamp(), $a['id']]);

        $keep = [$items[0]['id'] => true]; // the newest verified package, whatever its kind
        $daily = array_values(array_filter($items, fn ($i) => $i['kind'] === 'daily'));
        foreach ([
            [fn ($i) => $i['at']->format('Y-m-d'), $policy['daily']],
            [fn ($i) => $i['at']->format('o-\WW'), $policy['weekly']],
            [fn ($i) => $i['at']->format('Y-m'), $policy['monthly']],
        ] as [$bucket, $limit]) {
            $newestPerBucket = [];
            foreach ($daily as $item) { // newest first, so the first of a bucket is its newest
                $newestPerBucket[$bucket($item)] ??= $item['id'];
            }
            foreach (array_slice($newestPerBucket, 0, max(0, (int) $limit), true) as $id) {
                $keep[$id] = true;
            }
        }
        $cutoff = Carbon::instance($now)->subDays($policy['other_days']);
        foreach ($items as $item) {
            if ($item['kind'] !== 'daily' && $item['at']->greaterThanOrEqualTo($cutoff)) {
                $keep[$item['id']] = true;
            }
        }

        return array_values(array_map(fn ($i) => $i['id'], array_filter($items, fn ($i) => ! isset($keep[$i['id']]))));
    }

    /**
     * Applies the policy: marks the dropped runs PRUNED, then removes their files. The status
     * changes first, so a VERIFIED run always has its file; a file that could not be removed is
     * retried at the next call.
     *
     * @return list<int> the ids pruned now
     */
    public static function apply(?string $connection = null, ?\DateTimeInterface $now = null): array
    {
        $connection ??= (string) config('backup.ops_connection');
        $dir = rtrim((string) config('backup.backups_path'), '/');
        $verified = BackupRun::on($connection)->where('status', BackupRun::VERIFIED)->get(['id', 'kind', 'finished_at', 'file_name']);
        $ids = self::select(
            $verified->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'finished_at' => $r->finished_at]),
            $now ?? Carbon::now('UTC'),
            (array) config('backup.retention'),
            (string) config('kasir.business_tz'),
        );

        $pruned = [];
        foreach ($verified->whereIn('id', $ids) as $run) {
            $changed = DB::connection($connection)->transaction(function () use ($run, $connection) {
                $n = $run->newQuery()->whereKey($run->id)->where('status', BackupRun::VERIFIED)->update(['status' => BackupRun::PRUNED, 'pruned_at' => DB::raw('now()')]);
                $n === 1 && OpsEvent::record($connection, 'retention.pruned', $run->id, ['file' => $run->file_name]);

                return $n === 1;
            });
            if ($changed) {
                $pruned[] = $run->id;
            }
        }
        self::sweep($connection, $dir);

        return $pruned;
    }

    /** Removes the files of PRUNED runs that are still on disk (a removal that failed earlier). */
    private static function sweep(string $connection, string $dir): void
    {
        $runs = BackupRun::on($connection)->where('status', BackupRun::PRUNED)->whereNotNull('file_name')->orderByDesc('id')->limit(200)->get(['id', 'file_name']);
        foreach ($runs as $run) {
            $path = $dir.'/'.basename((string) $run->file_name);
            if (preg_match('/^kasir-latansa_[a-z0-9]+_\d{8}-\d{6}_[a-z-]+\.klb$/', basename($path)) !== 1 || ! is_file($path)) {
                continue;
            }
            if (! @unlink($path)) {
                OpsEvent::record($connection, 'retention.failed', $run->id, ['file' => $run->file_name]);
            }
        }
    }
}
