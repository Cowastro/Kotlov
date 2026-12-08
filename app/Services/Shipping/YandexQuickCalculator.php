<?php

namespace App\Services\Shipping;

use App\Models\Order;
use App\Models\User;
use App\Models\YandexShipment;
use App\Services\Orders\OrderManagerAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class YandexQuickCalculator
{
    public function calculate(array $input, User $actor): array
    {
        $this->authorize($actor);
        $request = app(YandexShipmentPayload::class)->calculatorRequest($input);
        if (! RateLimiter::attempt('yandex-quick-calculate:'.$actor->id, 1, fn () => true, 3)) {
            throw ValidationException::withMessages(['calculator' => 'Подождите несколько секунд перед повторным расчётом.']);
        }
        $result = app(YandexDeliveryClient::class)->quote($request['body']);
        if (! preg_match('/^[0-9]{1,9}(\.[0-9]{1,6})?$/D', (string) ($result['price'] ?? '')) || data_get($result, 'currency_rules.code') !== 'BYN') {
            throw new YandexDeliveryException('invalid_response');
        }

        return ['input' => $request['input'], 'price' => number_format((float) $result['price'], 2, '.', ''), 'currency' => 'BYN', 'quoted_at' => now()->toIso8601String()];
    }

    /** Saves an order calculation only; never creates or accepts a provider claim. */
    public function prepare(Order $order, array $quote, array $contact, User $actor): YandexShipment
    {
        $this->authorize($actor);
        app(OrderManagerAccess::class)->assertCanManage($order, $actor);
        $contact = array_intersect_key($contact, array_flip(['recipient_name', 'recipient_phone', 'porch', 'floor', 'flat', 'comment']));
        if (! isset($quote['quoted_at'], $quote['input']) || Carbon::parse($quote['quoted_at'])->lt(now()->subMinutes(10))) {
            throw ValidationException::withMessages(['calculator' => 'Расчёт устарел. Рассчитайте стоимость заново.']);
        }
        $input = app(YandexShipmentPayload::class)->calculatorRequest($quote['input'])['input'];
        $defaults = app(YandexShipmentPayload::class)->defaults($order);
        $count = max(1, array_sum(array_column($input['packages'], 'quantity')));
        $cost = max(0, (float) $order->subtotal - (float) $order->discount) / $count;
        $input['packages'] = array_map(fn ($p) => $p + ['title' => 'Заказ '.$order->number, 'cost_value' => round($cost, 2)], $input['packages']);
        $input['sender_name'] = (YandexDeliverySettings::PICKUP_POINTS[$input['pickup_point']]['name']).' KOTLOV';

        // Refresh the estimate with current order/contact data before showing the claim confirmation.
        return app(YandexShipmentWorkflow::class)->quote($order, array_replace($defaults, $input, $contact), $actor);
    }

    private function authorize(User $actor): void
    {
        $actor = $actor->fresh();
        abort_unless($actor?->is_active && $actor->isManager(), 403);
    }
}
