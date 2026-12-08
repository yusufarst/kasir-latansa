<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The single ops_status row (id = 1): the worker's heartbeat and the backup volume's disk figures. */
class OpsStatus extends Model
{
    public const ID = 1;

    public $timestamps = false;

    protected $table = 'ops_status';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_heartbeat_at' => 'datetime',
            'updated_at' => 'datetime',
            'backups_free_bytes' => 'integer',
            'backups_total_bytes' => 'integer',
        ];
    }
}
