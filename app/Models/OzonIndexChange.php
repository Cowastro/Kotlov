<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** History of the Ozon price index of our goods; rival_price is in BYN. */
class OzonIndexChange extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['price' => 'decimal:2', 'rival_price' => 'decimal:2', 'notified_at' => 'datetime'];
}
