<?php

namespace App\Http\Controllers\Admin;

use App\Models\BackupRun;
use App\Models\BackupTransfer;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Commit;
use App\Support\CommitResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * admin.backup.transfers.store (docs/09 §7): one row per stage of an external-copy attempt, so the history never
 * claims more than was checked. FILE_VERIFIED is only ever recorded when the browser's SHA-256 equals the
 * package's; EXTERNAL_CONFIRMED is the Owner's word and needs a FILE_VERIFIED stage before it.
 */
class BackupTransferController
{
    public function store(Request $request, string $run): JsonResponse
    {
        // Looked up by its public UUID after the permission check, so a role without backup.manage learns nothing.
        $run = BackupRun::query()->where('uuid', $run)->firstOrFail();
        $request->merge([
            'sha256' => is_string($request->input('sha256')) ? strtolower(trim($request->input('sha256'))) : $request->input('sha256'),
            'reason' => $this->clean($request->input('reason')),
            'drive_label' => $this->clean($request->input('drive_label')),
        ]);
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'stage' => ['required', Rule::in(BackupTransfer::STAGES)],
            'method' => ['nullable', Rule::requiredIf(fn () => $request->input('stage') !== 'EXTERNAL_CONFIRMED'), Rule::in(BackupTransfer::METHODS)],
            'sha256' => ['nullable', Rule::requiredIf(fn () => $request->input('stage') === 'FILE_VERIFIED'), 'regex:/^[0-9a-f]{64}$/'],
            'reason' => ['nullable', 'string', 'max:200'],
            'drive_label' => ['nullable', 'string', 'max:60'],
        ], [
            'stage.*' => 'Tahap tidak dikenal.',
            'method.*' => 'Cara penyimpanan tidak dikenal.',
            'sha256.*' => 'Sidik jari berkas (SHA-256) tidak valid.',
            'reason.max' => 'Alasan maksimal 200 karakter.',
            'drive_label.max' => 'Nama drive maksimal 60 karakter.',
        ]);
        $stage = $data['stage'];
        $method = $data['method'] ?? null;
        if (($stage === 'STARTED' && $method === 'CHECK') || ($stage === 'FILE_VERIFIED' && $method === 'DOWNLOAD')) {
            throw ValidationException::withMessages(['method' => 'Cara penyimpanan tidak cocok dengan tahap ini.']);
        }
        $user = $request->user();

        $result = Commit::run($user, 'admin.backup.transfers.store', $data['client_uuid'], [
            'run' => $run->uuid, 'stage' => $stage, 'method' => $method, 'sha256' => $data['sha256'] ?? null,
            'reason' => $data['reason'] ?? null, 'drive_label' => $data['drive_label'] ?? null,
        ], function () use ($run, $user, $data, $stage, $method): CommitResult {
            $locked = BackupRun::query()->whereKey($run->id)->lock('for share')->firstOrFail();
            if ($locked->status !== BackupRun::VERIFIED) {
                throw new ApiError('DOCUMENT_STATE', ['status' => 'tidak tersedia untuk disalin']);
            }

            $row = ['backup_run_id' => $locked->id, 'user_id' => $user->id, 'method' => $method, 'stage' => $stage];
            if ($stage === 'FILE_VERIFIED') {
                // The server decides: a hash that differs from the package is a failed transfer, never a verified one.
                if (! hash_equals((string) $locked->sha256, $data['sha256'])) {
                    $row['stage'] = 'TRANSFER_FAILED';
                    $row['reason'] = 'SHA-256 berkas tidak sama dengan backup.';
                } else {
                    $row['sha256'] = $data['sha256'];
                }
            } elseif ($stage === 'TRANSFER_FAILED') {
                $row['reason'] = $data['reason'] ?? null;
            } elseif ($stage === 'EXTERNAL_CONFIRMED') {
                $verified = BackupTransfer::query()->where('backup_run_id', $locked->id)->where('stage', 'FILE_VERIFIED')->orderByDesc('id')->first();
                if ($verified === null) {
                    throw ValidationException::withMessages(['stage' => 'Periksa dulu berkas di drive, lalu catat salinan eksternal.']);
                }
                $row['method'] = $verified->method;
                $row['drive_label'] = $data['drive_label'] ?? null;
            }

            $transfer = BackupTransfer::query()->create($row);
            Audit::record('backup.transfer', $locked, array_filter([
                'stage' => $transfer->stage, 'method' => $transfer->method, 'drive_label' => $transfer->drive_label,
            ], fn ($v) => $v !== null), $locked->uuid);

            return new CommitResult(['transfer' => $transfer->id, 'stage' => $transfer->stage, 'method' => $transfer->method], 'backup_transfer', $transfer->id);
        });

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    private function clean(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
