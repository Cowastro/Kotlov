<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductLabelDocument extends Model
{
    protected $table = 'product_label_documents';

    protected $guarded = [];

    protected $casts = ['snapshot' => 'array'];
}
