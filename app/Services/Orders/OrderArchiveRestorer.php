<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderArchiveRestorer
{
    public function previousTransition(Order $order): ?OrderStatusHistory
    {
        if ($order->archived_at === null || $order->status !== 'cancelled') {
            return null;
        }

        $transition = $order->statusHistory()->whereColumn('status_from', '!=', 'status_to')->latest('id')->first();

        return $transition?->status_to === 'cancelled'
            && in_array($transition->status_from, ['new', 'checking', 'confirmed', 'processing', 'shipped'], true)
                ? $transition : null;
    }

    public function restore(Order $order, User $actor, int $expectedTransitionId): Order
    {
        return DB::transaction(function () use ($order, $actor, $expectedTransitionId): Order {
            $current = Order::query()->lockForUpdate()->findOrFail($order->id);
            app(OrderManagerAccess::class)->assertCanManage($current, $actor);

            $transition = $this->previousTransition($current);
            if (! $transition || $transition->id !== $expectedTransitionId) {
                throw ValidationException::withMessages(['archive' => 'Заказ изменился или прежний этап не найден. Обновите страницу и проверьте историю заказа.']);
            }

            $stageFrom = $current->effectiveDealStage();
            $target = $transition->status_from;
            // Administrative undo: do not replay customer messages, marketplace sync or model observers.
            $current->forceFill([
                'status' => $target,
                'archived_at' => null,
                'archived_by' => null,
                'archive_reason' => null,
                'deal_stage' => Order::fulfillmentDealStageForStatus($target),
                'deal_version' => (int) $current->deal_version + 1,
                'deal_on_hold' => false,
                'deal_control_notified_at' => null,
            ])->saveQuietly();

            $current->statusHistory()->create([
                'user_id' => $actor->id,
                'status_from' => 'cancelled',
                'status_to' => $target,
                'deal_stage_from' => $stageFrom,
                'deal_stage_to' => $current->effectiveDealStage(),
                'comment' => 'Возвращён из архива на прежний этап «'.Order::STATUSES[$target].'» (запись №'.$transition->id.'). Повторные уведомления клиенту не отправлялись.',
            ]);

            return $current;
        });
    }
}
