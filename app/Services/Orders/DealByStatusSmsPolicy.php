<?php

namespace App\Services\Orders;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** A deployment boundary, never a request to backfill existing marketplace orders. */
final class DealByStatusSmsPolicy
{
    public function enabled(): bool
    {
        return ($from = $this->startsAt()) !== null && $from->lte(now());
    }

    public function allows(Order $order, string $status, string $eventKey, ?CarbonInterface $queuedAt = null): bool
    {
        if (! str_starts_with($order->number, 'DBY-')) {
            return true;
        }
        $from = $this->startsAt();
        if (! $from || $from->isFuture() || ($queuedAt && ($queuedAt->lt($from) || $queuedAt->gt(now())))) {
            return false;
        }
        if ($eventKey === 'created') {
            // The model's created hook runs before the inbox is linked. The projector
            // calls again after linking, when the original creation date is known.
            $inbox = $order->dealByInbox()->first();

            return $status === 'new' && $inbox?->remote_created_at !== null
                && $inbox->remote_created_at->gte($from) && $inbox->remote_created_at->lte(now())
                && $inbox->processed_at?->gte($from) === true;
        }
        if ($eventKey === OrderStatusSmsNotifier::CANCELLATION_REASON_EVENT) {
            // A new explicit confirmation; never an automatic replay of old history.
            return $status === 'cancelled' && $order->status === 'cancelled';
        }
        if ($eventKey === 'customer-review') {
            // Reviews are generated only after an eligible new delivered event.
            return $status === 'customer_review' && $queuedAt !== null;
        }
        if (! preg_match('/^status:([1-9][0-9]*)$/D', $eventKey, $match)) {
            return false;
        }
        $event = $order->statusHistory()->whereKey($match[1])->first();

        return $event !== null && $event->status_to === $status
            && $event->status_from !== $event->status_to
            && $event->created_at->gte($from) && $event->created_at->lte(now());
    }

    private function startsAt(): ?CarbonImmutable
    {
        $value = (string) config('services.sms_by.deal_by_events_from', '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        try {
            $date = CarbonImmutable::parse($value);

            return $date->format('Y-m-d\TH:i:sP') === str_replace('Z', '+00:00', $value) ? $date : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
