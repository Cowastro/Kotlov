<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OfficeAssistantDraft extends Model
{
    protected $guarded = [];

    protected $hidden = ['payload'];

    protected $casts = ['payload' => 'encrypted:array', 'approved_at' => 'datetime'];

    public function officeCase()
    {
        return $this->belongsTo(OfficeAssistantCase::class, 'case_id');
    }
}
