<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class YandexShipment extends Model
{
    public const TERMINAL = ['delivered', 'delivered_finish', 'returned', 'returned_finish', 'cancelled', 'cancelled_with_payment', 'cancelled_by_taxi', 'cancelled_with_items_on_hands', 'failed', 'performer_not_found'];

    public const LABELS = [
        'closed' => 'Расчёт закрыт',
        'draft' => 'Черновик', 'quoted' => 'Стоимость рассчитана', 'creating' => 'Создаётся заявка', 'create_uncertain' => 'Уточнить результат создания', 'create_rejected' => 'Заявка не принята',
        'new' => 'Создана', 'estimating' => 'Яндекс рассчитывает стоимость', 'estimating_failed' => 'Не удалось оценить', 'ready_for_approval' => 'Ожидает вызова курьера',
        'accepted' => 'Подтверждена', 'performer_lookup' => 'Поиск курьера', 'performer_draft' => 'Поиск курьера', 'performer_found' => 'Курьер едет за товаром',
        'pickup_arrived' => 'Курьер на складе', 'ready_for_pickup_confirmation' => 'Передайте курьеру код', 'pickuped' => 'Товар у курьера',
        'delivery_arrived' => 'Курьер у покупателя', 'ready_for_delivery_confirmation' => 'Подтверждается вручение', 'pay_waiting' => 'Яндекс ожидает оплату',
        'delivered' => 'Вручено покупателю', 'delivered_finish' => 'Доставка завершена', 'returning' => 'Возвращается на склад', 'return_arrived' => 'Курьер вернулся на склад',
        'ready_for_return_confirmation' => 'Подтвердите приём возврата кодом', 'returned' => 'Товар возвращён', 'returned_finish' => 'Возврат завершён',
        'cancelled' => 'Отменена бесплатно', 'cancelled_with_payment' => 'Отменена платно', 'cancelled_by_taxi' => 'Отменена перевозчиком', 'cancelled_with_items_on_hands' => 'Отменена без возврата товара',
        'failed' => 'Доставка не выполнена', 'performer_not_found' => 'Курьер не найден', 'unknown' => 'Уточняется статус',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['payload', 'pending_payload', 'order_fingerprint', 'details', 'tracking_url'];

    protected $casts = [
        'payload' => 'encrypted:array', 'pending_payload' => 'encrypted:array', 'details' => 'encrypted:array', 'tracking_url' => 'encrypted',
        'quote_price' => 'decimal:2', 'price' => 'decimal:2', 'final_price' => 'decimal:2', 'version' => 'integer',
        'quoted_at' => 'datetime', 'offer_expires_at' => 'datetime', 'provider_updated_at' => 'datetime', 'last_checked_at' => 'datetime', 'next_check_at' => 'datetime',
        'operation_started_at' => 'datetime', 'accepted_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->status] ?? 'Уточняется статус';
    }

    public function terminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }

    public function amendable(): bool
    {
        return $this->claim_id && ! $this->accepted_at && in_array($this->status, ['new', 'estimating', 'estimating_failed', 'ready_for_approval'], true) && in_array($this->operation, [null, 'edit'], true);
    }

    public function editable(): bool
    {
        return ! $this->claim_id && ! $this->operation && in_array($this->status, ['draft', 'quoted', 'create_rejected'], true);
    }
}
