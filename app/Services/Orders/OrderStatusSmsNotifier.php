<?php

namespace App\Services\Orders;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\OrderStatusSms;
use App\Services\SmsByClient;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class OrderStatusSmsNotifier
{
    public const CANCELLATION_REASON_EVENT = 'cancellation-reason';

    private const REVIEW_EVENT = 'customer-review';

    public function __construct(private readonly SmsByClient $sms) {}

    public function confirmationMessage(Order $order): string
    {
        $message = 'KOTLOV: Заказ '.$order->number.($order->availabilityConfirmedForAllItems() ? ' — наличие подтверждено.' : ' принят.');
        if ($order->delivery_type === 'pickup') {
            return $message.' О готовности к самовывозу сообщим дополнительно.';
        }
        if ($order->planned_delivery_date && ! $order->planned_delivery_date->lt(today())) {
            return $message.' Ориентировочная отправка — '.$order->planned_delivery_date->format('d.m').'. Детали уточнит менеджер.';
        }

        return $message.' Дату отправки и детали уточнит менеджер.';
    }

    public function record(Order $order, string $status, string $eventKey, ?string $cancellationReasonCode = null): void
    {
        if ($order->is_internal || ! $this->sms->configuredForSms() || ! app(DealByStatusSmsPolicy::class)->allows($order, $status, $eventKey)) {
            return;
        }

        $text = match ($status) {
            'new' => 'принят.',
            'checking' => 'проверяем наличие.',
            'confirmed', 'processing' => '',
            'waiting_payment' => 'ожидает оплаты.',
            'paid' => 'оплачен.',
            'shipped' => $order->isOneCOrderShipped() ? 'отгружен.' : ($order->delivery_type === 'pickup' ? 'готов к самовывозу.' : 'передан в доставку.'),
            'delivered' => 'доставлен.',
            'completed' => 'завершён.',
            'cancelled' => $this->cancellationTemplate($cancellationReasonCode),
            default => null,
        };
        if ($text === null) {
            return;
        }

        $message = $status === 'cancelled'
            ? $this->cancellationMessage($order, $cancellationReasonCode)
            : 'KOTLOV: '.$order->number.' '.$text;
        if (in_array($status, ['confirmed', 'processing'], true)) {
            $message = $this->confirmationMessage($order);
            // Acceptance remains relevant while the manager transfers the order into execution.
            if ($status === 'processing' && $order->statusSms()->where('order_status', 'confirmed')
                ->where('message', $message)->whereIn('state', ['pending', 'accepted', 'delivered', 'unconfirmed'])->exists()) {
                return;
            }
        }
        if ($status === 'shipped' && $order->delivery_type === 'pickup') {
            $message = 'KOTLOV: '.$order->pickupReadyMessage();
        }
        if ($status === 'shipped' && $order->delivery_type === 'evropochta'
            && preg_match('/^BY\d{12}$/D', (string) $order->evropochta_tracking_number)) {
            $message .= ' Трек '.$order->evropochta_tracking_number.'.';
        }

        DB::table('order_status_sms')->insertOrIgnore([
            'order_id' => $order->getKey(),
            'event_key' => $eventKey,
            'order_status' => $status,
            'message' => $message,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($status === 'delivered'
            && ! in_array($order->getRawOriginal('status'), ['delivered', 'completed', 'cancelled'], true)
            && $order->canAutoRequestCustomerReview()) {
            DB::table('order_status_sms')->insertOrIgnore([
                'order_id' => $order->getKey(),
                'event_key' => self::REVIEW_EVENT,
                'order_status' => 'customer_review',
                'message' => 'KOTLOV: Оставьте отзыв',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function cancellationMessage(Order $order, ?string $reasonCode = null): string
    {
        return 'KOTLOV: Заказ '.$order->number.' '.$this->cancellationTemplate($reasonCode);
    }

    public function canClarifyCancellation(Order $order): bool
    {
        return $order->status === 'cancelled' && ! $order->is_internal
            && $this->sms->configuredForSms()
            && app(DealByStatusSmsPolicy::class)->allows($order, 'cancelled', self::CANCELLATION_REASON_EVENT)
            && ! $order->statusSms()->where('event_key', self::CANCELLATION_REASON_EVENT)->exists()
            && $order->statusSms()->where('order_status', 'cancelled')
                ->whereIn('state', ['accepted', 'delivered', 'unconfirmed'])
                ->whereIn('message', [$this->cancellationMessage($order), 'KOTLOV: '.$order->number.' отменён.'])->exists();
    }

    /** Explicit manager action only. Never called by import, scheduler or a status change. */
    public function queueCancellationReason(Order $order, string $reasonCode): bool
    {
        abort_unless(auth()->user() && app(OrderManagerAccess::class)->allows(auth()->user(), $order) && OrderResource::canEdit($order), 403);
        if (! array_key_exists($reasonCode, Order::CLOSURE_REASONS)) {
            throw ValidationException::withMessages(['reason_type' => 'Выберите причину отмены из списка.']);
        }

        return DB::transaction(function () use ($order, $reasonCode): bool {
            $current = Order::query()->lockForUpdate()->findOrFail($order->id);
            app(OrderManagerAccess::class)->assertCanManage($current, auth()->user());
            if ($current->statusSms()->where('event_key', self::CANCELLATION_REASON_EVENT)->exists()) {
                return false;
            }
            if (! $this->canClarifyCancellation($current)) {
                throw ValidationException::withMessages(['reason_type' => 'Уточнение недоступно: заказ должен быть отменён, общее СМС уже отправлено, а отправка уведомлений разрешена.']);
            }
            $this->record($current, 'cancelled', self::CANCELLATION_REASON_EVENT, $reasonCode);

            return $current->statusSms()->where('event_key', self::CANCELLATION_REASON_EVENT)->exists();
        });
    }

    private function cancellationTemplate(?string $reasonCode): string
    {
        return match ($reasonCode) {
            'out_of_stock' => 'отменён: товара нет в наличии.',
            default => 'отменён.',
        };
    }

    /** Provider read only: never queues or resends a message. */
    public function checkDelivery(Order $order): string
    {
        abort_unless(OrderResource::canEdit($order), 403);
        $message = $order->statusSms()->whereNotNull('sms_id')->where('order_status', '!=', 'customer_review')
            ->whereIn('state', ['accepted', 'delivered'])->latest('id')->first();
        if (! $message) {
            throw new RuntimeException('Нет отправленного СМС о статусе.');
        }
        if ($message->state === 'delivered') {
            return 'Доставлено';
        }
        $status = $this->sms->deliveryStatus($message->sms_id);
        if ($status === 'Доставлено') {
            $message->forceFill(['state' => 'delivered'])->save();
        }

        return $status;
    }

    public function sendPending(): int
    {
        if (! $this->sms->configuredForSms()) {
            return 0;
        }

        $sent = 0;
        $messages = OrderStatusSms::query()->where('state', 'pending')
            ->with('order:id,number,is_internal,customer_phone,status,payment_status')->orderBy('id')->limit(30)->get();
        foreach ($messages as $message) {
            if ($message->order && ! app(DealByStatusSmsPolicy::class)->allows(
                $message->order, $message->order_status, $message->event_key, $message->created_at,
            )) {
                OrderStatusSms::whereKey($message->id)->where('state', 'pending')->update(['state' => 'skipped']);

                continue;
            }
            $sent += (int) ($message->event_key === self::REVIEW_EVENT
                ? app(OrderReviewSms::class)->sendAutomatically($message)
                : $this->send($message));
        }

        return $sent;
    }

    private function send(OrderStatusSms $message): bool
    {
        $stage = $message->order_status;
        $acceptanceStillCurrent = $stage === 'confirmed' && $message->order?->status === 'processing'
            && str_starts_with($message->message, 'KOTLOV: Заказ ')
            && ! $message->order->statusSms()->where('order_status', 'processing')->where('id', '>', $message->id)
                ->whereIn('state', ['pending', 'accepted', 'delivered', 'unconfirmed'])->exists();
        if (array_key_exists($stage, Order::STATUSES) && $stage !== $message->order?->status
            && ! $acceptanceStillCurrent
            && ! ($stage === 'new' && in_array($message->order?->status, ['new', 'checking', 'confirmed', 'processing'], true))) {
            OrderStatusSms::whereKey($message->id)->where('state', 'pending')->update(['state' => 'outdated']);

            return false;
        }
        $phone = $this->recipientPhone($message->order?->customer_phone);
        $row = OrderStatusSms::query()->whereKey($message->id);
        $claimed = (clone $row)->where('state', 'pending')
            ->update(['state' => $phone === null ? 'no_phone' : 'unconfirmed']);
        if ($claimed !== 1 || $phone === null) {
            return false;
        }

        try {
            $id = $this->sms->sendSms($phone, (string) config('services.sms_by.alphaname_id'), $message->message);
        } catch (RuntimeException) {
            // A timeout may mean the provider accepted the message. Keep the result for manual verification.
            return false;
        }

        $row->update(['state' => 'accepted', 'sms_id' => $id, 'sent_at' => now()]);

        return true;
    }

    private function recipientPhone(?string $value): ?string
    {
        $value = trim((string) $value);
        if (! preg_match('/^\+?[0-9 ().-]+$/D', $value)) {
            return null;
        }

        $local = PhoneNumber::format($value);
        if ($local !== null) {
            return PhoneNumber::normalize($local);
        }

        $international = str_replace([' ', '(', ')', '.', '-'], '', $value);

        return preg_match('/^\+[1-9]\d{7,14}$/D', $international) ? substr($international, 1) : null;
    }
}
