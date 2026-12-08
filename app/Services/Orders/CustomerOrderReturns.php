<?php

namespace App\Services\Orders;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Shipping\Evropochta;
use App\Services\Shipping\EvropochtaRecipient;
use App\Services\Shipping\EvropochtaShipmentException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CustomerOrderReturns
{
    public function __construct(private Evropochta $carrier) {}

    public function branches(): array
    {
        try {
            $branches = $this->carrier->branches();
        } catch (RuntimeException) {
            return [];
        }

        unset($branches[$this->destination()]);

        return array_map(fn (array $branch) => $branch['label'], $branches);
    }

    public function remaining(Order $order, Collection $requests): array
    {
        $quantities = $requests->whereIn('status', [...OrderReturn::ACTIVE, 'refunded', 'closed'])
            ->flatMap(fn (OrderReturn $request) => $request->items)
            ->groupBy('id')
            ->map(fn ($items) => $items->sum('quantity'));

        return $order->items->mapWithKeys(fn ($item) => [
            $item->id => max(0, (int) $item->quantity - (int) $quantities->get($item->id)),
        ])->all();
    }

    public function validateRequest(Request $request): array
    {
        $iban = $request->input('refund_iban');
        if (is_string($iban)) {
            $request->merge(['refund_iban' => strtoupper(preg_replace('/\s+/', '', $iban)) ?: null]);
        }

        return $request->validate([
            'reason' => ['required', 'string', 'max:1500'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'quantities' => ['required', 'array'],
            'quantities.*' => ['nullable', 'integer', 'min:0'],
            'refund_holder' => ['nullable', 'required_with:refund_iban', 'string', 'max:150'],
            'refund_iban' => ['bail', 'nullable', 'required_with:refund_holder', 'string', 'regex:/^BY[0-9]{2}[A-Z]{4}[0-9]{4}[A-Z0-9]{16}$/D',
                function (string $attribute, string $value, \Closure $fail): void {
                    $remainder = 0;
                    foreach (str_split(substr($value, 4).substr($value, 0, 4)) as $character) {
                        $remainder = ctype_digit($character)
                            ? ($remainder * 10 + (int) $character) % 97
                            : ($remainder * 100 + ord($character) - 55) % 97;
                    }
                    if ($remainder !== 1) {
                        $fail('Проверьте контрольные цифры IBAN.');
                    }
                },
            ],
        ], ['refund_iban.regex' => 'Укажите белорусский IBAN из 28 символов.']);
    }

    public function submit(Order $order, array $data): void
    {
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $label = $branch ? ($this->branches()[$branch] ?? null) : null;
        if ($branch && ! $label) {
            throw ValidationException::withMessages(['branch_id' => 'Выберите действующее отделение Европочты или оставьте поле пустым.']);
        }

        DB::transaction(function () use ($order, $data, $branch, $label): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless(OrderReturn::allowsRequest($order), 404);
            $requests = $order->customerReturns()->get();
            if ($requests->whereIn('status', OrderReturn::ACTIVE)->isNotEmpty()) {
                throw ValidationException::withMessages(['return_request' => 'Сначала дождитесь завершения предыдущего возврата.']);
            }

            $remaining = $this->remaining($order, $requests);
            $items = [];
            foreach ($order->items->only(array_keys($data['quantities'])) as $item) {
                $id = $item->getKey();
                $quantity = (int) $data['quantities'][$id];
                if ($quantity > $remaining[$id]) {
                    throw ValidationException::withMessages(['return_request' => 'Проверьте количество товара в заявке.']);
                }
                if ($quantity > 0) {
                    $items[] = ['id' => $id, 'name' => $item->product_name, 'quantity' => $quantity];
                }
            }
            if ($items === []) {
                throw ValidationException::withMessages(['return_request' => 'Выберите хотя бы один товар.']);
            }

            $order->customerReturns()->create([
                'status' => 'requested', 'items' => $items, 'reason' => $data['reason'],
                'refund_bank_details' => filled($data['refund_iban'] ?? null)
                    ? ['iban' => $data['refund_iban'], 'holder' => $data['refund_holder']]
                    : null,
                'branch_id' => $branch, 'branch_label' => $label,
            ]);
            $this->notifyManager($order);
        });
    }

    private function notifyManager(Order $order): void
    {
        $manager = $order->manager ?: User::find(Order::managerIdFor($order->assigned_to));
        $recipients = $manager?->is_active && $manager->isManager()
            ? collect([$manager])
            : User::query()->where('role', 'admin')->where('is_active', true)->get();

        foreach ($recipients as $recipient) {
            $recipient->notifyNow(Notification::make()
                ->title('Новая заявка на возврат · '.e($order->number))
                ->body('Откройте заказ, чтобы проверить заявку и подготовить обратную посылку.')
                ->warning()->icon('heroicon-o-arrow-uturn-left')
                ->actions([
                    Action::make('openCustomerReturn')->label('Открыть возврат')
                        ->url(OrderResource::getUrl('view', ['record' => $order->id], panel: 'admin').'#order-customer-return')
                        ->markAsRead(),
                ])->toDatabase());
        }
    }

    public function createLabel(Order $order, int $requestId, array $data, int $actor): void
    {
        $branch = (int) $data['branch_id'];
        $branchLabel = $this->branches()[$branch] ?? null;
        if (! $branchLabel) {
            throw ValidationException::withMessages(['branch_id' => 'Отделение сдачи недоступно. Проверьте справочник Европочты.']);
        }
        $sender = EvropochtaRecipient::validate([
            'receiver_name' => $data['sender_name'], 'receiver_surname' => $data['sender_surname'],
            'receiver_phone_number' => $data['sender_phone'],
        ]);
        $receiver = EvropochtaRecipient::validate([
            'receiver_name' => $data['receiver_name'], 'receiver_surname' => $data['receiver_surname'],
            'receiver_phone_number' => $data['receiver_phone_number'],
        ]);

        $parcel = [
            'weight' => round((float) $data['weight'], 2),
            'length' => round((float) $data['length'], 2),
            'width' => round((float) $data['width'], 2),
            'height' => round((float) $data['height'], 2),
        ];
        try {
            $oversize = Evropochta::isOversize($parcel);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['length' => $error->getMessage()]);
        }
        unset($receiver['receiver_patronymic_name']);
        $payload = $parcel + $receiver + [
            'external_id' => 'KOTLOV-RETURN-'.$requestId,
            'delivery_type' => 1,
            'is_juristic' => false,
            'is_auto_delivery' => false,
            'is_oversize' => $oversize,
            'store_id_start' => $branch,
            'store_id_finish' => $this->destination(),
            'shipment_payer' => (int) $data['shipment_payer'],
            'payment_amount' => 0,
            'sender' => [
                'name' => $sender['receiver_name'],
                'surname' => $sender['receiver_surname'],
                'phone_number' => $sender['receiver_phone_number'],
                'address' => [
                    'full' => trim($data['sender_address']),
                    'house_number' => trim($data['sender_house']),
                ],
            ],
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), config('app.key'));
        $error = DB::transaction(function () use ($order, $requestId, $branch, $branchLabel, $payload, $signature, $actor): ?EvropochtaShipmentException {
            $request = $this->lockedRequest($order, $requestId, 'requested');
            if ($request->label_signature && ! hash_equals($request->label_signature, $signature)) {
                throw ValidationException::withMessages(['branch_id' => 'Европочта могла принять заявку. Повторите отправку с теми же данными, чтобы получить трек.']);
            }
            try {
                $number = $this->carrier->createShipment($payload);
            } catch (EvropochtaShipmentException $error) {
                if (! in_array($error->getCode(), [401, 403, 422], true)) {
                    $request->update(['label_signature' => $signature]);
                }

                return $error;
            }

            $request->update([
                'status' => 'ready', 'tracking_number' => $number, 'branch_id' => $branch,
                'branch_label' => $branchLabel, 'shop_pays_shipping' => $payload['shipment_payer'] === 1,
                'approved_at' => now(), 'approved_by' => $actor, 'label_signature' => null,
            ]);

            return null;
        });
        if ($error) {
            throw $error;
        }
    }

    public function resolve(Order $order, int $requestId, string $next, array $data, int $actor): void
    {
        if ($next === 'received') {
            app(CustomerReturnReceipt::class)->record($order, $requestId, $data, $actor);

            return;
        }

        DB::transaction(function () use ($order, $requestId, $next, $data, $actor): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $request = $this->lockedRequest($order, $requestId, match ($next) {
                'refunded', 'closed' => 'received',
                'rejected' => 'requested',
            });
            if ($next === 'rejected' && $request->label_signature) {
                throw ValidationException::withMessages(['resolution' => 'Сначала получите результат предыдущего оформления в Европочте.']);
            }

            $changes = ['status' => $next, 'closed_at' => now(), 'closed_by' => $actor, 'resolution' => $data['resolution'] ?? null];
            if ($next === 'refunded') {
                app(CustomerReturnReceipt::class)->contents($order, $request);
                if (round((float) ($data['refund_amount'] ?? 0), 2) !== round((float) $request->receipt_refund_amount, 2)) {
                    throw ValidationException::withMessages(['refund_amount' => 'Сумма выплаты должна совпадать с суммой сохранённого акта.']);
                }
                $alreadyRefunded = (float) $order->customerReturns()->where('status', 'refunded')->sum('refund_amount');
                $amount = round((float) $data['refund_amount'], 2);
                if ($amount <= 0 || $amount > round((float) $order->total - $alreadyRefunded, 2)) {
                    throw ValidationException::withMessages(['refund_amount' => 'Сумма должна быть больше нуля. Итог возвратов не может превышать сумму заказа.']);
                }
                if ($order->customerReturns()->where('refund_reference', $data['refund_reference'])->exists()) {
                    throw ValidationException::withMessages(['refund_reference' => 'Эта выплата уже отмечена в заказе.']);
                }
                $changes += ['refund_amount' => $amount, 'refund_reference' => $data['refund_reference']];
            }
            $request->update($changes);
        });
    }

    private function lockedRequest(Order $order, int $id, string $status): OrderReturn
    {
        $request = $order->customerReturns()->lockForUpdate()->findOrFail($id);
        if ($request->status !== $status) {
            throw ValidationException::withMessages(['return_request' => 'Статус возврата уже изменился. Обновите страницу.']);
        }

        return $request;
    }

    private function destination(): int
    {
        return (int) config('services.evropochta.checkout_origin');
    }
}
