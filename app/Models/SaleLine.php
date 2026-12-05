<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A sale line with its price and cost snapshots (BR-03, BR-15, BR-20). */
class SaleLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'track_stock' => 'boolean',
            'qty_milli' => 'integer',
            'unit_price' => 'integer',
            'line_amount' => 'integer',
            'discount_amount' => 'integer',
            'net_amount' => 'integer',
            'cost_amount' => 'integer',
            'cost_missing' => 'boolean',
            'returned_qty_milli' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
