<?php

namespace App\Services\Shipping;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class EvropochtaShipmentManagement
{
    public const RECIPIENT_PHONE_CHANGE_COMMENT = 'Европочта подтвердила новый телефон получателя.';

    public const RECIPIENT_CHANGE_COMMENT = 'Европочта подтвердила исправление ФИО получателя.';

    private const NAME_FIELDS = ['surname', 'name', 'patronymic_name'];

    public function __construct(private readonly Evropochta $carrier) {}

    private function order(Order $order, User $actor, bool $edit): Order
    {
        $actor = $actor->fresh();
        abort_unless($actor?->is_active && $actor->isManager(), 403);
        $current = OrderResource::getEloquentQuery()->findOrFail($order->id);
        abort_unless($edit ? OrderResource::canEdit($current) : OrderResource::canView($current), 403);
        if ($current->delivery_type !== 'evropochta' || blank($current->evropochta_tracking_number)) {
            throw new EvropochtaShipmentException('У заказа нет отправления Европочты.');
        }
        if ($edit && ($current->archived_at || in_array($current->status, ['cancelled', 'delivered', 'completed'], true))) {
            throw new EvropochtaShipmentException('Закрытое отправление недоступно для изменения.');
        }
        return $current;
    }

    private function key(Order $order): string
    {
        return 'evropochta.order-status.v2.'.$order->evropochta_tracking_number;
    }

    private function remember(Order $order, array $status): void
    {
        $key = $this->key($order);
        Cache::put($key.':latest', $status, now()->addDays(30));
        Cache::put($key.':refreshing', true, now()->addMinutes(3));
        Cache::forget($key.':unavailable');
        app(CarrierOrderProgress::class)->euro($order, $status, now(), $order->evropochta_tracking_number);
    }

    public function refresh(Order $order, User $actor): string
    {
        $order = $this->order($order, $actor, false);
        $key = $this->key($order);
        $result = Cache::lock($key.':request', 45)->get(function () use ($order, $key): string {
            if (! Cache::add($key.':refreshing', true, now()->addMinutes(3))) {
                return 'Статус уже проверялся недавно. Повторная проверка доступна через 3 минуты.';
            }
            $number = $order->evropochta_tracking_number;
            $observedAt = now();
            try {
                $status = $this->carrier->shipmentStatus($number);
            } catch (EvropochtaShipmentException $exception) {
                app(CarrierOrderProgress::class)->euroCheckFailed($order, $number, $observedAt);

                throw $exception;
            }
            $this->remember($order, $status);
            return $status['status'];
        });
        return $result ?: 'Запрос к Европочте уже выполняется.';
    }

    public function changePayment(Order $order, User $actor, string $review): void
    {
        $this->mutate($order, $actor, function (Order $locked) use ($actor, $review): void {
            if (! hash_equals(EvropochtaPayment::signature($locked), $review)) {
                throw new EvropochtaShipmentException('Расчёт изменился. Откройте окно и проверьте итог заново.');
            }
            if ($reason = EvropochtaPayment::blocker($locked)) throw new EvropochtaShipmentException($reason);
            $amount = EvropochtaPayment::collect($locked);
            $this->carrier->updatePayment($locked->evropochta_tracking_number, $amount);
            $quote = $locked->evropochta_quote ?? [];
            $quote['shipment'] = array_replace($quote['shipment'] ?? [], [
                'number' => $locked->evropochta_tracking_number, 'payment_amount' => $amount,
                'shipment_payer' => EvropochtaPayment::SENDER, 'cash_on_delivery_payer' => EvropochtaPayment::SENDER,
                'source' => 'api_update', 'recorded_at' => now()->toIso8601String(), 'status' => 'Заявка создана',
            ]);
            $locked->evropochta_quote = $quote;
            if ($locked->payment_status === 'pending') $locked->payment_type = EvropochtaCheckout::COD_PAYMENT;
            $locked->save();
            $locked->statusHistory()->create(['user_id' => $actor->id, 'status_from' => $locked->status,
                'status_to' => $locked->status, 'comment' => 'Европочта подтвердила изменение через API: к получению '
                    .number_format($amount, 2, ',', ' ').' BYN. Доставка и комиссия — за счёт магазина.']);
        });
    }

    public function cancel(Order $order, User $actor): void
    {
        $this->mutate($order, $actor, function (Order $locked) use ($actor): void {
            $status = $this->carrier->cancelShipment($locked->evropochta_tracking_number);
            $this->remember($locked, $status);
            $locked->statusHistory()->create(['user_id' => $actor->id, 'status_from' => $locked->status,
                'status_to' => $locked->status, 'comment' => 'Европочта подтвердила отмену отправления через API. Сам заказ не отменён.']);
        });
    }

    public function recipientReview(Order $order, User $actor): array
    {
        $order = $this->order($order, $actor, true);
        $recipient = $this->carrier->recipientForCorrection($order->evropochta_tracking_number);

        return $recipient + ['recipient_review' => $this->recipientSignature($order, $recipient)];
    }

    public function changeRecipientName(Order $order, User $actor, array $data): void
    {
        $fields = [];
        foreach (self::NAME_FIELDS as $field) {
            $value = trim((string) ($data['receiver_'.$field] ?? ''));
            if (($field !== 'patronymic_name' && mb_strlen($value) < 2) || mb_strlen($value) > 100) {
                throw new EvropochtaShipmentException('Имя и фамилия должны содержать от 2 до 100 символов.');
            }
            $fields[$field] = $value;
        }

        if (filled($data['receiver_phone_number'] ?? null)) {
            $fields['phone_number'] = EvropochtaRecipient::validate($data)['receiver_phone_number'];
        }

        $this->mutate($order, $actor, function (Order $locked) use ($actor, $fields, $data): void {
            $number = $locked->evropochta_tracking_number;
            $recipient = $this->carrier->recipientForCorrection($number);
            if (! hash_equals($this->recipientSignature($locked, $recipient), (string) ($data['recipient_review'] ?? ''))) {
                throw new EvropochtaShipmentException('Данные отправления изменились. Откройте форму заново.');
            }
            $changes = array_filter($fields, fn (string $value, string $field): bool => ($field === 'phone_number' ? preg_replace('/\D/', '', $recipient['receiver_phone_number'] ?? '') : $recipient['receiver_'.$field]) !== $value, ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }

            $this->carrier->updateRecipientName($number, $changes);
            if (isset($changes['phone_number'])) {
                $confirmed = $this->carrier->recipientForCorrection($number);
                if (preg_replace('/\D/', '', $confirmed['receiver_phone_number'] ?? '') !== $changes['phone_number']) {
                    throw new EvropochtaShipmentException('Европочта не подтвердила новый телефон. Обновите данные получателя перед повторной попыткой.');
                }
            }

            foreach ($changes as $field => $value) {
                $recipient['receiver_'.$field] = $value;
            }
            $quote = $locked->evropochta_quote ?? [];
            $quote['recipient'] = array_replace($quote['recipient'] ?? [], $recipient);
            $quote['recipient_edit_tracking_number'] = $number;
            $locked->evropochta_quote = $quote;
            $locked->save();
            $locked->statusHistory()->create([
                'user_id' => $actor->id, 'status_from' => $locked->status, 'status_to' => $locked->status,
                'comment' => isset($changes['phone_number'])
                    ? self::RECIPIENT_PHONE_CHANGE_COMMENT
                    : self::RECIPIENT_CHANGE_COMMENT,
            ]);
        }, onlyCreated: false);
    }

    private function recipientSignature(Order $order, array $recipient): string
    {
        $names = array_map(fn (string $field): string => $recipient['receiver_'.$field], self::NAME_FIELDS);

        return hash_hmac('sha256', json_encode([$order->id, $order->evropochta_tracking_number, ...$names, $recipient['receiver_phone_number'] ?? null], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function mutate(Order $order, User $actor, callable $action, bool $onlyCreated = true): void
    {
        $order = $this->order($order, $actor, true);
        $result = Cache::lock($this->key($order).':request', 45)->get(function () use ($order, $actor, $action, $onlyCreated): bool {
            DB::transaction(function () use ($order, $actor, $action, $onlyCreated): void {
                $locked = Order::lockForUpdate()->findOrFail($order->id);
                if ($locked->evropochta_tracking_number !== $order->evropochta_tracking_number) {
                    throw new EvropochtaShipmentException('Трек изменился. Откройте отправление заново.');
                }
                $locked = $this->order($locked, $actor, true);
                if ($onlyCreated && $this->carrier->shipmentStatus($locked->evropochta_tracking_number)['code'] !== Evropochta::STATUS_CREATED) {
                    throw new EvropochtaShipmentException('Европочта уже приняла посылку или отменила заявку. Изменение и отмена здесь недоступны.');
                }
                $action($locked);
            });
            return true;
        });
        if (! $result) throw new EvropochtaShipmentException('Другой запрос к Европочте уже выполняется. Повторите позже.');
    }
}
