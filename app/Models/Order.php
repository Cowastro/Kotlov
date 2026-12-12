<?php

namespace App\Models;

use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OrderSupplyTaskHandler;
use App\Services\Integrations\OneCBridge\OrderTaskHandler;
use App\Services\Marketplaces\DealByOrderStatusSync;
use App\Services\Orders\OrderDeliveryPreparation;
use App\Services\Orders\OrderItemSupplyContextResolver;
use App\Services\Orders\OrderStatusSmsNotifier;
use App\Services\Orders\OrderWorkflow;
use App\Services\Telephony\OrderCallHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    protected $hidden = ['delivery_preparation', 'assistant_review', 'intake_channel'];

    public const DEAL_STAGES = [
        'received' => 'Принят',
        'contacted' => 'Проверка',
        'agreed' => 'В обработке',
        'processing' => 'Комплектация',
        'handover' => 'Доставка',
        'completed' => 'Получен',
    ];

    public function fulfillmentDealStage(): string
    {
        return self::fulfillmentDealStageForStatus($this->status);
    }

    public static function fulfillmentDealStageForStatus(?string $status): string
    {
        return match ($status) {
            'checking' => 'contacted',
            'confirmed' => 'agreed',
            'processing', 'waiting_payment', 'paid' => 'processing',
            'shipped' => 'handover',
            'delivered', 'completed' => 'completed',
            default => 'received',
        };
    }

    public function effectiveDealStage(): string
    {
        // Old manual CRM marks must not claim a check, dispatch or receipt
        // that has not happened in the order workflow.
        return $this->fulfillmentDealStage();
    }

    /** @return array<string, OrderStatusHistory> */
    public function dealStageHistory(): array
    {
        $stages = [];
        foreach ($this->statusHistory->sortBy([['created_at', 'desc'], ['id', 'desc']]) as $event) {
            $stage = $event->enteredDealStage();
            if ($stage !== null && ! isset($stages[$stage])) {
                $stages[$stage] = $event;
            }
        }

        return $stages;
    }

    public function yandexShipments(): HasMany
    {
        return $this->hasMany(YandexShipment::class);
    }

    public function latestYandexShipment(): HasOne
    {
        return $this->hasOne(YandexShipment::class)->latestOfMany();
    }

    public function dealIsActive(): bool
    {
        return ! $this->isArchivedAsIrrelevant()
            && ! in_array($this->status, ['cancelled', 'delivered', 'completed'], true);
    }

    public function canRequestCustomerReview(): bool
    {
        return $this->status !== 'cancelled' && $this->effectiveDealStage() === 'completed';
    }

    public function canAutoRequestCustomerReview(): bool
    {
        return ! $this->is_internal && ! $this->archived_at
            && $this->canRequestCustomerReview()
            && ! $this->review_sms_attempted_at && ! $this->review_sms_sent_at
            && filled($this->customer_phone);
    }

    public function dealControlLabel(): string
    {
        if (! $this->dealIsActive()) {
            return $this->isArchivedAsIrrelevant() ? 'В архиве'
                : ($this->status === 'cancelled' ? 'Закрыт с причиной' : 'Работа завершена');
        }
        if ($this->hasAutomaticDealControl()) {
            return 'Этап ведётся в 1С';
        }
        if (! $this->deal_control_at || blank($this->deal_next_action)) {
            return 'Назначьте следующий шаг и контроль';
        }

        $prefix = $this->deal_on_hold
            ? ($this->deal_control_at->isPast() ? 'Вернуть в работу · ' : 'Отложен до ')
            : ($this->deal_control_at->isPast() ? 'Просрочено · ' : 'Контроль · ');

        return $prefix.$this->deal_control_at->timezone('Europe/Minsk')->format('d.m H:i');
    }

    public function hasAutomaticDealControl(): bool
    {
        return $this->onec_posted === true && OrderWorkflow::managedBy1c($this);
    }

    public function scopeRequiresManualDealControl(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $automatic): Builder => $automatic
            ->whereIn('orders.status', ['processing', 'shipped'])
            ->whereNotNull('orders.onec_order_guid')
            ->whereRaw("TRIM(orders.onec_order_guid) <> ''")
            ->whereNotNull('orders.onec_posted')
            ->where('orders.onec_posted', true)
            ->where('orders.onec_deleted', false));
    }

    public function scopeDealControl(Builder $query, string $queue): Builder
    {
        $query->operationallyActive();

        return match ($queue) {
            'overdue' => $query->requiresManualDealControl()->whereNotNull('deal_control_at')->where('deal_control_at', '<=', now()),
            'today' => $query->requiresManualDealControl()->whereBetween('deal_control_at', [
                now('Europe/Minsk')->startOfDay()->utc(), now('Europe/Minsk')->endOfDay()->utc(),
            ]),
            'unscheduled' => $query->requiresManualDealControl()->where(fn (Builder $missing): Builder => $missing
                ->whereNull('deal_control_at')->orWhereNull('deal_next_action')->orWhere('deal_next_action', '')),
            default => $query,
        };
    }

    public function scopeStaleFollowUp(Builder $query): Builder
    {
        $now = now();
        $cutoff = $now->copy()->subHours(48);

        return $query->operationallyActive()->requiresManualDealControl()
            ->where('orders.created_at', '<=', $cutoff)
            ->whereDoesntHave('statusHistory', fn (Builder $history): Builder => $history
                ->changedStatus()->where('created_at', '>', $cutoff))
            ->where(fn (Builder $control): Builder => $control
                ->whereNull('deal_control_at')->orWhere('deal_control_at', '<=', $now)
                ->orWhereNull('deal_next_action')->orWhereRaw("TRIM(deal_next_action) = ''"));
    }

    private ?string $pendingStatusHistoryComment = null;

    private ?int $pendingStatusHistoryId = null;

    /** A status move the customer is not told of (no SMS): an old order 1C moves, never confirmed on the site. */
    public bool $quietStatus = false;

    /** @var array<string, mixed>|null */
    private ?array $supplySummaryCache = null;

    /** @var array<string, mixed>|null */
    private ?array $managementSummaryCache = null;

    public const ONEC_SYNC_STATES = [
        'conflict' => 'Конфликт статусов',
        'unknown' => 'Неизвестный статус',
        'no_response' => 'Нет ответа 1С',
        'delayed' => 'Передача задержана',
        'confirmed' => 'Ответ получен',
        'sent' => 'Передан',
        'waiting' => 'Ожидает передачи',
        'not_queued' => 'Не передан в 1С',
    ];

    public const OPERATIONAL_PROBLEMS = [
        'needs_attention' => 'Нужна реакция',
        'missing_supplier' => 'Поставщик не определён',
        'missing_price' => 'Нет входной цены',
        'no_stock' => 'Нет подтверждённого остатка',
        'negative_margin' => 'Отрицательная маржа',
        'low_margin' => 'Низкая маржа',
        'mixed_suppliers' => 'Несколько поставщиков',
        'unassigned' => 'Без ответственного',
        'sync_problem' => 'Проблема обмена',
        'supplier_request_rejected' => 'Поставщик отклонил заявку',
        'payment_failed' => 'Ошибка оплаты',
    ];

    protected $fillable = [
        'fulfillment_customer_note', 'intake_channel',
        'user_id', 'commercial_document_id', 'crm_counterparty_id', 'crm_contact_id', 'number', 'status',
        'customer_name', 'customer_phone', 'customer_email',
        'company_name', 'company_unp', 'company_address', 'company_email',
        'delivery_type', 'delivery_region', 'delivery_city',
        'delivery_address', 'delivery_price', 'planned_delivery_date', 'evropochta_quote',
        'payment_type', 'payment_status',
        'availability_confirmed_at', 'availability_confirmed_by', 'customer_notified_at',
        'coupon_code', 'discount', 'promotion_breakdown', 'b2b_commercial_terms_snapshot',
        'subtotal', 'total',
        'comment', 'admin_comment',
        'corrected_at', 'corrected_by', 'procurement_sent_at', 'procurement_sent_by', 'procurement_recipient',
        'assigned_to', 'telegram_message_id', 'manager_id', 'onec_exported_at',
        'onec_external_id', 'onec_settlement_key', 'onec_to_pay', 'onec_paid', 'onec_shipped', 'onec_ready_to_ship', 'onec_state', 'onec_paid_percent', 'onec_shipped_percent', 'onec_paid_checked_at', 'onec_order_guid', 'onec_order_number', 'onec_status', 'onec_status_received_at',
        'archived_at', 'archived_by', 'archive_reason',
        'partner_branch_id', 'partner_status', 'partner_assigned_at', 'partner_responded_at', 'partner_note',
    ];

    protected $casts = [
        'delivery_preparation' => 'array',
        'carrier_checked_at' => 'datetime',
        'carrier_check_failed_at' => 'datetime',
        'is_internal' => 'boolean',
        'assistant_review' => 'encrypted:array',
        'deal_control_at' => 'datetime',
        'deal_stage_changed_at' => 'datetime',
        'deal_control_notified_at' => 'datetime',
        'deal_on_hold' => 'boolean',
        'deal_version' => 'integer',
        'subtotal' => 'decimal:2',
        'total' => 'decimal:2',
        'delivery_price' => 'decimal:2',
        'evropochta_quote' => 'array',
        'planned_delivery_date' => 'date',
        'discount' => 'decimal:2',
        'promotion_breakdown' => 'array',
        'b2b_commercial_terms_snapshot' => 'array',
        'onec_exported_at' => 'datetime',
        'onec_status_received_at' => 'datetime',
        'onec_posted' => 'boolean',
        'onec_to_pay' => 'decimal:2',
        'onec_paid' => 'decimal:2',
        'onec_shipped' => 'decimal:2',
        'onec_ready_to_ship' => 'boolean',
        'onec_paid_percent' => 'decimal:2',
        'onec_shipped_percent' => 'decimal:2',
        'onec_paid_checked_at' => 'datetime',
        'onec_deleted' => 'boolean',
        'onec_checked_at' => 'datetime',
        'archived_at' => 'datetime',
        'finshop_send_attempted_at' => 'datetime',
        'corrected_at' => 'datetime',
        'procurement_sent_at' => 'datetime',
        'availability_confirmed_at' => 'datetime',
        'customer_notified_at' => 'datetime',
        'partner_assigned_at' => 'datetime',
        'partner_responded_at' => 'datetime',
    ];

    // Статусы для отображения
    public const PARTNER_STATUSES = [
        'offered' => 'Передан партнёру',
        'accepted' => 'Принят партнёром',
        'declined' => 'Партнёр отказался',
    ];

    public const STATUSES = [
        'new' => 'Получен',
        'checking' => 'Проверка наличия',
        'confirmed' => 'Принят в обработку',
        'processing' => 'Комплектация',
        'shipped' => 'Передан в доставку',
        'delivered' => 'Доставлен',
        'cancelled' => 'Отменён',
    ];

    /** Причины закрытия заказа без удаления истории. */
    public const CLOSURE_REASONS = [
        'incorrect_price' => 'Неверная цена',
        'out_of_stock' => 'Нет в наличии',
        'credit_refused' => 'Отказ в кредите / рассрочке',
        'customer_refusal' => 'Отказ клиента',
        'delivery_refusal' => 'Отказ при доставке',
        'irrelevant' => 'Заявка больше не актуальна',
        'unreachable' => 'Не удалось связаться',
        'duplicate' => 'Дубль заказа',
        'test' => 'Тестовая заявка',
        'other' => 'Другая причина',
    ];

    public const PAYMENT_TYPES = [
        'cash' => 'Наличными',
        'evropochta_cod' => 'Наложенный платёж Европочты',
        'card' => 'Банковской платежной карточкой',
        'bank_transfer' => 'Безналичный расчёт',
        'currency_transfer' => 'Оплата для РФ и Казахстана',
        'installment_6' => 'Онлайн-рассрочка на 6 месяцев',
        'credit_3_years' => 'Кредит до 3 лет',
        'online_card' => 'Онлайн-оплата картой',
        'halva' => 'Карта «Халва»',
        'belgazprombank' => 'Белгазпромбанк',
        'belarusbank_magnit' => 'Беларусбанк «Магнит Green»',
        'cherepaha' => 'Карта «Черепаха» от ВТБ',
        'webpay' => 'WEBPAY',
        'invoice' => 'По счёту (для организаций)',
        'invoice_deferred' => 'По счёту с отсрочкой',
    ];

    public const DELIVERY_TYPES = [
        'yandex' => 'Яндекс Доставка',
        'vam_express' => 'ВАМ Экспресс',
        'pickup' => 'Самовывоз',
        'evropochta' => 'Европочта',
        'courier' => 'Нашим транспортом в пределах МКАД-2',
        'own_transport' => 'Нашим транспортом в города по графику',
        'transport' => 'Транспортная компания по Беларуси',
        'kit' => 'ТК КИТ — Россия, Казахстан, Армения, Киргизия',
        'b2b_delivery' => 'Доставка по согласованию',
    ];

    protected static function booted(): void
    {
        static::created(function (Order $order): void {
            app(OrderStatusSmsNotifier::class)->record($order, $order->status === 'cancelled' ? 'cancelled' : 'new', 'created');
            app(OrderCallHistory::class)->attachUnassigned($order);
        });

        static::updated(function (Order $order): void {
            $historyId = $order->pendingStatusHistoryId;
            $order->pendingStatusHistoryId = null;
            if ($historyId !== null && $order->wasChanged('status') && ! $order->quietStatus) {
                app(OrderStatusSmsNotifier::class)->record($order, $order->status, 'status:'.$historyId);
            }
            if ($order->wasChanged('customer_phone')) {
                app(OrderCallHistory::class)->attachUnassigned($order);
            }
        });

        static::updating(function (Order $order) {
            if ($order->isDirty(['manager_id', 'assigned_to']) && ($order->manager_id || filled($order->assigned_to))
                && ($review = $order->assistant_review ?: self::find($order->id)?->assistant_review)) {
                $review['state'] = 'handed_to_human';
                $review['handed_to_human_at'] = now()->toIso8601String();
                $order->setAttribute('assistant_review', $review);
            }
            if (($order->isDirty('delivery_type') && ! ($order->delivery_type === 'vam_express' && $order->getOriginal('carrier_provider') === 'vam'))
                || ($order->isDirty('evropochta_tracking_number') && $order->getOriginal('delivery_type') === 'evropochta')) {
                $order->forceFill(array_fill_keys(['carrier_provider', 'carrier_reference', 'carrier_display_reference', 'carrier_stage', 'carrier_status_text', 'carrier_checked_at', 'carrier_polled_at', 'carrier_check_failed_at'], null));
            }
            $userId = Auth::id();
            $claimedBy = trim((string) $order->getOriginal('assigned_to'));

            // An order taken in Telegram by a manager whose CRM profile lacks the Telegram name keeps only
            // assigned_to: it is still theirs, another manager's action (a correction, a stage) must not
            // claim it. Only an explicit reassignment changes assigned_to.
            if (! $order->getOriginal('manager_id') && $claimedBy !== '' && ! $order->isDirty('assigned_to')) {
                if ($order->isDirty('manager_id')) {
                    $order->manager_id = self::managerIdFor($claimedBy);
                }
            } elseif ($order->isDirty('status') && $userId && ! $order->manager_id) {
                // Автоназначение ответственного при изменении статуса из CRM
                $order->manager_id = $userId;
                $order->assigned_to = '@'.(Auth::user()->telegram_username ?? Auth::user()->name);
            }

            if ($order->isDirty(['manager_id', 'assigned_to'])) {
                $order->deal_control_notified_at = null;
            }

            // История изменений статуса
            if ($order->isDirty('status')) {
                $previous = clone $order;
                $previous->status = $order->getOriginal('status');
                $stageFrom = $previous->effectiveDealStage();
                $stageTo = $order->effectiveDealStage();
                $history = OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'user_id' => $userId,
                    'status_from' => $order->getOriginal('status'),
                    'status_to' => $order->status,
                    'comment' => $order->pendingStatusHistoryComment,
                    'deal_stage_from' => $stageFrom !== $stageTo ? $stageFrom : null,
                    'deal_stage_to' => $stageFrom !== $stageTo ? $stageTo : null,
                ]);
                $order->pendingStatusHistoryId = (int) $history->getKey();
            }
        });
    }

    /** The CRM user behind an assigned_to of «@telegram_name» or a name, or null. */
    public static function managerIdFor(?string $assignedTo): ?int
    {
        $name = mb_strtolower(ltrim(trim((string) $assignedTo), '@'));
        if ($name === '') {
            return null;
        }

        return User::query()->get(['id', 'name', 'telegram_username'])
            ->first(fn (User $user): bool => mb_strtolower(ltrim((string) $user->telegram_username, '@')) === $name
                || mb_strtolower(trim((string) $user->name)) === $name)?->id;
    }

    public function statusSms(): HasMany
    {
        return $this->hasMany(OrderStatusSms::class)->latest('id');
    }

    public function vamExpressShipments(): HasMany
    {
        return $this->hasMany(VamExpressShipment::class);
    }

    public function latestOnecOrderTask(): MorphOne
    {
        return $this->morphOne(OneCAgentTask::class, 'subject')
            ->ofMany(['id' => 'max'], fn (Builder $query): Builder => $query
                ->whereIn('type', [OrderTaskHandler::TYPE, OrderSupplyTaskHandler::TYPE]));
    }

    public function scopeOperationallyActive(Builder $query): Builder
    {
        return $query
            ->whereNull('archived_at')
            ->whereNotIn('status', ['delivered', 'completed', 'cancelled']);
    }

    public function accountingRequests(): HasMany
    {
        return $this->hasMany(OrderAccountingRequest::class)->latest('id');
    }

    public function transitionTo(string $status, ?string $historyComment = null, array $attributes = []): bool
    {
        $previousStatus = $this->status;
        $this->pendingStatusHistoryComment = $historyComment;

        try {
            $updated = $this->update([...$attributes, 'status' => $status]);

            if ($updated && $previousStatus !== $status) {
                app(DealByOrderStatusSync::class)->syncSafely($this, $historyComment);
            }

            return $updated;
        } finally {
            $this->pendingStatusHistoryComment = null;
        }
    }

    public function usesGuidedFulfillment(): bool
    {
        return ! str_starts_with((string) $this->number, 'DBY-');
    }

    public function needsFulfillmentConfirmation(): bool
    {
        if (! in_array($this->status, ['new', 'checking', 'confirmed', 'processing'], true)) {
            return false;
        }

        return $this->relationLoaded('items')
            ? $this->items->contains(fn (OrderItem $item): bool => blank($item->fulfillment_confirmed_at))
            : $this->items()->whereNull('fulfillment_confirmed_at')->exists();
    }

    public function needsEvropochtaShipment(): bool
    {
        return $this->usesGuidedFulfillment() && $this->status === 'processing' && $this->delivery_type === 'evropochta'
            && blank($this->evropochta_tracking_number);
    }

    public function executionTransferPending(): bool
    {
        return $this->exists && $this->status === 'confirmed' && app(OneCAgentTasks::class)
            ->activeFor($this, OrderTaskHandler::TYPE) !== null;
    }

    public function workflowNextStep(): string
    {
        if (in_array($this->status, ['delivered', 'completed', 'cancelled'], true)) {
            return $this->status === 'cancelled'
                ? 'Заказ закрыт. Дальнейшая передача не требуется.'
                : 'Заказ получен. Проверить оплату и взаиморасчёты.';
        }

        if ($this->usesGuidedFulfillment() && $this->needsFulfillmentConfirmation()) {
            return $this->status === 'processing'
                ? 'Подтвердите исполнение позиций, по которым ещё нет решения.'
                : 'Нажмите «Подтвердить исполнение»: наличие и входная цена подставятся из данных склада.';
        }

        if ($this->status === 'shipped' && $this->customerCarrierLabel()) {
            return $this->customerCarrierLabel().'. '.$this->customerCarrierDescription();
        }

        if (filled($this->onec_order_guid) && ! $this->onec_deleted && in_array($this->status, ['confirmed', 'processing', 'shipped'], true)) {
            return $this->status === 'shipped'
                ? ($this->delivery_type === 'pickup' ? $this->pickupReadyMessage()
                    : 'Заказ отгружен. Ожидаем подтверждение получения от перевозчика или отметку о вручении нашим транспортом.')
                : 'Заказ принят в работу. Комплектация и обеспечение обновляются из 1С; после отгрузки ожидаем данные доставки и получения.';
        }

        if ($this->needsEvropochtaShipment()) {
            $tariffStep = blank($this->evropochta_quote) ? 'Сначала подготовьте отправление и рассчитайте тариф. ' : '';

            return $this->procurementStep().$tariffStep.'После оформления отправления появятся трек-номер и ссылка на этикетку. Затем согласуйте доставку.';
        }

        if ($this->executionTransferPending()) {
            return 'Заказ принят в обработку. Передача в исполнение уже запущена — дождитесь результата; повторно отправлять заказ не нужно.';
        }

        if ($this->status === 'processing' && blank($this->onec_order_guid)) {
            $delivery = app(OrderDeliveryPreparation::class);

            return $delivery->blocker($this) ?: ($this->delivery_type === 'pickup'
                ? 'Оформите заказ в 1С. О готовности к самовывозу сообщим клиенту с номером заказа.'
                : 'Доставка согласована. Нажмите «Создать заказ в 1С»: проверьте адреса, трек / ID, оплату и передайте заказ.');
        }

        return match ($this->status) {
            'new' => $this->availabilityConfirmedForAllItems()
                ? 'Наличие подтверждено. Подтвердите заказ клиенту.'
                : 'Принять заказ и начать проверку наличия.',
            'checking' => match (true) {
                ! $this->usesGuidedFulfillment() => 'Проверить наличие и способ исполнения каждой позиции.',
                $this->hasConfirmedFulfillmentForAllItems() => 'План исполнения сохранён. Нажмите «Подтвердить заказ клиенту».',
                default => 'Добавьте позиции, чтобы подтвердить наличие.',
            },
            'confirmed' => 'Нажмите «Передать в исполнение».',
            'processing' => $this->procurementStep().'Соберите заказ и нажмите «Передать в доставку».',
            'shipped' => 'Контролировать доставку и отметить получение клиентом.',
            'delivered' => 'Заказ выполнен. Проверить оплату и взаиморасчёты.',
            'cancelled' => 'Заказ закрыт. Дальнейшая передача не требуется.',
            default => 'Уточнить текущее состояние заказа.',
        };
    }

    private function procurementStep(): string
    {
        $needsPurchase = $this->items->contains(fn (OrderItem $item): bool => in_array($item->fulfillment_route, ['supplier_purchase', 'direct_supplier'], true)
            && $item->fulfillment_availability_status !== 'reserved');

        return $needsPurchase ? 'Для закупки откройте «Исполнение и закупки → Сформировать заявки». ' : '';
    }

    public function workflowDestination(): string
    {
        return match ($this->status) {
            'new' => 'На проверку наличия',
            'checking' => 'К подтверждению наличия',
            'confirmed' => 'В исполнение / закупку',
            'processing' => 'В доставку',
            'shipped' => 'На контроль получения',
            'delivered' => 'На финансовое закрытие',
            'cancelled' => 'В архив',
            default => 'Требует разбора',
        };
    }

    public function isRetailCustomer(): bool
    {
        return blank($this->company_unp);
    }

    public function isPaymentOnReceipt(): bool
    {
        return $this->isRetailCustomer()
            && in_array($this->payment_type, ['cash', 'card', 'evropochta_cod'], true);
    }

    public function paymentStatusLabel(): string
    {
        if ($this->payment_status === 'pending' && $this->isPaymentOnReceipt()) {
            return 'Оплата при получении';
        }

        return match ($this->payment_status) {
            'paid' => 'Оплачен',
            'pending' => 'Ожидает оплаты',
            'failed' => 'Ошибка оплаты',
            'refunded' => 'Возврат',
            default => $this->payment_status ?: '—',
        };
    }

    public function paymentStatusColor(): string
    {
        return match (true) {
            $this->payment_status === 'paid' => 'success',
            $this->payment_status === 'pending' && $this->isPaymentOnReceipt() => 'info',
            $this->payment_status === 'pending' => 'warning',
            $this->payment_status === 'failed' => 'danger',
            $this->payment_status === 'refunded' => 'info',
            default => 'gray',
        };
    }

    public function canBeClosedAsIrrelevant(): bool
    {
        return in_array($this->status, ['new', 'checking', 'confirmed', 'processing'], true)
            && $this->payment_status !== 'paid'
            && $this->archived_at === null;
    }

    public function canBeClosedAfterDeliveryRefusal(): bool
    {
        return $this->status === 'shipped'
            && $this->payment_status !== 'paid'
            && $this->archived_at === null;
    }

    public function markDeliveryRefused(string $reason): bool
    {
        if (! $this->canBeClosedAfterDeliveryRefusal()) {
            return false;
        }

        $reason = 'Отказ при доставке: '.trim($reason);
        $timezone = config('app.display_timezone', 'Europe/Minsk');
        $note = '['.now()->timezone($timezone)->format('d.m.Y H:i').'] '.$reason;
        $adminComment = filled($this->admin_comment)
            ? rtrim($this->admin_comment)."\n\n".$note
            : $note;

        return $this->transitionTo('cancelled', $reason, [
            'admin_comment' => $adminComment,
            'archived_at' => now(),
            'archived_by' => Auth::id(),
            'archive_reason' => $reason,
        ]);
    }

    public function hasConfirmedFulfillmentForAllItems(): bool
    {
        if ($this->relationLoaded('items')) {
            return $this->items->isNotEmpty()
                && $this->items->every(fn (OrderItem $item): bool => filled($item->fulfillment_confirmed_at));
        }

        return $this->items()->exists()
            && ! $this->items()->whereNull('fulfillment_confirmed_at')->exists();
    }

    public function availabilityConfirmedForAllItems(): bool
    {
        return $this->items->isNotEmpty()
            && $this->items->every(fn (OrderItem $item): bool => filled($item->fulfillment_confirmed_at)
                && in_array($item->fulfillment_availability_status, ['available', 'reserved'], true)
                && in_array($item->fulfillment_route, ['own_stock', 'supplier_purchase', 'direct_supplier'], true));
    }

    public function hasPendingSupply(): bool
    {
        if ($this->hasFreshOneCReadiness()) {
            return false;
        }

        return $this->items->contains(fn (OrderItem $item) => ! in_array($item->fulfillment_availability_status, ['available', 'reserved'], true));
    }

    private function hasFreshOneCReadiness(): bool
    {
        return filled($this->onec_order_guid) && ! $this->onec_deleted && $this->onec_posted
            && $this->onec_state === 'ГотовКОтгрузке'
            && ($this->onec_paid_checked_at ?? $this->onec_status_received_at)?->gte(now()->subHours(3));
    }

    public function customerItemFulfillment(OrderItem $item): string
    {
        if ($this->status === 'shipped') {
            if (in_array($this->carrier_stage, ['accepted', 'transit', 'ready'], true)) {
                return 'Передано перевозчику: '.$item->quantity.' шт.';
            }
            if ($this->isOneCOrderShipped()) {
                return 'Отгружено: '.$item->quantity.' шт.';
            }

            return ($this->delivery_type === 'pickup' ? 'Готово к самовывозу: ' : 'Передано в доставку: ').$item->quantity.' шт.';
        }
        if ($this->hasFreshOneCReadiness() && ! in_array($this->status, ['shipped', 'delivered', 'cancelled'], true)) {
            return 'Подготовлено к отгрузке: '.$item->quantity.' шт.';
        }
        if ($this->status === 'cancelled') {
            return 'Заказ отменён. Резерв уточняйте у менеджера.';
        }

        return $item->customerFulfillmentLabel($this->status);
    }

    public function pickupReadyMessage(): string
    {
        $number = filled($this->onec_order_number) && ! $this->onec_deleted ? $this->onec_order_number : $this->number;
        $address = trim((string) config('shop.delivery_methods.pickup.address'));

        return 'Заказ '.$number.' готов к самовывозу. Ждём вас в рабочее время.'
            .($address !== '' ? ' Адрес: '.$address.'.' : '');
    }

    public function customerStatusLabel(): string
    {
        if ($this->status !== 'cancelled' && $this->customerCarrierLabel() !== null) {
            return $this->customerCarrierLabel();
        }

        return match ($this->status) {
            'confirmed' => $this->availabilityConfirmedForAllItems() ? 'Наличие подтверждено' : 'Принят в обработку',
            'new', 'checking' => 'Принят в обработку',
            'processing' => $this->hasFreshOneCReadiness() ? 'Готов к отгрузке' : 'Комплектация',
            'shipped' => $this->delivery_type === 'pickup' ? 'Готов к самовывозу' : ($this->isOneCOrderShipped() ? 'Отгружен' : 'Передан в доставку'),
            'delivered' => 'Получен',
            'cancelled' => 'Отменён',
            default => self::STATUSES[$this->status] ?? 'Состояние уточняется',
        };
    }

    public function customerCanViewDetails(): bool
    {
        return array_key_exists($this->status, self::STATUSES);
    }

    public function customerCarrierLabel(): ?string
    {
        if ($this->status === 'cancelled') {
            return null;
        }
        if ($this->status === 'delivered' && $this->carrier_stage !== 'delivered') {
            return null;
        }

        return match ($this->carrier_stage) {
            'accepted' => 'Передан перевозчику', 'transit' => 'В пути', 'ready' => $this->carrier_provider === 'yandex' ? 'Курьер у получателя' : 'Ожидает получения',
            'delivered' => 'Получен', 'attention' => 'Уточняем доставку', default => null,
        };
    }

    public function customerCarrierDescription(): string
    {
        return match ($this->carrier_stage) {
            'accepted' => 'Перевозчик подтвердил приём вашего заказа.',
            'transit' => 'Ваш заказ находится в пути.',
            'ready' => $this->carrier_provider === 'yandex' ? 'Курьер прибыл к вам и готов передать заказ.' : 'Заказ прибыл в пункт выдачи и ожидает получения.',
            'delivered' => 'Перевозчик подтвердил получение заказа. Благодарим за покупку!',
            'attention' => 'Доставка требует уточнения. Менеджер свяжется с вами.', default => '',
        };
    }

    public function isOneCOrderShipped(): bool
    {
        return filled($this->onec_order_guid) && $this->onec_posted && ! $this->onec_deleted
            && ($this->onec_doc_status === 'Закрыт' || in_array($this->onec_state, ['Закрыт', 'ГотовКЗакрытию'], true));
    }

    public function customerDetailsAreAvailable(): bool
    {
        return $this->availability_confirmed_at !== null
            && in_array($this->status, ['confirmed', 'processing', 'shipped', 'delivered', 'cancelled'], true);
    }

    public function isB2bInvoiceOrder(): bool
    {
        return in_array($this->payment_type, ['invoice', 'invoice_deferred'], true);
    }

    public function canGenerateB2bInvoice(): bool
    {
        $hasOnlyB2bItems = $this->relationLoaded('items')
            ? $this->items->isNotEmpty() && $this->items->every(fn (OrderItem $item): bool => $item->pricing_type === 'b2b')
            : $this->items()->exists() && ! $this->items()
                ->where(fn ($query) => $query->whereNull('pricing_type')->orWhere('pricing_type', '!=', 'b2b'))
                ->exists();

        return $this->isB2bInvoiceOrder()
            && $this->customerDetailsAreAvailable()
            && $this->status !== 'cancelled'
            && $this->hasConfirmedFulfillmentForAllItems()
            && $hasOnlyB2bItems;
    }

    public function availabilityConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'availability_confirmed_by');
    }

    public function markIrrelevant(string $reason, ?string $reasonType = null): bool
    {
        if (! $this->canBeClosedAsIrrelevant()) {
            return false;
        }

        $reason = trim($reason);
        if ($reasonType !== null) {
            $reasonLabel = self::CLOSURE_REASONS[$reasonType] ?? self::CLOSURE_REASONS['other'];
            $reason = $reason !== '' ? $reasonLabel.': '.$reason : $reasonLabel;
        }
        $timezone = config('app.display_timezone', 'Europe/Minsk');
        $note = '['.now()->timezone($timezone)->format('d.m.Y H:i').'] Неактуальная заявка: '.$reason;
        $adminComment = filled($this->admin_comment)
            ? rtrim($this->admin_comment)."\n\n".$note
            : $note;

        return $this->transitionTo('cancelled', $reason, [
            'admin_comment' => $adminComment,
            'archived_at' => now(),
            'archived_by' => Auth::id(),
            'archive_reason' => $reason,
        ]);
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->whereNotNull('archived_at');
    }

    public function isArchivedAsIrrelevant(): bool
    {
        return $this->archived_at !== null && filled($this->archive_reason);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function commercialDocument(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class);
    }

    public function dealByInbox(): HasOne
    {
        return $this->hasOne(DealByOrderInbox::class);
    }

    public function crmCounterparty(): BelongsTo
    {
        return $this->belongsTo(CrmCounterparty::class);
    }

    public function crmContact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class);
    }

    /**
     * Ответственный CRM-пользователь (admin / будущий manager).
     * assigned_to хранит Telegram @username как лог — не удалять.
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    public function procurementSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'procurement_sent_by');
    }

    public function procurementMailThreads(): HasMany
    {
        return $this->hasMany(CrmMailThread::class);
    }

    public function portalLinks(): HasMany
    {
        return $this->hasMany(OrderPortalLink::class);
    }

    public function portalEvents(): HasMany
    {
        return $this->hasMany(OrderPortalEvent::class)->latest('occurred_at');
    }

    public function webpayPaymentAttempts(): HasMany
    {
        return $this->hasMany(WebpayPaymentAttempt::class)->latest('id');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function partnerBranch(): BelongsTo
    {
        return $this->belongsTo(PartnerBranch::class);
    }

    public function customerReturns(): HasMany
    {
        return $this->hasMany(OrderReturn::class);
    }

    public function latestCustomerReturn(): HasOne
    {
        return $this->hasOne(OrderReturn::class)->latestOfMany();
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function legacyB2bOrder(): HasOne
    {
        return $this->hasOne(B2bOrder::class, 'legacy_order_id');
    }

    public function finshopApplication(): HasOne
    {
        return $this->hasOne(FinshopApplication::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    public function customerReviews(): HasMany
    {
        return $this->hasMany(Review::class, 'order_id')->latest('id');
    }

    public function managerComments(): HasMany
    {
        return $this->hasMany(OrderManagerComment::class)
            ->latest('created_at')
            ->latest('id');
    }

    public function fulfillmentHistory(): HasManyThrough
    {
        return $this->hasManyThrough(
            OrderItemFulfillmentHistory::class,
            OrderItem::class,
            'order_id',
            'order_item_id',
        )->latest('order_item_fulfillment_histories.created_at');
    }

    public function integrationIssues(): HasMany
    {
        return $this->hasMany(IntegrationIssue::class);
    }

    public function integrationDeliveries(): HasMany
    {
        return $this->hasMany(OrderIntegrationDelivery::class);
    }

    public function supplierOrderRequests(): HasMany
    {
        return $this->hasMany(SupplierOrderRequest::class);
    }

    public function economicSnapshots(): HasMany
    {
        return $this->hasMany(OrderEconomicSnapshot::class);
    }

    public function placedEconomicSnapshot(): HasOne
    {
        return $this->hasOne(OrderEconomicSnapshot::class)
            ->where('kind', OrderEconomicSnapshot::KIND_PLACED);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(OrderSettlement::class);
    }

    public function latestSettlement(): HasOne
    {
        return $this->hasOne(OrderSettlement::class)->ofMany('version', 'max');
    }

    public function scopeWithOperationalProblem(Builder $query, ?string $problem): Builder
    {
        $eligibleIntegrationOffer = fn (Builder $offers): Builder => $offers
            ->where('match_status', 'matched')
            ->where('price', '>', 0)
            ->whereHas('source', fn (Builder $source): Builder => $source->where('is_active', true));
        $eligibleLegacyOffer = fn (Builder $offers): Builder => $offers
            ->where('price_byn', '>', 0)
            ->whereHas('supplier', fn (Builder $supplier): Builder => $supplier->where('is_active', true));

        return match ($problem) {
            'missing_supplier' => $query->whereHas('items', fn (Builder $items): Builder => $items
                ->where(fn (Builder $problemItems): Builder => $problemItems
                    ->where(fn (Builder $snapshot): Builder => $snapshot
                        ->whereNotNull('supply_captured_at')
                        ->where('supply_status', 'unresolved'))
                    ->orWhere(fn (Builder $legacy): Builder => $legacy
                        ->whereNull('supply_captured_at')
                        ->whereNull('integration_product_id')
                        ->whereDoesntHave('product.integrationProducts', $eligibleIntegrationOffer)
                        ->whereDoesntHave('product.supplierProducts', $eligibleLegacyOffer)))),
            'missing_price' => $query->whereHas('items', fn (Builder $items): Builder => $items
                ->where(fn (Builder $problemItems): Builder => $problemItems
                    ->where(fn (Builder $snapshot): Builder => $snapshot
                        ->whereNotNull('supply_captured_at')
                        ->whereNull('supply_purchase_price'))
                    ->orWhere(fn (Builder $legacy): Builder => $legacy
                        ->whereNull('supply_captured_at')
                        ->where(fn (Builder $source): Builder => $source
                            ->whereHas('integrationProduct', fn (Builder $offer): Builder => $offer->where('price', '<=', 0))
                            ->orWhere(fn (Builder $recommendation): Builder => $recommendation
                                ->whereNull('integration_product_id')
                                ->whereDoesntHave('product.integrationProducts', $eligibleIntegrationOffer)
                                ->whereDoesntHave('product.supplierProducts', $eligibleLegacyOffer)))))),
            'no_stock' => $query->whereHas('items', fn (Builder $items): Builder => $items
                ->whereNotNull('supply_captured_at')
                ->where(fn (Builder $stock): Builder => $stock
                    ->whereNull('supply_is_available')
                    ->orWhere('supply_is_available', false))),
            'negative_margin' => $query->whereHas('items', fn (Builder $items): Builder => $items
                ->whereNotNull('supply_captured_at')
                ->whereNotNull('supply_purchase_price')
                ->whereColumn('supply_purchase_price', '>', 'price')),
            'low_margin' => $query->whereHas('items', function (Builder $items): Builder {
                $factor = 1 - min(100, max(0, (float) config('shop.order_management.minimum_margin_percent', 10))) / 100;

                return $items
                    ->whereNotNull('supply_captured_at')
                    ->whereNotNull('supply_purchase_price')
                    ->whereColumn('supply_purchase_price', '<=', 'price')
                    ->whereRaw('supply_purchase_price > price * ?', [$factor]);
            }),
            'mixed_suppliers' => $query->whereRaw(
                '(select count(distinct snapshot_items.supply_supplier_id) from order_items as snapshot_items where snapshot_items.order_id = orders.id and snapshot_items.supply_captured_at is not null and snapshot_items.supply_supplier_id is not null) > 1',
            ),
            'unassigned' => $query->operationallyActive()->withoutResponsible(),
            'sync_problem' => config('onec.order_queue_enabled', false)
                ? $query->whereHas(
                    'integrationIssues',
                    fn (Builder $issues): Builder => $issues->open()->orders(),
                )
                : $query->whereRaw('1 = 0'),
            'supplier_request_rejected' => $query->whereHas(
                'supplierOrderRequests',
                fn (Builder $requests): Builder => $requests->where('status', 'rejected'),
            ),
            'payment_failed' => $query->where('payment_status', 'failed'),
            'needs_attention' => $query
                ->operationallyActive()
                ->where(function (Builder $attention): void {
                    $ignored = ['needs_attention' => true, 'low_margin' => true, 'negative_margin' => true];
                    if (! config('onec.order_queue_enabled', false)) {
                        $ignored['sync_problem'] = true;
                    }

                    foreach (array_keys(array_diff_key(self::OPERATIONAL_PROBLEMS, $ignored)) as $problem) {
                        $attention->orWhere(fn (Builder $part): Builder => $part
                            ->when($problem === 'no_stock', fn (Builder $beforeDispatch): Builder => $beforeDispatch->where('orders.status', '!=', 'shipped'))
                            ->withOperationalProblem($problem));
                    }
                }),
            default => $query,
        };
    }

    public function scopeWithoutResponsible(Builder $query): Builder
    {
        return $query->whereNull('manager_id')
            ->whereRaw("NULLIF(TRIM(assigned_to), '') IS NULL");
    }

    /** @return array<string, mixed> */
    public function supplySummary(): array
    {
        return $this->supplySummaryCache ??= app(OrderItemSupplyContextResolver::class)->summarize($this);
    }

    /**
     * Read-only operational summary for the manager's order queue.
     * Financial values are current estimates until route snapshots are introduced.
     *
     * @return array<string, mixed>
     */
    public function managementSummary(): array
    {
        if ($this->managementSummaryCache !== null) {
            return $this->managementSummaryCache;
        }

        $supply = $this->supplySummary();
        $problems = collect();

        if ($supply['unresolved_count'] > 0) {
            $problems->push(['code' => 'missing_supplier', 'severity' => 'critical', 'label' => 'Не определён поставщик: '.$supply['unresolved_count']]);
        }
        if ($supply['missing_price_count'] > 0) {
            $problems->push(['code' => 'missing_price', 'severity' => 'critical', 'label' => 'Нет входной цены: '.$supply['missing_price_count']]);
        }
        if (($supply['unknown_availability_count'] ?? 0) > 0) {
            $problems->push(['code' => 'availability_unknown', 'severity' => 'warning', 'label' => 'Наличие требует уточнения: '.$supply['unknown_availability_count']]);
        }
        if ($supply['unavailable_count'] > 0) {
            $problems->push(['code' => 'no_stock', 'severity' => 'warning', 'label' => 'Нет подтверждённого остатка: '.$supply['unavailable_count']]);
        }

        $isActive = ! in_array($this->status, ['delivered', 'completed', 'cancelled'], true);
        if ($isActive && ! $this->manager_id && blank($this->assigned_to)) {
            $problems->push(['code' => 'unassigned', 'severity' => 'warning', 'label' => 'Не назначен менеджер']);
        }

        if (config('onec.order_queue_enabled', false)) {
            $syncState = $this->onecSyncState();
            if (in_array($syncState, ['conflict', 'unknown', 'no_response', 'delayed'], true)) {
                $problems->push([
                    'code' => 'sync_problem',
                    'severity' => $syncState === 'conflict' ? 'critical' : 'warning',
                    'label' => $this->onecSyncLabel(),
                ]);
            }
        }
        if ($this->payment_status === 'failed') {
            $problems->push(['code' => 'payment_failed', 'severity' => 'critical', 'label' => 'Ошибка оплаты']);
        }
        $rejectedSupplierRequests = $this->relationLoaded('supplierOrderRequests')
            ? $this->supplierOrderRequests->where('status', 'rejected')->count()
            : $this->supplierOrderRequests()->where('status', 'rejected')->count();
        if ($rejectedSupplierRequests > 0) {
            $problems->push([
                'severity' => 'critical',
                'code' => 'supplier_request_rejected',
                'label' => 'Поставщик отклонил заявок: '.$rejectedSupplierRequests,
            ]);
        }

        $severity = match (true) {
            $problems->contains('severity', 'critical') => 'critical',
            $problems->isNotEmpty() => 'warning',
            default => 'ok',
        };

        return $this->managementSummaryCache = $supply + [
            'problems' => $problems,
            'problem_count' => $problems->count(),
            'severity' => $severity,
            'attention_label' => match ($severity) {
                'critical' => 'Нужна реакция',
                'warning' => 'Проверить',
                default => 'Готов к работе',
            },
        ];
    }

    public function supplierRequestStatusSummary(): ?string
    {
        $requests = $this->relationLoaded('supplierOrderRequests')
            ? $this->supplierOrderRequests
            : $this->supplierOrderRequests()->get();

        if ($requests->isEmpty()) {
            return null;
        }

        return $requests
            ->groupBy('status')
            ->map(fn (Collection $group, string $status): string => (SupplierOrderRequest::STATUSES[$status] ?? $status).': '.$group->count())
            ->values()
            ->implode(' · ');
    }

    public function onecSyncState(): string
    {
        $issueType = $this->activeOnecSyncIssue()?->type;

        return match ($issueType) {
            'order_status_conflict' => 'conflict',
            'order_status_unknown' => 'unknown',
            'order_no_1c_response' => 'no_response',
            'order_not_exported' => 'delayed',
            default => match (true) {
                $this->currentIntegrationDeliveries()->contains(fn (OrderIntegrationDelivery $delivery): bool => blank($delivery->exported_at)) => 'waiting',
                $this->currentIntegrationDeliveries()->contains(fn (OrderIntegrationDelivery $delivery): bool => blank($delivery->status_received_at)) => 'sent',
                $this->currentIntegrationDeliveries()->isNotEmpty() => 'confirmed',
                filled($this->onec_status_received_at) => 'confirmed',
                filled($this->onec_exported_at) => 'sent',
                default => 'not_queued',
            },
        };
    }

    public function onecSyncLabel(): string
    {
        return self::ONEC_SYNC_STATES[$this->onecSyncState()] ?? 'Состояние неизвестно';
    }

    public function onecSyncDescription(): ?string
    {
        $issue = $this->activeOnecSyncIssue();
        if ($issue) {
            return collect([$issue->source?->partnerName(), $issue->message ?: $issue->title])
                ->filter()
                ->implode(' · ');
        }

        $deliveries = $this->currentIntegrationDeliveries();
        if ($deliveries->isNotEmpty()) {
            $received = $deliveries->whereNotNull('status_received_at')->count();

            return $received.' из '.$deliveries->count().' источников вернули статус';
        }

        if ($this->onec_status_received_at) {
            return collect([
                $this->onec_status,
                $this->onec_status_received_at->timezone('Europe/Minsk')->format('d.m.Y H:i'),
            ])->filter()->implode(' · ');
        }

        return $this->onec_exported_at?->timezone('Europe/Minsk')->format('d.m.Y H:i');
    }

    public function activeOnecSyncIssue(): ?IntegrationIssue
    {
        $issues = $this->relationLoaded('integrationIssues')
            ? $this->integrationIssues
            : $this->integrationIssues()->open()->orders()->get();

        $priorities = [
            'order_status_conflict' => 1,
            'order_status_unknown' => 2,
            'order_no_1c_response' => 3,
            'order_not_exported' => 4,
        ];

        return $issues
            ->where('status', 'open')
            ->filter(fn (IntegrationIssue $issue): bool => $this->integrationIssueIsCurrent($issue))
            ->sortBy(fn (IntegrationIssue $issue): int => $priorities[$issue->type] ?? 99)
            ->first();
    }

    private function integrationIssueIsCurrent(IntegrationIssue $issue): bool
    {
        if (in_array($issue->type, ['order_status_conflict', 'order_status_unknown'], true)) {
            return true;
        }

        if (! $issue->integration_source_id) {
            return match ($issue->type) {
                'order_no_1c_response' => filled($this->onec_exported_at) && blank($this->onec_status_received_at),
                'order_not_exported' => blank($this->onec_exported_at),
                default => false,
            };
        }

        $delivery = $this->currentIntegrationDeliveries()
            ->firstWhere('integration_source_id', $issue->integration_source_id);

        return match ($issue->type) {
            'order_no_1c_response' => $delivery
                ? filled($delivery->exported_at) && blank($delivery->status_received_at)
                : $issue->source?->code === 'onec'
                    && filled($this->onec_exported_at)
                    && blank($this->onec_status_received_at),
            'order_not_exported' => ! $delivery || blank($delivery->exported_at),
            default => false,
        };
    }

    /** @return Collection<int, OrderIntegrationDelivery> */
    private function currentIntegrationDeliveries(): Collection
    {
        if (! $this->relationLoaded('integrationDeliveries')) {
            $this->setRelation('integrationDeliveries', $this->integrationDeliveries()->get());
        }

        return $this->integrationDeliveries;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    // Генерация номера заказа
    public static function generateNumber(): string
    {
        $year = date('Y');
        $prefix = 'ORD-'.$year.'-';

        $last = self::where('number', 'like', $prefix.'%')
            ->lockForUpdate()
            ->max(DB::raw('CAST(SUBSTRING(number, '.(strlen($prefix) + 1).') AS UNSIGNED)'));

        $next = (int) $last + 1;

        return $prefix.str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }
}
