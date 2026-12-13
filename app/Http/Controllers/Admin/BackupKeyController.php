<?php

namespace App\Http\Controllers\Admin;

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Backup\BackupKey;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\TestPoint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-BACKUP-KEY (docs/09 §6.2, BKP-KEY-SAVE), Owner only, behind a recent password confirmation. The browser
 * makes the recovery code and sends it once with the three groups the Owner retyped; the server turns it into
 * a key pair and keeps only the public key, the salt, the limits and the key id. The code is never stored,
 * logged, audited, flashed to the session or sent back in a page.
 */
class BackupKeyController
{
    public function edit(): Response
    {
        $active = BackupEncryptionKey::query()->where('active', true)->first(['id', 'key_id', 'created_at']);

        return Inertia::render('admin/backup-key', [
            // Not named "key": React drops a prop of that name.
            'current' => [
                'set' => $active !== null,
                'keyId' => $active?->key_id,
                'since' => $active?->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                'packages' => $active === null ? 0 : BackupRun::query()->where('key_id', $active->key_id)->where('status', BackupRun::VERIFIED)->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$code, $retyped] = $this->take($request);
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'expected_key_id' => ['nullable', 'string', 'regex:/^[0-9a-f]{16}$/'],
            'acknowledged' => ['accepted'],
        ], ['acknowledged.accepted' => 'Centang pernyataan bahwa Anda sudah menulis kode ini.']);
        $this->validateCode($code, $retyped);
        $user = $request->user();

        // The Argon2id derivation is slow on purpose, so it runs before the transaction opens.
        $params = BackupKey::newParameters();
        $pair = BackupKey::keyPair($code, $params);
        $public = BackupKey::publicKey($pair);
        sodium_memzero($pair);
        $keyId = BackupKey::keyId($public);
        $expected = $data['expected_key_id'] ?? null;

        try {
            $result = Commit::run($user, 'admin.backup.key.store', $data['client_uuid'], ['purpose' => 'backup-key'], function () use ($user, $params, $public, $keyId, $expected): CommitResult {
                $previous = BackupEncryptionKey::query()->where('active', true)->lock('for update')->first();
                // Edit conflict (COMMON-STANDARD §3.4): the key changed since this page was opened.
                if (($previous?->key_id) !== $expected) {
                    throw new ApiError('STALE_VERSION', ['nama' => 'Owner lain']);
                }
                TestPoint::reach('backup_key.read');
                // With no key yet there is no row to lock: a first key another Owner committed after the read
                // shows up here, and replacing it unseen would silently retire the code they just wrote down.
                $retired = BackupEncryptionKey::query()->where('active', true)->update(['active' => false]);
                if ($retired !== ($previous === null ? 0 : 1)) {
                    throw new ApiError('STALE_VERSION', ['nama' => 'Owner lain']);
                }
                $key = BackupEncryptionKey::query()->create([
                    'key_id' => $keyId,
                    'public_key' => $public,
                    'salt' => $params['salt'],
                    'opslimit' => $params['opslimit'],
                    'memlimit' => $params['memlimit'],
                    'active' => true,
                    'created_by' => $user->id,
                ]);
                Audit::record('backup.key_set', $key, array_filter(['key_id' => $keyId, 'previous_key_id' => $previous?->key_id]), $keyId);

                return new CommitResult(['key_id' => $keyId], 'backup_key', $key->id);
            });
        } catch (UniqueConstraintViolationException) {
            // Two first keys at once: the partial unique index lets one in.
            throw new ApiError('STALE_VERSION', ['nama' => 'Owner lain']);
        }

        if ($result->replayed) {
            $this->ensureReplayMatches($code, (int) $result->resultId);
        }
        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => $result->replayed ? 'Kunci backup ini sudah tersimpan sebelumnya.' : 'Kunci backup disimpan.']);

        return redirect()->route('admin.backup.index');
    }

    /**
     * Reads the code and the retyped groups and removes them from every input bag of the request, so no later
     * step (an error redirect that flashes the input, a log line) can carry them.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function take(Request $request): array
    {
        $code = $request->input('recovery_code');
        $retyped = $request->input('retyped');
        $bags = [$request->request, $request->query];
        if ($request->isJson()) {
            $bags[] = $request->json();
        }
        foreach ($bags as $bag) {
            $bag->remove('recovery_code');
            $bag->remove('retyped');
        }

        return [$code, $retyped];
    }

    /** The code has the right format and the three retyped groups are three different groups of it. */
    private function validateCode(mixed $code, mixed $retyped): void
    {
        $normal = is_string($code) ? BackupKey::normalizeCode($code) : null;
        if ($normal === null) {
            throw ValidationException::withMessages(['recovery_code' => 'Kode pemulihan tidak valid. Muat ulang halaman untuk membuat kode baru.']);
        }
        $validator = Validator::make(['retyped' => $retyped], [
            'retyped' => ['required', 'array', 'size:3'],
            'retyped.*.position' => ['required', 'integer', 'between:1,6', 'distinct'],
            'retyped.*.text' => ['required', 'string', 'max:12'],
        ], ['retyped.*' => 'Ketik ulang tiga kelompok kode yang diminta.']);
        $validator->validate();

        $errors = [];
        foreach ($retyped as $i => $group) {
            $want = substr($normal, ((int) $group['position'] - 1) * 4, 4);
            $got = $this->normalizeGroup((string) $group['text']);
            if ($got !== $want) {
                $errors["retyped.$i.text"] = 'Kelompok '.(int) $group['position'].' tidak cocok dengan kode.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** The same reading of look-alike characters as BackupKey::normalizeCode, for one group. */
    private function normalizeGroup(string $text): string
    {
        return strtr(strtoupper(preg_replace('/[\s\-_.]/', '', $text) ?? ''), ['0' => 'O', '1' => 'I', '8' => 'B']);
    }

    /** A resubmission with the same key must carry the same code: the stored public key is the witness. */
    private function ensureReplayMatches(mixed $code, int $keyRowId): void
    {
        $stored = BackupEncryptionKey::query()->find($keyRowId);
        $matches = false;
        if ($stored !== null) {
            $pair = BackupKey::keyPair((string) $code, ['salt' => $stored->salt, 'opslimit' => $stored->opslimit, 'memlimit' => $stored->memlimit]);
            $matches = hash_equals($stored->public_key, BackupKey::publicKey($pair));
            sodium_memzero($pair);
        }
        if (! $matches) {
            throw new ApiError('IDEMPOTENCY_CONFLICT');
        }
    }
}
