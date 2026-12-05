<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A cashier's shift at one outlet (docs/03 §3.4, BR-08, BR-09); changed only by shift commits. */
class Shift extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'opening_float' => 'integer',
            'opened_at' => 'datetime',
            'counted_at' => 'datetime',
            'closed_at' => 'datetime',
            'business_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }
}
