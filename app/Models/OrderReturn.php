<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderReturn extends Model
{
    public const ACTIVE = ['requested', 'ready', 'received'];

    public const STATUSES = [
        'requested' => 'Заявка на возврат принята',
        'ready' => 'Можно отправлять',
        'received' => 'Товар получен магазином',
        'refunded' => 'Деньги возвращены',
        'rejected' => 'Возврат отклонён',
        'closed' => 'Возврат закрыт без выплаты',
    ];

    protected $fillable = [
        'status', 'items', 'reason', 'refund_bank_details', 'branch_id', 'branch_label', 'tracking_number', 'label_signature', 'shop_pays_shipping',
        'approved_at', 'approved_by', 'received_at', 'received_by', 'refund_amount', 'refund_reference',
        'closed_at', 'closed_by', 'resolution',
        'receipt_path', 'receipt_sha256', 'receipt_refund_amount', 'receipt_created_at', 'receipt_created_by', 'receipt_seller',
    ];

    protected $hidden = ['label_signature', 'refund_reference', 'refund_bank_details', 'receipt_path', 'receipt_sha256'];

    protected $casts = [
        'items' => 'array',
        'receipt_refund_amount' => 'decimal:2',
        'receipt_seller' => 'array',
        'receipt_created_at' => 'datetime',
        'refund_bank_details' => 'encrypted:array',
        'shop_pays_shipping' => 'boolean',
        'refund_amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'received_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function label(): string
    {
        return self::STATUSES[$this->status];
    }

    public static function allowsRequest(Order $order): bool
    {
        return ! $order->is_internal && $order->delivery_type === 'evropochta'
            && $order->status !== 'cancelled'
            && (in_array($order->status, ['delivered', 'completed'], true) || $order->carrier_stage === 'delivered');
    }
}
