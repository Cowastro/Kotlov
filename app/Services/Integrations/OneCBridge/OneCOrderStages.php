<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\Order;
use App\Services\Orders\OrderProcurement;
use App\Services\Orders\OrderStatusCustomerNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Once an order is in 1C its logistics are done there, so the site moves its stages after 1C: a posted order «К
 * обеспечению» / «К выполнению» is «В исполнении». A closed order completes the deal. Only forward, never a cancelled one.
 * The customer hears of every move of an order the manager confirmed on the site. An order 1C already has in work
 * that was never confirmed on the site (an old one, agreed with the customer outside the site) moves silently.
 * A closed pickup with all lines cancelled and a current zero shipment closes silently as cancelled.
 * Uncertain closure is left for the manager with a note, never treated as successful delivery.
 */
class OneCOrderStages
{
    private const RANK = ['new' => 0, 'checking' => 1, 'confirmed' => 2, 'processing' => 3, 'shipped' => 4, 'delivered' => 5];

    private const IN_WORK = ['КОбеспечению', 'КВыполнению'];

    /** What the stage of the order should be after 1C, or null. */
    public function target(Order $order, bool $allLinesCancelled = false): ?string
    {
        if (blank($order->onec_order_guid) || $order->onec_deleted || ! $order->onec_posted || $allLinesCancelled) {
            return null;
        }

        // Closing accounting documents is not proof that the Yandex courier handed over the goods.
        if ($order->delivery_type === 'yandex' && $order->latestYandexShipment?->claim_id) {
            return match ($order->carrier_stage) {
                'delivered' => 'delivered',
                'transit', 'ready' => 'shipped',
                default => null,
            };
        }

        return match (true) {
            $order->onec_doc_status === 'Закрыт' || $order->onec_state === 'Закрыт' => 'delivered',
            $order->onec_state === 'ГотовКЗакрытию' => 'shipped',
            // ready: the customer picks it up — «Готов к самовывозу» (the SMS names the 1C order); else it is shipping
            $order->onec_state === 'ГотовКОтгрузке' => $order->delivery_type === 'pickup' ? 'shipped' : 'processing',
            $order->onec_state === 'ВПроцессеОтгрузки' => 'shipped',
            in_array($order->onec_doc_status, self::IN_WORK, true) => 'processing',
            default => null,
        };
    }

    /** Moves the order forward after 1C; @return string|null the new stage */
    public function apply(Order $order, bool $allLinesCancelled = false, ?string $upTo = null): ?string
    {
        return DB::transaction(fn () => $this->applyLocked(Order::query()->lockForUpdate()->findOrFail($order->id), $allLinesCancelled, $upTo));
    }

    private function canCloseCancelledPickup(Order $order): bool
    {
        return $order->delivery_type === 'pickup'
            && filled($order->onec_order_guid) && $order->onec_posted && ! $order->onec_deleted
            && $order->onec_doc_status === 'Закрыт' && $order->onec_state === 'Закрыт'
            && $order->onec_checked_at && $order->onec_paid_checked_at
            && $order->onec_paid_checked_at->gte($order->onec_checked_at)
            && $order->onec_shipped_percent !== null && (float) $order->onec_shipped_percent === 0.0
            && in_array($order->status, ['new', 'checking', 'confirmed', 'processing', 'shipped'], true)
            && ! $order->archived_at && blank($order->carrier_stage)
            && ! $order->dealByInbox()->exists();
    }

    private function applyLocked(Order $order, bool $allLinesCancelled, ?string $upTo): ?string
    {
        $order->refresh();
        // A closed pickup with every line cancelled is a refusal, not a receipt.
        // Require the current register's explicit zero: missing or older shipping facts
        // must never turn accounting closure into a customer-facing conclusion.
        if ($allLinesCancelled && $this->canCloseCancelledPickup($order)) {
            $order->quietStatus = true;
            try {
                $order->transitionTo('cancelled', 'По 1С: заказ '.$order->onec_order_number
                    .' закрыт без выдачи — все строки отменены, отгрузка 0%. Клиенту не сообщали.');
            } finally {
                $order->quietStatus = false;
            }

            return 'cancelled';
        }
        if ($allLinesCancelled && $order->onec_doc_status === 'Закрыт' && $order->status !== 'cancelled'
            && ! $order->managerComments()->where('body', 'like', '%закрыт в 1С без отгрузки%')->exists()) {
            $order->managerComments()->create(['author_name' => 'Мост 1С',
                'body' => 'Заказ 1С '.$order->onec_order_number.' закрыт в 1С без отгрузки (все строки отменены) — проверьте и при необходимости отмените заказ на сайте.']);
        }
        $target = $this->target($order, $allLinesCancelled);
        if ($upTo !== null && $target !== null && self::RANK[$target] > self::RANK[$upTo]) {
            $target = $upTo;
        }
        $current = self::RANK[$order->status] ?? null;
        if ($target === null || $current === null || $order->archived_at || self::RANK[$target] <= $current) {
            return null;
        }
        if (app(OrderProcurement::class)->blocker($order, fromOneC: true) !== null) {
            return null;
        }
        $silent = $current < self::RANK['confirmed'];
        $status = OneCOrderStates::label($order->onec_state) ?? (OneCOrderProfiles::STATUSES[$order->onec_doc_status] ?? $order->onec_doc_status);
        $order->quietStatus = $silent; // neither SMS nor email
        try {
            $order->transitionTo($target, 'По 1С: заказ '.$order->onec_order_number.' проведён, «'.$status.'»'
                .($silent ? ' (не подтверждался на сайте — клиенту не сообщали).' : '.'));
        } finally {
            $order->quietStatus = false;
        }
        if (! $silent) {
            app(OrderStatusCustomerNotifier::class)->notify($order->fresh(['user']));
        }

        return $target;
    }
}
