<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An Ozon order (FBS posting); filled by ozon:pull. */
class OzonPosting extends Model
{
    public const STATUSES = [
        'awaiting_registration' => 'Ожидает регистрации',
        'acceptance_in_progress' => 'Идёт приёмка',
        'awaiting_approve' => 'Ожидает подтверждения',
        'awaiting_verification' => 'Создан',
        'awaiting_packaging' => 'Нужно собрать',
        'awaiting_deliver' => 'Нужно отгрузить',
        'arbitration' => 'Спор',
        'client_arbitration' => 'Спор по доставке',
        'delivering' => 'Доставляется',
        'driver_pickup' => 'У водителя',
        'delivered' => 'Доставлен',
        'cancelled' => 'Отменён',
        'cancelled_from_split_pending' => 'Отменён (разделён)',
        'not_accepted' => 'Не принят на сортировке',
        'sent_by_seller' => 'Отправлен продавцом',
    ];

    /** Waiting for us. */
    public const TO_SHIP = ['awaiting_approve', 'awaiting_verification', 'awaiting_packaging', 'awaiting_deliver'];

    /** Still in our hands: Ozon keeps its own reserve for them. */
    public const NOT_SHIPPED = ['awaiting_registration', 'acceptance_in_progress', ...self::TO_SHIP];

    /** Nothing left the warehouse for good. */
    public const CANCELLED = ['cancelled', 'cancelled_from_split_pending'];

    protected $guarded = ['id'];

    protected $casts = ['products' => 'array', 'ordered_at' => 'datetime', 'ship_by' => 'datetime', 'notified_at' => 'datetime',
        'onec_entered_at' => 'datetime'];

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
