<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductLabelBatch extends Model
{
    protected $table = 'product_label_batches';

    protected $guarded = [];

    protected $casts = ['lines' => 'array', 'issued_at' => 'datetime', 'verified_at' => 'datetime', 'verification_diff' => 'array', 'expected_facts' => 'array'];
}
