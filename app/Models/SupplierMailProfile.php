<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupplierMailProfile extends Model
{
    protected $guarded = [];

    protected $casts = ['settings' => 'array', 'automatic_updates' => 'boolean', 'approved_at' => 'datetime', 'watermark_date' => 'date'];
}
