<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactCheckoutLink extends Model
{
    protected $guarded = [];

    protected $hidden = ['token_hash', 'token_encrypted', 'sms_id'];

    protected $casts = [
        'token_encrypted' => 'encrypted', 'quantity' => 'integer', 'retail_price' => 'decimal:2',
        'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'confirmed_at' => 'datetime',
        'sms_attempted_at' => 'datetime', 'sms_sent_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(ContactRequest::class, 'contact_request_id');
    }
}
