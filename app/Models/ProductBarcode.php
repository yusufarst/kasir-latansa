<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A barcode as scanned (BR-19): case-sensitive, leading zeros kept, unique across products and packs. */
class ProductBarcode extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ProductPack::class);
    }
}
