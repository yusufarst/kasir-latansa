<?php

namespace App\Models;

use App\Models\Casts\Bytea;
use Illuminate\Database\Eloquent\Model;

/**
 * A backup key row (docs/09 §6.2): the public key, the Argon2id parameters that turn the recovery
 * code into the key pair, and its id. The code and the secret key are never stored. At most one row
 * is active (partial unique index); older rows stay so packages made under them can be listed.
 */
class BackupEncryptionKey extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'backup_keys';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'public_key' => Bytea::class,
            'salt' => Bytea::class,
            'opslimit' => 'integer',
            'memlimit' => 'integer',
            'active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
