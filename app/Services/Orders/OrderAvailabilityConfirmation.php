<?php

namespace App\Services\Orders;

use App\Mail\OrderAvailabilityConfirmedMail;
use App\Models\Order;
use App\Models\User;
use App\Services\CommercialDocuments\B2bSelfServiceInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class OrderAvailabilityConfirmation
{
    public function __construct(private readonly B2bSelfServiceInvoice $b2bInvoices) {}

    public function confirmIfAvailable(Order $order, User $manager): void
    {
        $order = $order->fresh(['items']);
        if (! in_array($order->status, ['new', 'checking'], true) || ! $order->availabilityConfirmedForAllItems()) {
            return;
        }

        $this->confirmAndNotify($order, $manager, requireAvailable: true);
    }

    /** @return array{order: Order, notified: bool} */
    public function confirmAndNotify(Order $order, ?User $manager = null, bool $requireAvailable = false): array
    {
        if ($manager) {
            app(OrderManagerAccess::class)->assertCanManage($order, $manager);
        }
        $order = DB::transaction(function () use ($order, $manager, $requireAvailable): Order {
            $locked = Order::query()->lockForUpdate()->with(['items', 'user'])->findOrFail($order->id);
            if ($manager) {
                app(OrderManagerAccess::class)->assertCanManage($locked, $manager);
            }

            if (! in_array($locked->status, ['new', 'checking', 'confirmed'], true)) {
                throw new RuntimeException('Подтвердить наличие можно только до передачи заказа в исполнение.');
            }

            if (! $locked->hasConfirmedFulfillmentForAllItems()) {
                throw new RuntimeException('Сначала проверьте план исполнения всего заказа.');
            }

            if ($requireAvailable && ! $locked->availabilityConfirmedForAllItems()) {
                throw new RuntimeException('Наличие всех позиций ещё не подтверждено.');
            }

            if ($locked->status === 'new') {
                $locked->transitionTo('checking', 'Начата проверка наличия перед подтверждением заказа.', [
                    'manager_id' => $locked->manager_id ?: $manager?->id,
                ]);
            }

            if ($locked->status !== 'confirmed' || $locked->availability_confirmed_at === null) {
                $locked->transitionTo('confirmed', $locked->availabilityConfirmedForAllItems()
                    ? 'Наличие всех позиций подтверждено. Заказ подтверждён клиенту.'
                    : 'Заказ принят в комплектацию. По каждой позиции сохранён план исполнения.', [
                        'availability_confirmed_at' => $locked->availability_confirmed_at ?: now(),
                        'availability_confirmed_by' => $locked->availability_confirmed_by ?: $manager?->id,
                        'manager_id' => $locked->manager_id ?: $manager?->id,
                    ]);
            }

            return $locked->fresh(['items', 'user']);
        });

        if ($order->canGenerateB2bInvoice()) {
            $client = $order->user?->activeB2bClient(['counterparty']);
            $actor = $manager ?: $order->user;
            if ($client && $actor) {
                $this->b2bInvoices->generate($client, $actor, $order);
                $order = $order->fresh(['items', 'user', 'commercialDocument.items']);
            }
        }

        return [
            'order' => $order,
            'notified' => $this->notifyCustomerIfNeeded($order),
        ];
    }

    private function notifyCustomerIfNeeded(Order $order): bool
    {
        if ($order->customer_notified_at !== null || $order->is_internal) {
            return false;
        }

        $recipient = mb_strtolower(trim((string) (
            $order->commercialDocument?->client_email
            ?: $order->company_email
            ?: $order->user?->email
            ?: $order->customer_email
        )));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $notifiedAt = now();
        $claimed = Order::query()
            ->whereKey($order->id)
            ->whereNull('customer_notified_at')
            ->update(['customer_notified_at' => $notifiedAt]);

        if ($claimed !== 1) {
            return false;
        }

        try {
            Mail::mailer('transactional')
                ->to($recipient)
                ->queue(new OrderAvailabilityConfirmedMail($order));
        } catch (\Throwable $exception) {
            Order::query()
                ->whereKey($order->id)
                ->where('customer_notified_at', $notifiedAt)
                ->update(['customer_notified_at' => null]);

            throw $exception;
        }

        $order->forceFill(['customer_notified_at' => $notifiedAt]);

        return true;
    }
}
