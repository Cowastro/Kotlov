<?php

namespace App\Services\Orders;

use App\Models\FinshopApplication;
use App\Models\Order;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use DomainException;

final class FinshopOrderSync
{
    public function __construct(private readonly FinshopPortal $portal) {}

    public function refresh(Order $order, string $number, ?int $actorId = null, bool $background = false, bool $requireSubmitted = false): FinshopApplication
    {
        if (! preg_match(FinshopApplication::NUMBER_PATTERN, $number)) {
            throw new DomainException('Укажите номер заявки из Finshop.');
        }

        return Cache::lock('finshop:order:'.$order->id, 45)->block(3, function () use ($order, $number, $actorId, $background, $requireSubmitted): FinshopApplication {
            $current = $order->fresh(['finshopApplication']);
            if (! $current || ! FinshopApplication::supports($current)
                || in_array($current->status, ['cancelled', 'completed', 'delivered'], true)) {
                throw new DomainException('Заявка Finshop доступна для действующих заказов с рассрочкой.');
            }
            $linked = $current->finshopApplication;
            if ($background && $linked?->number === $number && $linked->hasPositiveStatus()) {
                return $linked;
            }
            if (($linked && $linked->number !== $number)
                || ($current->finshop_submission_number && $current->finshop_submission_number !== $number)
                || FinshopApplication::query()
                ->where('number', $number)->where('order_id', '!=', $current->id)->exists()) {
                throw new DomainException('Номер уже привязан. Проверьте заявку и заказ.');
            }
            try {
                $remote = $this->portal->find($number, $requireSubmitted || $current->finshop_submission_number === $number);

                return DB::transaction(function () use ($current, $number, $actorId, $remote): FinshopApplication {
                    $locked = Order::query()->lockForUpdate()->findOrFail($current->id);
                    if (! FinshopApplication::supports($locked)
                        || in_array($locked->status, ['cancelled', 'completed', 'delivered'], true)
                        || abs((float) $locked->total - $remote['amount']) >= 0.005) {
                        throw new DomainException('Сумма заявки Finshop отличается от итога заказа или изменился способ оплаты. Проверьте данные перед отгрузкой.');
                    }
                    if (PhoneNumber::normalize($locked->customer_phone) !== $remote['phone']) {
                        throw new DomainException('Телефон в заявке Finshop отличается от телефона заказа.');
                    }
                    $application = $locked->finshopApplication()->firstOrNew();
                    $previous = $application->status;
                    $application->fill([
                        'number' => $number, 'status' => $remote['status'], 'amount' => $remote['amount'],
                        'checked_at' => now(), 'attempted_at' => now(), 'sync_error' => null,
                    ]);
                    $locked->finshopApplication()->save($application);

                    if ($previous !== $application->status) {
                        $locked->statusHistory()->create([
                            'user_id' => $actorId,
                            'status_from' => $locked->status,
                            'status_to' => $locked->status,
                            'comment' => 'Finshop №'.$number.' · '.$application->status,
                        ]);
                    }

                    return $application;
                });
            } catch (UniqueConstraintViolationException) {
                throw new DomainException('Заявка уже привязана к заказу.');
            } catch (DomainException $error) {
                $linked?->update(['attempted_at' => now(), 'sync_error' => str($error->getMessage())->limit(220)->toString()]);

                throw $error;
            }
        });
    }
}
