<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Payment method (docs/03 §3.2): exactly one cash method, never deactivated. */
class PaymentMethod extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['requires_reference' => 'boolean', 'is_active' => 'boolean'];
    }
}
