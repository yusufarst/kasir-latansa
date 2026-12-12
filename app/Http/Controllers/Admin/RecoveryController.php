<?php

namespace App\Http\Controllers\Admin;

use App\Models\BackupRun;
use App\Models\BackupUpload;
use App\Models\RecoveryRequest;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Backup\BackupActivity;
use App\Support\Backup\BackupFiles;
use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Backup\PackageException;
use App\Support\Backup\PackageSignature;
use App\Support\Backup\Recovery\RecoverySeal;
use App\Support\Backup\Recovery\RecoveryView;
use App\Support\Backup\Uploads;
use App\Support\Commit;
use App\Support\CommitResult;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-RECOVERY (docs/09 §9, §9.1), Owner only (`backup.manage`). The Owner picks a package and types the
 * recovery code (RCV-START); the worker validates the package and the page shows the summary; the Owner
 * confirms with the word PULIHKAN and a fresh password (RCV-CONFIRM, or RCV-DRILL for a drill) or cancels
 * (RCV-CANCEL). The code is turned into the package key here, in the web process, sealed to the worker's
 * public key and forgotten: it is never stored, logged, audited, flashed or sent back to the browser.
 */
class RecoveryController
{
    /** The confirmation of RCV-CONFIRM needs a password entered within this many seconds (routes/web.php). */
    public const PASSWORD_SECONDS = 300;

    public function show(Request $http, string $request): Response
    {
        $request = $this->find($request);

        return Inertia::render('admin/recovery', [
            'recovery' => fn () => RecoveryView::for($this->fresh($request)),
            'password_confirmed_for' => fn () => max(0, self::PASSWORD_SECONDS - (time() - (int) $http->session()->get('auth.password_confirmed_at', 0))),
        ]);
    }

    /** RCV-START: a recovery request for one package, with the code sealed for the worker. */
    public function store(Request $http): RedirectResponse
    {
        // The code leaves the request first: nothing that renders or flashes the input can ever see it.
        $code = (string) $http->input('code', '');
        $http->request->remove('code');
        if ($http->isJson()) {
            $http->json()->remove('code');
        }
        $data = $http->validate([
            'client_uuid' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(RecoveryRequest::MODES)],
            'source_type' => ['required', Rule::in(['backup', 'upload'])],
            'source' => ['required', 'uuid'],
        ]);
        $user = $http->user();
        [$path, $runId, $uploadId] = $this->resolveSource($data['source_type'], $data['source']);

        try {
            $header = Package::header($path);
        } catch (PackageException $e) {
            throw new ApiError('PACKAGE_INVALID', ['alasan' => $e->userMessage()]);
        }
        $worker = RecoverySeal::current() ?? throw new ApiError('OPS_UNAVAILABLE');
        $pair = $this->keyPair($code, $header);
        try {
            $sealed = RecoverySeal::seal($pair, $worker['public_key']);
        } finally {
            sodium_memzero($pair);
            unset($code);
        }

        $payload = ['mode' => $data['mode'], 'source_type' => $data['source_type'], 'source' => $data['source']];
        $result = Commit::run($user, 'admin.recovery.store', $data['client_uuid'], $payload, function () use ($user, $data, $header, $runId, $uploadId, $worker, $sealed): CommitResult {
            if (BackupActivity::busy()) {
                throw new ApiError('BACKUP_RUNNING');
            }
            try {
                $row = RecoveryRequest::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'mode' => $data['mode'],
                    'requested_by' => $user->id,
                    'backup_run_id' => $runId,
                    'backup_upload_id' => $uploadId,
                    'key_id' => (string) ($header['key_id'] ?? ''),
                    'seal_id' => $worker['id'],
                    'sealed_key' => $sealed,
                    'expires_at' => Carbon::now()->addMinutes((int) config('backup.recovery.request_ttl_minutes')),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ApiError('BACKUP_RUNNING'); // the one-active-request index
            }
            Audit::record('recovery.requested', null, ['mode' => $data['mode'], 'source' => $data['source_type'], 'key_id' => $header['key_id'] ?? null], $row->uuid);

            return new CommitResult(['request' => $row->uuid], 'recovery_request', $row->id);
        });

        return redirect()->route('admin.recovery.show', ['request' => $result->response['request']]);
    }

    /** RCV-CONFIRM and RCV-DRILL: the request is validated; a restore needs the exact phrase. */
    public function confirm(Request $http, string $request): RedirectResponse
    {
        $request = $this->find($request);
        $data = $http->validate(['client_uuid' => ['required', 'uuid'], 'phrase' => ['nullable', 'string', 'max:40'], 'accept_origin' => ['sometimes', 'boolean']]);
        if ($request->mode === 'restore' && ($data['phrase'] ?? '') !== 'PULIHKAN') {
            throw new ApiError('CONFIRM_PHRASE', fields: ['phrase' => ApiError::message('CONFIRM_PHRASE')]);
        }
        $user = $http->user();
        $acceptOrigin = (bool) ($data['accept_origin'] ?? false);

        Commit::run($user, 'admin.recovery.confirm', $data['client_uuid'], ['request' => $request->uuid, 'accept_origin' => $acceptOrigin], function () use ($user, $request, $acceptOrigin): CommitResult {
            $row = RecoveryRequest::query()->safe()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== RecoveryRequest::VALIDATED || $row->expires_at->isPast()) {
                throw new ApiError('RECOVERY_STATE', ['status' => $this->statusWord($row)]);
            }
            // KASIR-NEW-08: a package this installation did not sign needs the Owner to confirm where it comes from.
            $origin = (string) ($row->summary['package']['origin'] ?? PackageSignature::UNSIGNED);
            $unsigned = $origin !== PackageSignature::SIGNED;
            if ($unsigned && ! $acceptOrigin) {
                throw ValidationException::withMessages(['accept_origin' => 'Backup ini tidak bertanda tangan instalasi ini. Centang konfirmasi asal backup dulu.']);
            }
            $update = ['status' => RecoveryRequest::CONFIRMED, 'confirmed_by' => $user->id, 'confirmed_at' => now()];
            if ($unsigned) {
                $update['summary'] = ['origin_accepted_by' => $user->id] + (array) $row->summary;
            }
            $row->update($update);
            Audit::record('recovery.confirmed', null, ['mode' => $row->mode, 'key_id' => $row->key_id, 'origin' => $origin, 'origin_accepted' => $unsigned], $row->uuid);

            return new CommitResult(['request' => $row->uuid], 'recovery_request', $row->id);
        });

        return back();
    }

    /** RCV-CANCEL: only before confirmation. The sealed key goes with it; an uploaded file stays until it expires. */
    public function cancel(Request $http, string $request): RedirectResponse
    {
        $request = $this->find($request);
        $data = $http->validate(['client_uuid' => ['required', 'uuid']]);
        $user = $http->user();

        Commit::run($user, 'admin.recovery.cancel', $data['client_uuid'], ['request' => $request->uuid], function () use ($request): CommitResult {
            $row = RecoveryRequest::query()->safe()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATING, RecoveryRequest::VALIDATED], true)) {
                throw new ApiError('RECOVERY_STATE', ['status' => $this->statusWord($row)]);
            }
            $row->newQuery()->whereKey($row->id)->update(['status' => RecoveryRequest::CANCELLED, 'sealed_key' => null, 'step' => null, 'finished_at' => now()]);
            Audit::record('recovery.cancelled', null, ['mode' => $row->mode], $row->uuid);

            return new CommitResult(['request' => $row->uuid], 'recovery_request', $row->id);
        });
        Inertia::flash('toast', ['type' => 'info', 'message' => 'Permintaan pemulihan dibatalkan.']);

        return redirect()->route('admin.backup.index');
    }

    /**
     * The request by uuid, without its sealed key. Looked up here, not by route binding, so that the permission
     * middleware answers first: a caller without backup.manage is refused with 403, never told 404.
     */
    private function find(string $uuid): RecoveryRequest
    {
        return RecoveryRequest::query()->safe()->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * The file of the chosen source, and which table row names it.
     *
     * @return array{0: string, 1: ?int, 2: ?int}
     */
    private function resolveSource(string $type, string $uuid): array
    {
        if ($type === 'backup') {
            $run = BackupRun::query()->where('uuid', $uuid)->first();
            $path = $run === null ? null : BackupFiles::availablePath($run);
            if ($run === null || $path === null) {
                throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Berkas backup ini tidak ada atau belum terverifikasi di server.']);
            }

            return [$path, $run->id, null];
        }
        $upload = BackupUpload::query()->where('uuid', $uuid)->first();
        $path = $upload === null ? null : Uploads::finalPathIfValid($upload);
        if ($upload === null || $path === null) {
            throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Berkas unggahan ini tidak ada atau sudah kedaluwarsa. Pilih berkas lagi.']);
        }

        return [$path, null, $upload->id];
    }

    /**
     * The package key pair from the Owner's code and the package header's own key parameters (bounded, the
     * header being untrusted). A code that does not give the package's key id is CODE_INVALID.
     *
     * @param  array<string, mixed>  $header
     */
    private function keyPair(string $code, array $header): string
    {
        $invalid = fn () => new ApiError('CODE_INVALID', fields: ['code' => ApiError::message('CODE_INVALID')]);
        if (BackupKey::normalizeCode($code) === null) {
            throw $invalid();
        }
        $salt = base64_decode((string) ($header['kdf_salt'] ?? ''), true);
        $ops = $header['kdf_opslimit'] ?? null;
        $mem = $header['kdf_memlimit'] ?? null;
        if ($salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES || ! is_int($ops) || ! is_int($mem)
            || $ops < 1 || $ops > 8 || $mem < 8192 || $mem > SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE) {
            throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Parameter kunci pada backup ini tidak wajar.']);
        }
        $pair = BackupKey::keyPair($code, ['salt' => $salt, 'opslimit' => $ops, 'memlimit' => $mem]);
        if (! hash_equals((string) ($header['key_id'] ?? ''), BackupKey::keyId(BackupKey::publicKey($pair)))) {
            sodium_memzero($pair);
            throw $invalid();
        }

        return $pair;
    }

    private function fresh(RecoveryRequest $request): RecoveryRequest
    {
        return RecoveryRequest::query()->safe()->whereKey($request->id)->firstOrFail();
    }

    private function statusWord(RecoveryRequest $row): string
    {
        if (in_array($row->status, [RecoveryRequest::QUEUED, RecoveryRequest::VALIDATED], true) && $row->expires_at->isPast()) {
            return 'kedaluwarsa';
        }

        return match ($row->status) {
            RecoveryRequest::CANCELLED => 'dibatalkan',
            RecoveryRequest::EXPIRED => 'kedaluwarsa',
            RecoveryRequest::FAILED => 'gagal',
            RecoveryRequest::COMPLETED => 'selesai',
            default => 'berjalan',
        };
    }
}
