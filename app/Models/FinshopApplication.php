<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinshopApplication extends Model
{
    public const PORTAL_LIST = 'https://shop.finshop.by/app/order/list';

    public const NUMBER_PATTERN = '/^\d{3}-\d{4}-\d{6}$/D';

    // Finshop status dictionary: 4, 10, 11.
    public const POSITIVE_STATUSES = ['Подписана', 'Утверждена', 'В ожидании доставки'];

    protected $fillable = ['number', 'status', 'amount', 'checked_at', 'attempted_at', 'sync_error'];

    protected $casts = ['amount' => 'decimal:2', 'checked_at' => 'datetime', 'attempted_at' => 'datetime'];

    public static function supports(Order $order): bool
    {
        return $order->payment_type === 'installment_6';
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function hasPositiveStatus(): bool
    {
        return in_array($this->status, self::POSITIVE_STATUSES, true);
    }

    public function portalUrl(): string
    {
        return self::detailsUrl($this->number);
    }

    public static function detailsUrl(string $number): string
    {
        return 'https://shop.finshop.by/app/order/details/'.rawurlencode($number);
    }
}
