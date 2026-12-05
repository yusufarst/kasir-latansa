<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An applied payment of a sale with the method's name and kind as snapshots (BR-07). */
class SalePayment extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
