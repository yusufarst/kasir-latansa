<?php

namespace App\Http\Controllers\Admin;

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Backup\BackupActivity;
use App\Support\Backup\BackupEngine;
use App\Support\Backup\BackupFiles;
use App\Support\Backup\BackupQueue;
use App\Support\Backup\BackupStatus;
use App\Support\Backup\Recovery\RecoveryView;
use App\Support\Commit;
use App\Support\CommitResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * SCR-BACKUP (docs/09 §7, §11), Owner only (`backup.manage`): the status cards, the history with the
 * transfer stages, a manual backup for the ops worker, and the signed link that streams a package to the
 * browser. The package is read from the backups folder only and never loaded into memory.
 */
class BackupController
{
    /** The signed link lives this long (docs/09 §7). */
    public const LINK_MINUTES = 10;

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query('page', 1));
        $status = new BackupStatus;

        return Inertia::render('admin/backup', [
            'status' => fn () => $status->summary(),
            'history' => fn () => $this->history($status, $page),
            'active' => fn () => $this->active(),
            // The start form of a recovery (RCV-OPEN, docs/09 §9): packages on the server, finished uploads, the worker's state.
            'recovery' => fn () => RecoveryView::startForm(),
        ]);
    }

    /** BKP-NOW: queues a manual backup (docs/09 §6.3). One at a time, with an idempotent client_uuid. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $user = $request->user();

        $result = Commit::run($user, 'admin.backup.store', $data['client_uuid'], ['kind' => 'manual'], function () use ($user): CommitResult {
            // The active key row is the one lock of this screen: two requests queue one after the other, and a
            // key change cannot slip in between the check and the queueing.
            $key = BackupEncryptionKey::query()->where('active', true)->lock('for update')->first();
            if ($key === null) {
                throw new ApiError('NO_BACKUP_KEY');
            }
            if (BackupActivity::busy()) {
                throw new ApiError('BACKUP_RUNNING');
            }
            $this->ensureDisk();

            $run = BackupQueue::push('manual', $user->id);
            Audit::record('backup.requested', $run, ['kind' => 'manual', 'key_id' => $key->key_id], $run->uuid);

            return new CommitResult(['run' => $run->uuid], 'backup_run', $run->id);
        });

        Inertia::flash('toast', ['type' => 'info', 'message' => $result->replayed ? 'Backup ini sudah diminta sebelumnya.' : 'Backup masuk antrean. Tunggu sampai selesai.']);

        return back();
    }

    /** BKP-SAVE / BKP-DOWNLOAD step 1: a link valid for ten minutes, and what the browser must check afterwards. */
    public function link(Request $request, string $run): JsonResponse
    {
        $run = $this->run($run);
        $path = BackupFiles::availablePath($run);
        abort_if($path === null, 404);

        $expires = Carbon::now()->addMinutes(self::LINK_MINUTES);
        $url = URL::temporarySignedRoute('admin.backup.download', $expires, ['run' => $run->uuid, 'u' => $request->user()->id], absolute: false);

        return response()->json([
            'url' => $url,
            'file_name' => $run->file_name,
            'size' => $run->size,
            'sha256' => $run->sha256,
            'expires_at' => $expires->utc()->format('Y-m-d\TH:i:s\Z'),
        ])->header('Cache-Control', 'no-store');
    }

    /** The encrypted package, streamed from disk. The route needs the signature and the Owner session. */
    public function download(Request $request, string $run): BinaryFileResponse
    {
        // The link was made for this session's user; a link passed to someone else is refused.
        abort_unless((int) $request->query('u') === $request->user()->id, 403);
        $run = $this->run($run);
        $path = BackupFiles::availablePath($run);
        abort_if($path === null, 404);

        // A resumed or ranged read of the same package is not a second download.
        $range = (string) $request->header('Range', '');
        if ($range === '' || str_starts_with($range, 'bytes=0-')) {
            Audit::record('backup.downloaded', $run, ['file_name' => $run->file_name, 'size' => $run->size], $run->uuid);
        }

        return response()->download($path, $run->file_name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function history(BackupStatus $status, int $page): array
    {
        $history = $status->history($page);
        if ($history['data'] === [] && $history['last_page'] >= 1 && $page > $history['last_page']) {
            $history = $status->history($history['last_page']);
        }
        $ids = collect($history['data'])->pluck('transfers')->flatten(1)->pluck('user_id')->unique()->filter()->values();

        return $history + [
            'from' => ($history['page'] - 1) * $history['per_page'] + 1,
            'people' => User::query()->whereIn('id', $ids)->pluck('name', 'id')->all(),
        ];
    }

    /** A backup by its public UUID; the permission check has already run, so nothing leaks to other roles. */
    private function run(string $uuid): BackupRun
    {
        return BackupRun::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array{uuid: string, status: string, kind: string}|null */
    private function active(): ?array
    {
        $run = BackupActivity::current();

        return $run === null ? null : ['uuid' => $run->uuid, 'status' => $run->status, 'kind' => $run->kind];
    }

    /** DISK_LOW before queueing, with the same rule as the worker (docs/09 §6.3 step 2); an unknown volume is left to the worker. */
    private function ensureDisk(): void
    {
        $free = BackupEngine::freeBytes((string) config('backup.backups_path'));
        if ($free === null) {
            return;
        }
        $last = (int) BackupRun::query()->where('status', BackupRun::VERIFIED)->orderByDesc('finished_at')->orderByDesc('id')->value('size');
        if ($free < 2 * $last + (int) config('backup.min_free_bytes')) {
            throw new ApiError('DISK_LOW');
        }
    }
}
