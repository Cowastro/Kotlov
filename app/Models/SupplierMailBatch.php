<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupplierMailBatch extends Model
{
    protected $guarded = [];

    protected $hidden = ['payload'];

    protected $casts = ['payload' => 'encrypted:array', 'source_date' => 'date', 'applied_at' => 'datetime', 'reverted_at' => 'datetime'];
}
