<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class DotReviewConnection extends Model
{
    protected $guarded = [];

    protected $casts = [
        'enabled' => 'boolean', 'mailbox_ids' => 'array', 'event_types' => 'array',
        'verified_at' => 'datetime', 'enabled_at' => 'datetime',
        'last_signal_at' => 'datetime', 'last_opened_at' => 'datetime', 'last_result_at' => 'datetime',
    ];

    public static function settings(): self
    {
        return self::find(1) ?? new self(['id' => 1, 'enabled' => false, 'mailbox_ids' => [],
            'event_types' => ['customer_message', 'supplier_reply']]);
    }
}
