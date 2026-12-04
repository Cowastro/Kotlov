<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\OneCReadyTelegramDelivery;
use App\Models\Order;
use App\Models\User;
use App\Services\TelegramApi;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class OneCOrderReadyTelegram
{
    public function __construct(private readonly TelegramApi $telegram) {}

    public function send(string $id): void
    {
        $delivery = OneCReadyTelegramDelivery::find($id);
        if ($delivery?->status === 'sending' && $delivery->attempted_at?->lt(now()->subMinutes(2))) {
            $this->uncertain($delivery);

            return;
        }
        if (! $delivery || ! in_array($delivery->status, ['pending', 'failed'], true)) {
            return;
        }
        $order = Order::find($delivery->order_id);
        $target = User::find($delivery->user_id);
        $manager = $order?->manager ?: User::find(Order::managerIdFor($order?->assigned_to));
        $hasManager = $manager?->is_active && $manager->isManager();
        $personal = $delivery->channel === 'private';
        if (! $order || ! $target?->is_active || ! $target->isManager()
            || ($hasManager ? $manager->id !== $target->id : $target->role !== 'admin')
            || strtolower((string) $order->onec_order_guid) !== strtolower($delivery->document_key)
            || $order->onec_state !== 'ГотовКОтгрузке' || ! $order->onec_posted || $order->onec_deleted
            || $order->archived_at || $order->onec_doc_status === 'Закрыт'
            || in_array($order->status, ['cancelled', 'delivered', 'completed'], true)
            || ($order->status === 'shipped' && $order->delivery_type !== 'pickup')
            || ($personal && (! $hasManager || ! $target->hasPersonalTelegram()
                || ! hash_equals((string) $target->telegram_private_chat_id, (string) $delivery->chat_id)))) {
            $delivery->update(['status' => 'cancelled']);

            return;
        }
        if (! config('services.telegram.bot_token') || ! ($chatId = $personal ? $delivery->chat_id : config('services.telegram.orders_chat_id'))) {
            throw new RuntimeException('Telegram readiness notification is not configured.');
        }
        // A durable claim prevents two workers or a replayed job from sending the same event twice.
        if (OneCReadyTelegramDelivery::whereKey($id)->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'sending', 'attempted_at' => now()]) !== 1) {
            return;
        }
        $escape = fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $nickname = ltrim(trim((string) $target->telegram_username), '@');
        $responsible = ! $personal && preg_match('/^[A-Za-z0-9_]{5,32}$/D', $nickname) ? '@'.$nickname : $escape($target->name);
        $url = OrderResource::getUrl('view', ['record' => $order->id], panel: 'admin');
        $text = '✅ <b>Заказ готов к отгрузке</b>'."\n"
            .$escape($order->number).' · 1С: '.$escape($order->onec_order_number)."\n"
            .'Ответственный: '.$responsible."\n"
            .($order->delivery_type === 'pickup' ? 'Готов к самовывозу.' : 'Можно организовать отгрузку и доставку.');
        try {
            $result = $this->telegram->sendMessage($chatId, $text, [
                'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => 'Открыть заказ', 'url' => $url]]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (Throwable) {
            $this->uncertain($delivery);

            return;
        }
        if ($result['ok'] ?? false) {
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'message_id' => $result['result']['message_id'] ?? null]);

            return;
        }
        if (isset($result['error_code'])) {
            $delivery->update(['status' => 'failed']);
            throw new RuntimeException('Telegram rejected readiness notification (code '.(int) $result['error_code'].').');
        }
        // A timeout may happen after Telegram accepted the message. Do not blindly resend it.
        $this->uncertain($delivery);
    }

    private function uncertain(OneCReadyTelegramDelivery $delivery): void
    {
        $delivery->update(['status' => 'unknown']);
        $notice = DatabaseNotification::find($delivery->notification_id ?: $delivery->id);
        if ($notice) {
            $data = $notice->data;
            $data['body'] = ($data['body'] ?? '').($delivery->channel === 'private'
                ? ' Доставка в личный Telegram не подтверждена.'
                : ' Доставка в Telegram не подтверждена: проверьте группу заказов.');
            $notice->update(['data' => $data]);
        }
        Log::error('Telegram readiness delivery needs review; automatic resend blocked.', ['delivery_id' => $delivery->id]);
    }
}
