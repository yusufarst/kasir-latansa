<?php

namespace App\Models;

use App\Models\Casts\Bytea;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recovery request (docs/09 §9, §9.1). Created QUEUED by the web app; the ops worker validates it
 * (VALIDATING, VALIDATED), the Owner confirms (CONFIRMED) and the worker runs it (RUNNING) to
 * COMPLETED or FAILED. `sealed_key` never leaves the model: it is hidden and the status check in the
 * schema keeps it from outliving the request.
 */
class RecoveryRequest extends Model
{
    public const QUEUED = 'QUEUED';

    public const VALIDATING = 'VALIDATING';

    public const VALIDATED = 'VALIDATED';

    public const CONFIRMED = 'CONFIRMED';

    public const RUNNING = 'RUNNING';

    public const COMPLETED = 'COMPLETED';

    public const FAILED = 'FAILED';

    public const CANCELLED = 'CANCELLED';

    public const EXPIRED = 'EXPIRED';

    /** The states in which a request still holds the one active slot (and may hold a sealed key). */
    public const ACTIVE = [self::QUEUED, self::VALIDATING, self::VALIDATED, self::CONFIRMED, self::RUNNING];

    public const MODES = ['drill', 'restore'];

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['sealed_key'];

    /** Every column but the sealed key: what the web app reads, so the key never rides on a model. */
    public const SAFE_COLUMNS = [
        'id', 'uuid', 'mode', 'status', 'requested_by', 'confirmed_by', 'backup_run_id', 'backup_upload_id', 'key_id', 'seal_id',
        'summary', 'result', 'step', 'step_at', 'failure_reason', 'failure_detail', 'previous_database', 'previous_files',
        'created_at', 'validated_at', 'confirmed_at', 'started_at', 'finished_at', 'expires_at',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function scopeSafe(Builder $query): Builder
    {
        return $query->select(self::SAFE_COLUMNS);
    }

    /** Route binding by uuid, without the sealed key. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return $this->newQuery()->safe()->where($field ?? 'uuid', $value)->first();
    }

    protected function casts(): array
    {
        return [
            'sealed_key' => Bytea::class,
            'summary' => 'array',
            'result' => 'array',
            'created_at' => 'datetime',
            'validated_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
            'step_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class, 'backup_run_id');
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(BackupUpload::class, 'backup_upload_id');
    }
}
