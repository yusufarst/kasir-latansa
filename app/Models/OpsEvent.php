<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the ops worker's log (docs/09 §9): what happened to which run. The detail holds no secret. */
class OpsEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** Records one event on the given connection (null = default); the caller never passes a secret. */
    public static function record(?string $connection, string $kind, ?int $backupRunId = null, array $detail = []): self
    {
        return static::on($connection)->create(['kind' => $kind, 'backup_run_id' => $backupRunId, 'detail' => $detail]);
    }

    protected function casts(): array
    {
        return ['at' => 'datetime', 'detail' => 'array'];
    }
}
