<?php

namespace App\Services\Shipping;

use App\Models\Order;
use App\Models\User;
use App\Models\VamExpressShipment;
use App\Models\YandexShipment;
use App\Services\Orders\OrderManagerAccess;
use App\Support\Shipping\VamExpressStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class YandexShipmentWorkflow
{
    public function __construct(private YandexDeliveryClient $client, private YandexShipmentPayload $payloads) {}

    public function quote(Order $order, array $input, User $actor): YandexShipment
    {
        return $this->locked($order->id, function () use ($order, $input, $actor) {
            $this->authorize($order, $actor, false, true);
            $body = $this->payloads->build($order->fresh(), $input);
            $shipment = DB::transaction(function () use ($order, $actor, $body) {
                $order = Order::lockForUpdate()->findOrFail($order->id);
                $this->authorize($order, $actor, false, true);
                $row = YandexShipment::where('active_order_id', $order->id)->lockForUpdate()->first();
                if ($row && ! $row->editable()) {
                    $this->fail('У заказа уже есть заявка Яндекс Доставки. Откройте её и уточните результат вместо повторного оформления.');
                }
                $row ??= new YandexShipment(['order_id' => $order->id, 'active_order_id' => $order->id]);
                $row->fill(['status' => 'draft', 'request_id' => (string) Str::uuid(), 'payload' => $body, 'order_fingerprint' => $this->payloads->fingerprint($order),
                    'quote_price' => null, 'price' => null, 'currency' => null, 'quoted_at' => null, 'error_code' => null, 'created_by' => $actor->id])->save();

                return $row;
            });
            $quote = $this->client->quote($this->payloads->quoteBody($body));
            $amount = $this->money($quote['price'] ?? null);
            if ($amount === null || data_get($quote, 'currency_rules.code') !== 'BYN') {
                throw new YandexDeliveryException('invalid_response');
            }
            $shipment->update(['status' => 'quoted', 'quote_price' => $amount, 'currency' => 'BYN', 'quoted_at' => now(), 'error_code' => null]);

            return $shipment->fresh();
        });
    }

    public function create(YandexShipment $shipment, User $actor, bool $goodsReady = false): YandexShipment
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor, $goodsReady) {
            $shipment->refresh();
            $retry = in_array($shipment->status, ['creating', 'create_uncertain'], true);
            $this->authorize($shipment->order, $actor, ! $retry);
            if (! $goodsReady) {
                $this->fail('Подтвердите готовность товара или получение результата прежнего запроса.');
            }
            if ($shipment->claim_id) {
                return $shipment;
            }
            if (! in_array($shipment->status, ['quoted', 'creating', 'create_uncertain'], true)) {
                $this->fail('Сначала рассчитайте стоимость доставки.');
            }
            if (! $retry && (! $shipment->quoted_at || $shipment->quoted_at->lt(now()->subMinutes(10)))) {
                $this->fail('Предварительный расчёт устарел. Рассчитайте стоимость ещё раз.');
            }
            if (! $retry) {
                $this->unchanged($shipment);
            }
            $shipment->update(['status' => 'creating', 'operation' => 'create', 'operation_started_at' => now(), 'error_code' => null]);
            try {
                // The durable request_id and body are reused after a timeout, including after process death.
                $data = $this->client->create($shipment->payload, $shipment->request_id);
                if (! is_string($data['id'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{32,64}$/D', $data['id'])) {
                    throw new YandexDeliveryException('invalid_response', true);
                }
                $shipment->update(['claim_id' => $data['id']]);

                return $this->apply($shipment, $data);
            } catch (YandexDeliveryException $error) {
                $shipment->update(['status' => $error->uncertain ? 'create_uncertain' : 'create_rejected', 'operation' => null, 'error_code' => $error->providerCode]);
                throw $error;
            }
        });
    }

    public function amend(YandexShipment $shipment, array $input, User $actor): YandexShipment
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $input, $actor) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor, true);
            if (! $shipment->claim_id) {
                $this->fail('Заявка ещё не создана.');
            }
            $shipment = $this->read($shipment, true);
            if (! $shipment->amendable() || $shipment->version === null) {
                $this->fail('Изменения через эту форму доступны только до вызова курьера.');
            }
            $body = $this->payloads->build($shipment->order->fresh(), $input);
            $fingerprint = $this->payloads->fingerprint($shipment->order->fresh());
            $version = $shipment->version;
            $shipment->update(['pending_payload' => $body, 'operation' => 'edit', 'operation_started_at' => now()]);
            try {
                $data = $this->client->edit($shipment->claim_id, $version, $body);
                if (($data['id'] ?? null) !== $shipment->claim_id || ! is_int($data['version'] ?? null) || $data['version'] <= $version || ! is_string($data['status'] ?? null)) {
                    throw new YandexDeliveryException('invalid_response', true);
                }

                return DB::transaction(function () use ($shipment, $body, $fingerprint, $data) {
                    $shipment->update(['payload' => $body, 'pending_payload' => null, 'order_fingerprint' => $fingerprint, 'quote_price' => null, 'price' => null, 'offer_expires_at' => null, 'operation' => null, 'error_code' => null]);

                    return $this->apply($shipment, $data);
                });
            } catch (YandexDeliveryException $error) {
                $shipment->update(['pending_payload' => $error->uncertain ? $body : null, 'operation' => $error->uncertain ? 'edit' : null, 'error_code' => $error->uncertain ? 'edit_unknown' : $error->providerCode, 'next_check_at' => now()->addMinute()]);
                throw $error;
            }
        });
    }

    public function refresh(YandexShipment $shipment, ?User $actor = null, bool $force = false): YandexShipment
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor, $force) {
            $shipment->refresh();
            if ($actor) {
                $this->authorize($shipment->order, $actor);
            }
            if (! $shipment->claim_id) {
                return $shipment;
            }
            if (! $force && $shipment->last_checked_at?->gt(now()->subSeconds(15))) {
                return $shipment;
            }

            return $this->read($shipment);
        });
    }

    public function accept(YandexShipment $shipment, User $actor, int $expectedVersion, string $expectedPrice): YandexShipment
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor, $expectedVersion, $expectedPrice) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor, true);
            if (! $shipment->claim_id) {
                $this->fail('Сначала создайте заявку без вызова курьера.');
            }
            $shipment = $this->read($shipment, true);
            if ($shipment->accepted_at || ! in_array($shipment->status, ['new', 'estimating', 'estimating_failed', 'ready_for_approval'], true)) {
                return $shipment;
            }
            if ($shipment->status !== 'ready_for_approval' || $shipment->version === null || ! $shipment->offer_expires_at?->isFuture()) {
                $this->fail('Предложение ещё не готово или уже истекло. Обновите статус заявки.');
            }
            if ($shipment->version !== $expectedVersion || $shipment->price === null || $this->money($expectedPrice) !== $shipment->price || $shipment->currency !== 'BYN') {
                $this->fail('Стоимость или версия заявки изменилась. Проверьте новое предложение и подтвердите вызов заново.');
            }
            if ($shipment->details['not_fit_in_car'] ?? false) {
                $this->fail('Яндекс сообщил, что груз не помещается в выбранный автомобиль. Измените тариф или кузов и дождитесь новой оценки.');
            }
            if ($shipment->pending_payload) {
                $this->fail('Результат редактирования ещё не подтверждён. Откройте изменения и получите результат до вызова курьера.');
            }
            $this->unchanged($shipment);
            $this->authorize($shipment->order->fresh(), $actor, true);
            $shipment->update(['operation' => 'accept', 'operation_started_at' => now(), 'accepted_by' => $actor->id]);
            try {
                return $this->apply($shipment, $this->client->accept($shipment->claim_id, $shipment->version));
            } catch (YandexDeliveryException $error) {
                $shipment->update(['operation' => $error->uncertain ? 'accept' : null, 'error_code' => $error->providerCode, 'next_check_at' => now()->addMinute()]);
                throw $error;
            }
        });
    }

    public function cancellation(YandexShipment $shipment, User $actor): array
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor);
            if (! $shipment->claim_id || $shipment->terminal()) {
                $this->fail('Активная заявка для отмены не найдена.');
            }
            $shipment = $this->read($shipment, true);
            if (in_array($shipment->status, ['pickuped', 'delivery_arrived', 'ready_for_delivery_confirmation', 'returning', 'return_arrived', 'ready_for_return_confirmation'], true)) {
                $preview = ['state' => 'unavailable', 'price' => null, 'version' => $shipment->version];
                $shipment->update(['details' => array_merge($shipment->details ?? [], ['cancel_preview' => $preview])]);

                return $preview;
            }
            $data = $this->client->cancelInfo($shipment->claim_id);
            if (! in_array($data['cancel_state'] ?? null, ['free', 'paid', 'unavailable'], true)) {
                throw new YandexDeliveryException('invalid_response');
            }
            $price = $data['cancel_state'] === 'free' ? '0.00' : $this->money($data['price_with_vat'] ?? $data['price'] ?? null);
            if ($data['cancel_state'] === 'paid' && ($price === null || ($data['currency'] ?? null) !== 'BYN')) {
                throw new YandexDeliveryException('invalid_response');
            }
            $preview = ['state' => $data['cancel_state'], 'price' => $price, 'version' => $shipment->version];
            $shipment->update(['details' => array_merge($shipment->details ?? [], ['cancel_preview' => $preview])]);

            return $preview;
        });
    }

    public function cancel(YandexShipment $shipment, User $actor, string $expectedState, string $expectedPrice): YandexShipment
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor, $expectedState, $expectedPrice) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor);
            if (! $shipment->claim_id) {
                $this->fail('Заявка не создана.');
            }
            $shipment = $this->read($shipment, true);
            if ($shipment->terminal()) {
                return $shipment;
            }
            if (in_array($shipment->status, ['pickuped', 'delivery_arrived', 'ready_for_delivery_confirmation', 'returning', 'return_arrived', 'ready_for_return_confirmation'], true)) {
                $this->fail('После передачи товара курьеру отмена согласуется через поддержку Яндекса.');
            }
            $info = $this->client->cancelInfo($shipment->claim_id);
            $state = $info['cancel_state'] ?? null;
            $price = $state === 'free' ? '0.00' : $this->money($info['price_with_vat'] ?? $info['price'] ?? null);
            if (! in_array($state, ['free', 'paid'], true) || $state !== $expectedState || $price === null || $this->money($expectedPrice) !== $price || $state === 'paid' && ($info['currency'] ?? null) !== 'BYN') {
                $this->fail('Условия отмены изменились или отмена недоступна. Получите условия заново.');
            }
            if ($shipment->version === null) {
                $this->fail('Обновите версию заявки.');
            }
            $shipment->update(['operation' => 'cancel', 'operation_started_at' => now(), 'cancelled_by' => $actor->id]);
            try {
                return $this->apply($shipment, $this->client->cancel($shipment->claim_id, $shipment->version, $state));
            } catch (YandexDeliveryException $error) {
                $shipment->update(['operation' => $error->uncertain ? 'cancel' : null, 'error_code' => $error->providerCode, 'next_check_at' => now()->addMinute()]);
                throw $error;
            }
        });
    }

    public function closeDraft(YandexShipment $shipment, User $actor): void
    {
        $this->locked($shipment->order_id, function () use ($shipment, $actor) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor);
            if (! $shipment->editable()) {
                $this->fail('Уточните состояние созданной заявки у Яндекса. Закрыть её как локальный расчёт нельзя.');
            }
            $shipment->update(['active_order_id' => null, 'status' => 'closed']);
        });
    }

    public function tracking(YandexShipment $shipment, User $actor): ?string
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor);
            if (! $shipment->claim_id) {
                $this->fail('Заявка ещё не создана.');
            }
            $result = $this->client->tracking($shipment->claim_id);
            $link = collect($result['route_points'] ?? [])->firstWhere('type', 'destination')['sharing_link'] ?? null;
            if (! $this->safeLink($link)) {
                throw new YandexDeliveryException('invalid_response');
            }
            $shipment->update(['tracking_url' => $link]);

            return $link;
        });
    }

    public function confirmation(YandexShipment $shipment, User $actor): array
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor);
            $shipment = $this->read($shipment, true);
            if (! in_array($shipment->status, ['ready_for_pickup_confirmation', 'ready_for_return_confirmation'], true)) {
                $this->fail('Код доступен после прибытия курьера для передачи или возврата товара.');
            }
            $result = $this->client->confirmation($shipment->claim_id);
            if (! is_string($result['code'] ?? null) || ! preg_match('/^[0-9]{2,12}$/D', $result['code'])) {
                throw new YandexDeliveryException('invalid_response');
            }

            return ['code' => $result['code'], 'attempts' => (int) ($result['attempts'] ?? 0)];
        });
    }

    public function driver(YandexShipment $shipment, User $actor): array
    {
        return $this->locked($shipment->order_id, function () use ($shipment, $actor) {
            $shipment->refresh();
            $this->authorize($shipment->order, $actor);
            $shipment = $this->read($shipment, true);
            $point = collect($shipment->details['points'] ?? [])->firstWhere('type', 'source');
            if (! isset($point['id']) || $shipment->terminal()) {
                $this->fail('Контакт курьера пока недоступен.');
            }
            $result = $this->client->driver($shipment->claim_id, (int) $point['id']);
            if (! is_string($result['phone'] ?? null) || ! preg_match('/^[+0-9 ()-]{5,30}$/D', $result['phone'])) {
                throw new YandexDeliveryException('invalid_response');
            }

            return ['phone' => $result['phone'], 'ext' => preg_replace('/[^0-9]/', '', (string) ($result['ext'] ?? '')), 'ttl_seconds' => (int) ($result['ttl_seconds'] ?? 0)];
        });
    }

    private function read(YandexShipment $shipment, bool $strict = false): YandexShipment
    {
        if (! $shipment->claim_id) {
            $this->fail('Заявка ещё не создана.');
        }
        try {
            return $this->apply($shipment, $this->client->info($shipment->claim_id), $strict);
        } catch (YandexDeliveryException $error) {
            $shipment->update(['error_code' => $error->providerCode, 'next_check_at' => now()->addMinutes(5)]);
            throw $error;
        }
    }

    private function apply(YandexShipment $shipment, array $data, bool $strict = false): YandexShipment
    {
        if (isset($data['id']) && $data['id'] !== $shipment->claim_id) {
            throw new YandexDeliveryException('invalid_response', true);
        }
        $status = $data['status'] ?? null;
        if (! is_string($status)) {
            throw new YandexDeliveryException('invalid_response', true);
        }
        if (($shipment->accepted_at && in_array($status, ['new', 'estimating', 'estimating_failed', 'ready_for_approval'], true))
            || ($shipment->terminal() && ! in_array($status, YandexShipment::TERMINAL, true))) {
            return $shipment;
        }
        $observed = null;
        if (isset($data['updated_ts'])) {
            try {
                $observed = Carbon::parse($data['updated_ts']);
            } catch (\Throwable) {
                throw new YandexDeliveryException('invalid_response', true);
            }
        }
        if ($observed && $shipment->provider_updated_at?->gt($observed) || isset($data['version']) && $shipment->version !== null && (int) $data['version'] < $shipment->version) {
            if ($strict) {
                $this->fail('Яндекс вернул устаревшие данные. Повторите обновление статуса.');
            }
            $shipment->update(['next_check_at' => now()->addMinute()]);

            return $shipment;
        }
        $changes = ['status' => array_key_exists($status, YandexShipment::LABELS) ? $status : 'unknown', 'last_checked_at' => now(), 'next_check_at' => now()->addMinutes(5), 'error_code' => $shipment->pending_payload ? 'edit_unknown' : null, 'operation' => null];
        if (isset($data['version']) && is_int($data['version']) && $data['version'] >= 0) {
            $changes['version'] = $data['version'];
        }
        if ($observed) {
            $changes['provider_updated_at'] = $observed;
        }
        $price = $this->money(data_get($data, 'pricing.offer.price_with_vat') ?? data_get($data, 'pricing.offer.price'));
        if ($price !== null) {
            $changes['price'] = $price;
        }
        $final = $this->money(data_get($data, 'pricing.final_price'));
        if ($final !== null) {
            $changes['final_price'] = $final;
        }
        $currency = data_get($data, 'pricing.currency');
        if (is_string($currency)) {
            $changes['currency'] = substr($currency, 0, 3);
        }
        if (filled(data_get($data, 'pricing.offer.valid_until'))) {
            try {
                $changes['offer_expires_at'] = Carbon::parse(data_get($data, 'pricing.offer.valid_until'));
            } catch (\Throwable) {
                $changes['offer_expires_at'] = null;
            }
        }
        if (isset($data['route_points']) && (! is_array($data['route_points']) || collect($data['route_points'])->contains(fn ($point) => ! is_array($point)))) {
            throw new YandexDeliveryException('invalid_response', true);
        }
        $details = $shipment->details ?? [];
        $details['not_fit_in_car'] = collect(is_array($data['warnings'] ?? null) ? $data['warnings'] : [])->contains(fn ($warning) => is_array($warning) && ($warning['code'] ?? null) === 'not_fit_in_car');
        if (isset($data['performer_info'])) {
            $details['courier'] = array_intersect_key((array) $data['performer_info'], array_flip(['courier_name', 'car_model', 'car_number', 'car_color']));
        }
        if (isset($data['route_points'])) {
            $details['points'] = collect($data['route_points'])->map(fn ($point) => array_intersect_key($point, array_flip(['id', 'type', 'visit_status', 'visited_at'])))->all();
        }
        if (isset($data['route_points'])) {
            $details['resolved_route'] = collect($data['route_points'])->map(fn ($point) => [
                'type' => $point['type'] ?? null,
                'address' => is_string(data_get($point, 'address.fullname')) ? data_get($point, 'address.fullname') : null,
            ])->all();
        }
        $changes['details'] = $details;
        $inProgress = in_array($status, ['accepted', 'performer_lookup', 'performer_draft', 'performer_found', 'pickup_arrived', 'ready_for_pickup_confirmation', 'pickuped', 'delivery_arrived', 'ready_for_delivery_confirmation', 'delivered', 'delivered_finish', 'returning', 'return_arrived', 'ready_for_return_confirmation', 'returned', 'returned_finish'], true);
        if ($inProgress && ! $shipment->accepted_at) {
            $changes['accepted_at'] = now();
        }
        if (in_array($status, YandexShipment::TERMINAL, true)) {
            $changes['active_order_id'] = null;
            $changes['next_check_at'] = in_array($status, ['delivered', 'returned'], true) ? now()->addMinutes(5) : null;
        }
        if (str_starts_with($status, 'cancelled')) {
            $changes['cancelled_at'] = $shipment->cancelled_at ?? now();
        }
        DB::transaction(function () use ($shipment, $changes, $inProgress) {
            $shipment->update($changes);
            if ($inProgress) {
                $order = Order::lockForUpdate()->find($shipment->order_id);
                if ($order && ! $order->archived_at && ! in_array($order->status, ['cancelled', 'delivered', 'completed'], true) && YandexShipment::where('order_id', $order->id)->latest('id')->value('id') === $shipment->id) {
                    if ($order->delivery_type !== 'yandex') {
                        $order->update(['delivery_type' => 'yandex']);
                    }
                }
            }
            app(CarrierOrderProgress::class)->yandex($shipment->fresh(), now());
        });

        return $shipment->fresh();
    }

    private function authorize(Order $order, User $actor, bool $dispatch = false, bool $open = false): void
    {
        $order = $order->fresh();
        $actor = $actor->fresh();
        abort_unless($actor?->is_active && $actor->isManager(), 403);
        app(OrderManagerAccess::class)->assertCanManage($order, $actor);
        if ($order->is_internal || ($dispatch || $open) && ($order->archived_at || in_array($order->status, ['cancelled', 'delivered', 'completed'], true))) {
            $this->fail('Для закрытого или внутреннего заказа доставка недоступна.');
        }
        if ($dispatch) {
            if ($order->payment_status !== 'paid') {
                $this->fail('Яндексом отправляем только оплаченные товары. Сначала подтвердите оплату в заказе.');
            }
            if (! in_array($order->status, ['processing', 'shipped'], true)) {
                $this->fail('Сначала передайте заказ в исполнение и подготовьте товар к выдаче.');
            }
            if (filled($order->evropochta_tracking_number) || VamExpressShipment::where('order_id', $order->id)->get()->contains(fn ($s) => VamExpressStatus::group($s->carrier_status) !== 'cancelled')) {
                $this->fail('У заказа уже есть отправление другого перевозчика. Разберите его отмену перед вызовом Яндекса.');
            }
        }
    }

    private function unchanged(YandexShipment $shipment): void
    {
        if (! hash_equals($shipment->order_fingerprint, $this->payloads->fingerprint($shipment->order->fresh()))) {
            $this->fail('Заказ изменился после расчёта. До создания заявки обновите расчёт; созданную заявку сначала согласуйте или отмените.');
        }
    }

    private function money(mixed $value): ?string
    {
        return (is_string($value) || is_numeric($value)) && preg_match('/^[0-9]{1,9}(\.[0-9]{1,6})?$/D', (string) $value) ? number_format((float) $value, 2, '.', '') : null;
    }

    public function safeLink(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 2000 || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return preg_match('/(^|\.)(yandex\.(by|ru|net|com)|ya\.ru)$/D', $host) === 1 && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_PASS);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['shipment' => $message]);
    }

    private function locked(int $orderId, callable $callback): mixed
    {
        $lock = Cache::lock('yandex-shipment:'.$orderId, 120);
        if (! $lock->get()) {
            $this->fail('Эта заявка уже обрабатывается. Обновите страницу через несколько секунд.');
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
