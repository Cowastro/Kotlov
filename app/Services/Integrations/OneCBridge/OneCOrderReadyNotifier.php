<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Resources\Orders\OrderResource;
use App\Jobs\SendOneCOrderReadyToTelegram;
use App\Models\OneCReadyTelegramDelivery;
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Notification;
use Ramsey\Uuid\Uuid;

/** Staff bell notification and a durable Telegram delivery after a fresh 1C readiness response. */
class OneCOrderReadyNotifier
{
    public function notify(Order $order): void
    {
        if ($order->onec_state !== 'ГотовКОтгрузке' || blank($order->onec_order_guid)
            || ! $order->onec_posted || $order->onec_deleted || $order->onec_doc_status === 'Закрыт'
            || $order->archived_at || in_array($order->status, ['cancelled', 'delivered', 'completed'], true)
            || ($order->status === 'shipped' && $order->delivery_type !== 'pickup')) {
            return;
        }

        $manager = $order->manager ?: User::find(Order::managerIdFor($order->assigned_to));
        $targets = $manager?->is_active && $manager->isManager()
            ? collect([$manager]) : User::query()->where('role', 'admin')->where('is_active', true)->get();
        $telegramTargetId = $targets->sortBy('id')->first()?->id;
        foreach ($targets as $target) {
            // The primary key also deduplicates overlapping background and manual checks.
            // Keeping the existing row preserves read_at when a read notification is checked again.
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'kotlov:onec-ready:'.$order->id.':'.strtolower($order->onec_order_guid).':'.$target->id)->toString();
            $data = Notification::make()->title('Готов к отгрузке · '.e($order->number))
                ->body('1С подтвердила готовность заказа '.e($order->onec_order_number ?: $order->number)
                    .'. '.($order->delivery_type === 'pickup' ? 'Заказ готов к самовывозу.' : 'Можно организовать отгрузку и доставку.'))
                ->success()->icon('heroicon-o-truck')
                ->actions([Action::make('openOrder')->label('Открыть заказ')
                    ->url(OrderResource::getUrl('view', ['record' => $order->id], panel: 'admin'))->markAsRead()])
                ->getDatabaseMessage();
            $data['onec_ready_order_id'] = $order->id;
            $data['onec_order_guid'] = $order->onec_order_guid;
            $target->notifications()->firstOrCreate(['id' => $id], [
                'type' => DatabaseNotification::class, 'data' => $data, 'read_at' => null,
            ]);
            if ($target->id === $telegramTargetId && config('services.telegram.bot_token') && config('services.telegram.orders_chat_id')) {
                $this->queueDelivery($id, $id, $order, $target, 'group');
            }
            if ($manager?->is_active && $manager->isManager() && $manager->id === $target->id
                && config('services.telegram.bot_token') && $target->hasPersonalTelegram()) {
                $privateId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'kotlov:onec-ready-private:'.$id)->toString();
                $this->queueDelivery($privateId, $id, $order, $target, 'private', $target->telegram_private_chat_id);
            }
        }
    }

    private function queueDelivery(string $id, string $notificationId, Order $order, User $target, string $channel, ?string $chat = null): void
    {
        $delivery = OneCReadyTelegramDelivery::firstOrCreate(['id' => $id], [
            'order_id' => $order->id, 'user_id' => $target->id, 'document_key' => $order->onec_order_guid,
            'status' => 'pending', 'channel' => $channel, 'chat_id' => $chat, 'notification_id' => $notificationId,
        ]);
        if ($delivery->wasRecentlyCreated || OneCReadyTelegramDelivery::whereKey($id)
            ->whereIn('status', ['failed', 'cancelled'])->update(['status' => 'pending', 'chat_id' => $chat]) === 1) {
            SendOneCOrderReadyToTelegram::dispatch($id)->afterCommit();
        }
    }
}
