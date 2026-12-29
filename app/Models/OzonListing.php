<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What Ozon says about one of our goods; filled by ozon:pull, the price also after a change in /admin/ozon. */
class OzonListing extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['price' => 'decimal:2', 'problems' => 'array', 'fees' => 'array', 'price_index' => 'array', 'barcodes' => 'array', 'content_rating' => 'float', 'synced_at' => 'datetime'];
}
