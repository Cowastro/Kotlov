<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CrmMailAssessment extends Model
{
    protected $guarded = [];

    protected $hidden = ['payload'];

    protected $casts = ['payload' => 'encrypted:array', 'action_required' => 'boolean', 'reply_required' => 'boolean', 'approved_at' => 'datetime'];
}
