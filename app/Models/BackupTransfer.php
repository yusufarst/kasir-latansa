<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stage of an external-copy attempt (docs/09 §7). Stages are separate rows so the history never
 * claims more than was checked: FILE_VERIFIED is a read-back hash, EXTERNAL_CONFIRMED is the owner's word.
 */
class BackupTransfer extends Model
{
    public const UPDATED_AT = null;

    public const METHODS = ['FSA', 'DOWNLOAD', 'CHECK'];

    public const STAGES = ['STARTED', 'FILE_VERIFIED', 'TRANSFER_FAILED', 'EXTERNAL_CONFIRMED'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class, 'backup_run_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
