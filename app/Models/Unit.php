<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Unit of measure (docs/03 §3.2); allows_decimal is fixed once a product uses it. */
class Unit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['allows_decimal' => 'boolean'];
    }
}
