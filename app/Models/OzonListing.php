<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What Ozon says about one of our goods; filled by ozon:pull, never edited here. */
class OzonListing extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['price' => 'decimal:2', 'problems' => 'array', 'synced_at' => 'datetime'];
}
