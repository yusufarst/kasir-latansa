<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Product (docs/03 §3.3, BR-19–BR-21). Deactivated, never deleted. */
class Product extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'min_stock_milli' => 'integer',
            'track_stock' => 'boolean',
            'is_sellable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class)->orderBy('id');
    }

    public function packs(): HasMany
    {
        return $this->hasMany(ProductPack::class)->orderBy('id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /** BR-20: sellable only when active, marked sellable and priced. */
    public function canBeSold(): bool
    {
        return $this->is_active && $this->is_sellable && $this->price > 0;
    }
}
