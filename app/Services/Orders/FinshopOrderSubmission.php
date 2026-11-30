<?php

namespace App\Services\Orders;

use App\Models\FinshopApplication;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Telephony\PhoneNumber;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class FinshopOrderSubmission
{
    public function __construct(private readonly FinshopPortal $portal, private readonly FinshopOrderSync $sync) {}

    public function blocker(Order $order): ?string
    {
        if (! FinshopApplication::supports($order) || $order->archived_at !== null
            || ! in_array($order->status, ['checking', 'confirmed', 'processing'], true) || $order->payment_status !== 'pending') {
            return 'Оформление Finshop доступно для действующего неоплаченного заказа с рассрочкой.';
        }
        if (! $this->portal->enabled()) {
            return 'Сначала подключите Finshop в настройках.';
        }
        if (! $order->hasConfirmedFulfillmentForAllItems() || $order->hasPendingSupply()) {
            return 'Сначала подтвердите наличие и исполнение всех позиций заказа.';
        }

        return null;
    }

    public function signature(Order $order): string
    {
        return hash('sha256', json_encode([
            $order->total, $order->delivery_price, $order->customer_name, $order->customer_phone,
            $order->delivery_city, $order->delivery_address,
            $order->items->sortBy('id')->map(fn (OrderItem $item): array => [
                $item->id, $item->product_name, $item->product_sku, $item->quantity, $item->total,
                $item->fulfillment_confirmed_at, $item->fulfillment_availability_status, $item->fulfillment_supplier_id,
            ])->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function send(Order $order, array $input, ?int $actorId): FinshopApplication
    {
        $number = Cache::lock('finshop:order:'.$order->id, 150)->block(3, function () use ($order, $input): string {
            $current = $order->fresh(['items', 'finshopApplication']);
            if ($current === null) {
                throw new DomainException('Заказ больше недоступен.');
            }
            if ($current->finshopApplication) {
                return $current->finshopApplication->number;
            }
            if ($reason = $this->blocker($current)) {
                throw new DomainException($reason);
            }
            if (! hash_equals($this->signature($current), (string) ($input['signature'] ?? ''))) {
                throw new DomainException('Данные заказа изменились. Откройте форму заново.');
            }

            $existingNumber = $current->finshop_submission_number;
            $draft = $existingNumber ? $this->portal->existingOrder($existingNumber) : null;
            if ($draft !== null && (int) ($draft['status'] ?? -1) > 0) {
                return $existingNumber;
            }
            if ($current->finshop_send_attempted_at
                && now()->diffInSeconds($current->finshop_send_attempted_at, absolute: true) < 120) {
                throw new DomainException('Последняя отправка ещё проверяется. Повторите через две минуты.');
            }

            $payload = $this->payload($current, $input);
            $number = $existingNumber ?: $this->portal->reserveNumber();
            $this->checkUnchangedAndStore($current, $number);
            $payload += [
                'ApplicationNumber' => $number,
                'Date' => $draft['dateCreated'] ?? now('Europe/Minsk')->format('Y-m-d\TH:i:s.vP'),
            ];

            if ($draft !== null) {
                $this->assertDraft($draft, $payload);
            }
            $payload = $this->portal->writeDraft($payload, $draft);
            $confirmedDraft = $this->portal->existingOrder($number);
            $this->assertDraft($confirmedDraft, $payload);
            if (abs((float) ($confirmedDraft['totalPrice'] ?? -1) - $payload['TotalPrice']) >= 0.005
                || abs((float) ($confirmedDraft['shippingPrice'] ?? -1) - $payload['ShippingPrice']) >= 0.005) {
                throw new DomainException('Сумма в черновике Finshop отличается от заказа. Заявка ещё не отправлена.');
            }
            $payload['Date'] = $confirmedDraft['dateCreated'] ?? $payload['Date'];
            $this->checkUnchangedAndStore($current, $number, fn () => $this->portal->submitDraft($payload, $confirmedDraft));

            return $number;
        });

        return $this->sync->refresh($order, $number, $actorId, requireSubmitted: true);
    }

    private function checkUnchangedAndStore(Order $expected, string $number, ?callable $submit = null): void
    {
        $failure = DB::transaction(function () use ($expected, $number, $submit): ?DomainException {
            $order = Order::query()->lockForUpdate()->findOrFail($expected->id);
            $order->setRelation('items', $order->items()->lockForUpdate()->get());
            if ($this->blocker($order) || $order->finshopApplication()->exists()
                || $this->signature($order) !== $this->signature($expected)) {
                throw new DomainException('Заказ изменился. Проверьте данные перед повтором.');
            }
            if ($order->finshop_submission_number && $order->finshop_submission_number !== $number) {
                throw new DomainException('У заказа уже есть номер Finshop.');
            }
            if (FinshopApplication::query()->where('number', $number)->exists()) {
                throw new DomainException('Этот номер Finshop уже связан с заказом.');
            }
            $order->finshop_submission_number = $number;
            if ($submit !== null) {
                $order->finshop_send_attempted_at = now();
            }
            $order->saveQuietly();
            if ($submit !== null) {
                try {
                    $submit();
                } catch (DomainException $error) {
                    // Keep the attempt recorded if Finshop accepted it but the response was lost.
                    return $error;
                }
            }

            return null;
        });
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function assertDraft(?array $draft, array $payload): void
    {
        if ($draft === null || (string) ($draft['status'] ?? '') !== '0' || blank($draft['externalShopOrderId'] ?? null)
            || PhoneNumber::normalize($draft['clientPhone'] ?? null) !== PhoneNumber::normalize($payload['PhoneContact'])) {
            throw new DomainException('Не удалось подтвердить сохранённый черновик Finshop. Проверьте заявку перед повтором.');
        }
    }

    private function payload(Order $order, array $input): array
    {
        $options = $this->portal->submissionOptions();
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'min:5', 'max:100'],
            'address' => ['nullable', 'string', 'max:100'],
            'expiry' => ['required', 'integer', 'between:1,14'],
            'items' => ['required', 'array', 'size:'.$order->items->count()],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.category' => ['required', \Illuminate\Validation\Rule::in(array_keys($options['categories']))],
            'items.*.origin' => ['required', 'in:BY,other'],
            'items.*.vat' => ['required', 'numeric', 'between:0,100'],
            'items.*.days' => ['required', 'integer', 'between:0,90'],
        ])->validate();
        $phone = PhoneNumber::normalize($order->customer_phone);
        if (! $phone || ! preg_match('/^375(?:25|29|33|44)\d{7}$/D', $phone)) {
            throw new DomainException('В заказе нужен мобильный номер Беларуси для Finshop.');
        }

        $shipping = (float) $order->delivery_price;
        $goodsCents = (int) round(((float) $order->total - $shipping) * 100);
        $itemsCents = (int) round((float) $order->items->sum('total') * 100);
        if ($shipping < 0 || $shipping > 200000 || $goodsCents <= 0 || $itemsCents <= 0 || $goodsCents > $itemsCents) {
            throw new DomainException('Сверьте итог заказа, стоимость товаров и доставку.');
        }

        $selected = collect($data['items'])->keyBy('id');
        $products = [];
        $running = $allocated = 0;
        foreach ($order->items->sortBy('id') as $item) {
            $line = $selected->get($item->id);
            $quantity = (int) $item->quantity;
            if (! $line || $quantity < 1 || $quantity > 99 || (float) $item->total <= 0) {
                throw new DomainException('Проверьте состав и количество товаров в заявке.');
            }
            $running += (int) round((float) $item->total * 100);
            $target = (int) round($running / $itemsCents * $goodsCents);
            $lineCents = $target - $allocated;
            $allocated = $target;
            $unit = intdiv($lineCents, $quantity);
            $remainder = $lineCents % $quantity;
            if ($unit < 1 || $unit + (int) ($remainder > 0) > 20000000) {
                throw new DomainException('Цена за единицу товара выходит за допустимый диапазон Finshop.');
            }
            $products[] = $this->product($item, $line, $unit, $quantity - $remainder);
            if ($remainder > 0) {
                $products[] = $this->product($item, $line, $unit + 1, $remainder, ' (часть позиции)');
            }
        }

        return [
            'FullNameStr' => trim($data['name']), 'PhoneContact' => '+'.$phone,
            'DeliveryAddress' => trim($data['address'] ?? ''), 'ShippingPrice' => $shipping,
            'TotalPrice' => $goodsCents / 100, 'ActionTime' => (int) $data['expiry'],
            'PartnerProductTypes' => ['1'], 'IsReserved' => true, 'ProductOrder' => $products,
        ];
    }

    private function product(OrderItem $item, array $line, int $cents, int $quantity, string $suffix = ''): array
    {
        $vat = (float) $line['vat'];
        $price = $cents / 100;
        $net = round($price / (1 + $vat / 100), 2);
        $by = $line['origin'] === 'BY';
        $suffix .= $by ? ', РБ' : '';

        return [
            'ProductName' => mb_substr($item->product_name, 0, 500 - mb_strlen($suffix)).$suffix,
            'Quantity' => (string) $quantity, 'Template' => (string) $line['category'],
            'DeliveryDays' => (string) $line['days'], 'OriginCountry' => $by ? 'BY' : '',
            'ProductPrice' => (string) $price, 'ProductPriceWithoutVat' => (string) $net,
            'ProductPriceVatAmount' => (string) round($price - $net, 2),
            'ProductVatPercent' => (string) $vat, 'IsMarkdown' => false,
            'PictureURL' => '', 'ProductURL' => '',
        ];
    }
}
