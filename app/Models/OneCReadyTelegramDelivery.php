<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OneCReadyTelegramDelivery extends Model
{
    protected $table = 'onec_ready_telegram_deliveries';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'order_id', 'user_id', 'document_key', 'status', 'attempted_at', 'sent_at', 'message_id', 'channel', 'chat_id', 'notification_id'];

    protected $hidden = ['chat_id'];

    protected $casts = ['attempted_at' => 'datetime', 'sent_at' => 'datetime'];
}
