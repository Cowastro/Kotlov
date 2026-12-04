<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ManagerTelegramLink extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['token_hash', 'candidate_chat_id'];

    protected $casts = ['expires_at' => 'datetime'];
}
