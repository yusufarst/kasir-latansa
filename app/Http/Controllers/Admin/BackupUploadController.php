<?php

namespace App\Http\Controllers\Admin;

use App\Models\BackupUpload;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Backup\BackupEngine;
use App\Support\Backup\Package;
use App\Support\Backup\PackageException;
use App\Support\Backup\Uploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * BKP-UPLOAD (docs/09 §9 step 1): a package from a drive reaches `incoming/` in resumable chunks. The
 * browser starts an upload (the same `client_uuid` answers with what the server already has, which is how
 * an upload resumes), sends the chunks in order, then completes it with the SHA-256 it computed. The
 * server names the file from the uuid, hashes as the chunks arrive, and accepts only a file whose size and
 * hash match and whose plain header is a Kasir Latansa package. Owner only (`backup.manage`).
 */
class BackupUploadController
{
    private const MAX_NAME = 120;

    /** Starts an upload, or answers the state of the one this `client_uuid` already started. */
    public function store(Request $request): JsonResponse
    {
        $max = (int) config('backup.upload.max_bytes');
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:'.self::MAX_NAME, 'regex:/\.klb$/i'],
            'size' => ['required', 'integer', 'min:1', 'max:'.$max],
        ], ['name.regex' => 'Pilih berkas backup dengan akhiran .klb.', 'size.max' => 'Berkas melebihi batas 20 GB.']);
        $user = $request->user();

        $existing = BackupUpload::query()->where('client_uuid', $data['client_uuid'])->first();
        if ($existing !== null) {
            if ($existing->user_id !== $user->id || $existing->size !== (int) $data['size']) {
                throw new ApiError('IDEMPOTENCY_CONFLICT');
            }
            if ($existing->status === BackupUpload::UPLOADING && $existing->expires_at->isPast()) {
                throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Unggahan ini sudah kedaluwarsa. Pilih berkas lagi.']);
            }

            return $this->respond($existing);
        }

        $free = BackupEngine::freeBytes(Uploads::folder());
        if ($free === null || $free < (int) $data['size'] + (int) config('backup.min_free_bytes')) {
            throw new ApiError('DISK_LOW');
        }
        Uploads::ensureFolder();
        $chunk = (int) config('backup.upload.chunk_bytes');
        $upload = BackupUpload::query()->create([
            'uuid' => (string) Str::uuid(),
            'client_uuid' => $data['client_uuid'],
            'user_id' => $user->id,
            'original_name' => mb_substr(preg_replace('/[^\PC]/u', '', basename(str_replace('\\', '/', $data['name']))) ?? '', 0, self::MAX_NAME),
            'size' => (int) $data['size'],
            'chunk_bytes' => $chunk,
            'chunks_total' => (int) ceil($data['size'] / $chunk),
            'expires_at' => Carbon::now()->addHours((int) config('backup.upload.ttl_hours')),
        ]);

        return $this->respond($upload->refresh());
    }

    /** One chunk, in order. A chunk the server already has is acknowledged again without being rewritten. */
    public function chunk(Request $request, string $upload, int $index): JsonResponse
    {
        $upload = $this->mine($request, $upload);

        // A refusal that also changes the row (a lost state) is returned, not thrown, so that it commits first.
        $outcome = DB::transaction(function () use ($request, $upload, $index) {
            $row = BackupUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($row);
            if ($index < $row->chunks_received) {
                return $this->respond($row);
            }
            if ($index !== $row->chunks_received) {
                throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Potongan berkas tidak berurutan. Lanjutkan dari potongan ke-'.($row->chunks_received + 1).'.'], ['expected_index' => $row->chunks_received]);
            }
            $offset = $index * $row->chunk_bytes;
            $expected = min($row->chunk_bytes, $row->size - $offset);
            $part = Uploads::partPath($row->uuid);
            $ctxPath = Uploads::ctxPath($row->uuid);
            Uploads::ensureFolder();

            $context = $index === 0 || ! is_file($ctxPath) ? hash_init('sha256') : unserialize((string) file_get_contents($ctxPath), ['allowed_classes' => [\HashContext::class]]);
            if (! $context instanceof \HashContext || ($index > 0 && ! is_file($part))) {
                $this->fail($row, 'STATE_LOST');

                return new ApiError('PACKAGE_INVALID', ['alasan' => 'Unggahan terputus di server. Kirim ulang berkas dari awal.']);
            }

            $out = fopen($part, 'c+b');
            if ($out === false) {
                throw new ApiError('SERVER_ERROR');
            }
            try {
                chmod($part, 0600);
                ftruncate($out, $offset); // a half-written earlier attempt of this chunk goes
                fseek($out, $offset);
                $in = $request->getContent(true);
                $written = 0;
                while (! feof($in) && $written <= $expected) {
                    $buffer = fread($in, 65536);
                    if ($buffer === false || $buffer === '') {
                        break;
                    }
                    $written += strlen($buffer);
                    if ($written > $expected || fwrite($out, $buffer) !== strlen($buffer)) {
                        break;
                    }
                    hash_update($context, $buffer);
                }
                fflush($out);
            } finally {
                fclose($out);
            }
            if ($written !== $expected) {
                if (($handle = fopen($part, 'r+b')) !== false) {
                    ftruncate($handle, $offset);
                    fclose($handle);
                }

                return new ApiError('PACKAGE_INVALID', ['alasan' => 'Potongan berkas tidak lengkap. Kirim potongan ini lagi.']);
            }
            file_put_contents($ctxPath, serialize($context), LOCK_EX);
            @chmod($ctxPath, 0600);
            $row->update(['chunks_received' => $index + 1]);

            return $this->respond($row->refresh());
        });

        return $this->settle($outcome);
    }

    /** The size and the SHA-256 must match what the browser computed; then the plain header must say Kasir Latansa. */
    public function complete(Request $request, string $upload): JsonResponse
    {
        $upload = $this->mine($request, $upload);
        $data = $request->validate(['sha256' => ['required', 'string', 'regex:/^[0-9a-fA-F]{64}$/']]);
        $claimed = strtolower($data['sha256']);

        $outcome = DB::transaction(function () use ($upload, $claimed) {
            $row = BackupUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail();
            if ($row->status === BackupUpload::COMPLETE) {
                return $this->respond($row); // a repeated complete is the same answer
            }
            $this->assertOpen($row);
            $part = Uploads::partPath($row->uuid);
            if ($row->chunks_received !== $row->chunks_total || ! is_file($part) || filesize($part) !== $row->size) {
                throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Unggahan belum lengkap. Kirim potongan yang tersisa.']);
            }
            $context = unserialize((string) @file_get_contents(Uploads::ctxPath($row->uuid)), ['allowed_classes' => [\HashContext::class]]);
            if (! $context instanceof \HashContext) {
                $this->fail($row, 'STATE_LOST');

                return new ApiError('PACKAGE_INVALID', ['alasan' => 'Unggahan terputus di server. Kirim ulang berkas dari awal.']);
            }
            if (! hash_equals(hash_final($context), $claimed)) {
                $this->fail($row, 'SHA_MISMATCH');

                return new ApiError('PACKAGE_INVALID', ['alasan' => 'Berkas rusak saat dikirim: SHA-256 tidak cocok. Kirim ulang berkas dari awal.']);
            }
            try {
                $header = Package::header($part);
            } catch (PackageException $e) {
                $this->fail($row, $e->reason);

                return new ApiError('PACKAGE_INVALID', ['alasan' => $e->userMessage()]);
            }
            $final = Uploads::finalPath($row->uuid);
            if (! rename($part, $final)) {
                throw new ApiError('SERVER_ERROR');
            }
            chmod($final, 0600);
            @unlink(Uploads::ctxPath($row->uuid));
            $row->update([
                'status' => BackupUpload::COMPLETE,
                'completed_at' => now(),
                'expires_at' => Carbon::now()->addHours((int) config('backup.upload.ttl_hours')),
                'header' => array_intersect_key($header, array_flip(['key_id', 'created_at', 'kind', 'app_version', 'schema_version', 'pg_version'])),
            ]);
            Audit::record('backup.uploaded', $row, ['size' => $row->size, 'key_id' => $header['key_id'] ?? null, 'package_created_at' => $header['created_at'] ?? null], $row->uuid);

            return $this->respond($row->refresh());
        });

        return $this->settle($outcome);
    }

    private function settle(JsonResponse|ApiError $outcome): JsonResponse
    {
        if ($outcome instanceof ApiError) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * The user's own upload only; another Owner's is not found. It is looked up here, not by route binding, so that the
     * permission middleware answers first: a caller without backup.manage is refused with 403, never told 404.
     */
    private function mine(Request $request, string $uuid): BackupUpload
    {
        $upload = BackupUpload::query()->where('uuid', $uuid)->firstOrFail();
        abort_unless($upload->user_id === $request->user()->id, 404);

        return $upload;
    }

    private function assertOpen(BackupUpload $row): void
    {
        if ($row->status !== BackupUpload::UPLOADING || $row->expires_at->isPast()) {
            throw new ApiError('PACKAGE_INVALID', ['alasan' => 'Unggahan ini sudah selesai, gagal atau kedaluwarsa. Pilih berkas lagi.']);
        }
    }

    /** A failed upload keeps its row but loses its files: the browser starts again with a new client_uuid. */
    private function fail(BackupUpload $row, string $reason): void
    {
        foreach ([Uploads::partPath($row->uuid), Uploads::ctxPath($row->uuid), Uploads::finalPath($row->uuid)] as $file) {
            @unlink($file);
        }
        $row->update(['status' => BackupUpload::FAILED, 'failure_reason' => $reason]);
    }

    private function respond(BackupUpload $upload): JsonResponse
    {
        return response()->json(['upload' => self::view($upload)])->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    public static function view(BackupUpload $upload): array
    {
        return [
            'uuid' => $upload->uuid,
            'name' => $upload->original_name,
            'size' => $upload->size,
            'chunk_bytes' => $upload->chunk_bytes,
            'chunks_total' => $upload->chunks_total,
            'chunks_received' => $upload->chunks_received,
            'status' => $upload->status,
            'expires_at' => $upload->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'package' => $upload->header,
        ];
    }
}
