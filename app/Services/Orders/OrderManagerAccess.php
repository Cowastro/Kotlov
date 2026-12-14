<?php

namespace App\Services\Orders;

use App\Models\CrmMailThread;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SupplierOrderRequest;
use App\Models\User;
use App\Models\YandexShipment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class OrderManagerAccess
{
    public function allows(User $actor, Order $order, ?\Closure $legacyOwner = null): bool
    {
        if (! $actor->is_active || ! $actor->isManager()) {
            return false;
        }
        if ($actor->isAdmin()) {
            return true;
        }
        $owner = $order->manager_id ?: ($legacyOwner ? $legacyOwner($order->assigned_to) : Order::managerIdFor($order->assigned_to)) ?: $order->availability_confirmed_by;

        return $owner ? (int) $owner === (int) $actor->id : blank($order->assigned_to);
    }

    public function assertCanManage(Order $order, User $actor): void
    {
        $current = Order::query()->lockForUpdate()->findOrFail($order->id);
        $actor = $actor->fresh();
        if (! $actor || ! $this->allows($actor, $current)) {
            throw new AuthorizationException('Заказ закреплён за другим менеджером. Доступен только просмотр. Для передачи заказа обратитесь к администратору.');
        }
    }

    public function orderFor(mixed $record): ?Order
    {
        return match (true) {
            $record instanceof Order => $record,
            $record instanceof OrderItem, $record instanceof SupplierOrderRequest, $record instanceof YandexShipment => $record->order()->first(),
            $record instanceof CrmMailThread => $record->order()->first() ?: $record->supplierOrderRequest?->order,
            default => null,
        };
    }

    public function assertReserveRequestAllowed(Order $order, User $actor): void
    {
        $this->assertCanManage($order, $actor);
        $current = $order->fresh();
        if (! in_array($current->status, ['new', 'checking', 'confirmed'], true) || filled($current->onec_order_guid)) {
            throw ValidationException::withMessages(['order' => 'Заказ уже оформлен. Повторно запрашивать наличие или резерв нельзя. Текущую закупку проверяйте по существующим документам.']);
        }
    }
}
