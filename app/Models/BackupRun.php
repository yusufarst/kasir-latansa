<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One backup attempt (docs/09 §6.3). Created QUEUED by the web app, the operator or the daily
 * schedule; the ops worker moves it to RUNNING and then VERIFIED or FAILED, and retention to PRUNED.
 */
class BackupRun extends Model
{
    public const KINDS = ['daily', 'manual', 'pre-migration', 'pre-recovery'];

    public const QUEUED = 'QUEUED';

    public const RUNNING = 'RUNNING';

    public const VERIFIED = 'VERIFIED';

    public const FAILED = 'FAILED';

    public const PRUNED = 'PRUNED';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'info' => 'array',
            'size' => 'integer',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'pruned_at' => 'datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(BackupTransfer::class)->orderBy('id');
    }
}
