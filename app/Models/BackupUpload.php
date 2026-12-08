<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A package being uploaded from a drive into incoming/ (docs/09 §9 step 1, BKP-UPLOAD). The file on the
 * server is named from the uuid (`upload-<uuid>.part`, then `.klb`), never from the client's name.
 */
class BackupUpload extends Model
{
    public const UPLOADING = 'UPLOADING';

    public const COMPLETE = 'COMPLETE';

    public const FAILED = 'FAILED';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'chunk_bytes' => 'integer',
            'chunks_total' => 'integer',
            'chunks_received' => 'integer',
            'header' => 'array',
            'created_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
