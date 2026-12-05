<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A pack of a product, e.g. Dus = 12 pcs (docs/03 §3.3, CAP-09). */
class ProductPack extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['factor_milli' => 'integer', 'is_active' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
