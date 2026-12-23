<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A TB, BK or SO document (docs/03 §3.5), written only by the stock commits; the model names it as an audit subject. */
class StockDocument extends Model
{
    protected $guarded = [];
}
