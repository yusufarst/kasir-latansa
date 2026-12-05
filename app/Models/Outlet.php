<?php

namespace App\Models;

use Database\Factories\OutletFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An outlet (docs/03 §3.2). The code is fixed after the first document (BR-22); outlets are
 * deactivated, never deleted (BR-21).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 * @property bool $allow_negative_stock
 * @property int $version
 */
class Outlet extends Model
{
    /** @use HasFactory<OutletFactory> */
    use HasFactory;

    protected $guarded = ['id', 'version', 'updated_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'allow_negative_stock' => 'boolean', 'version' => 'integer'];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_outlets');
    }
}
