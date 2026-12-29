<?php

namespace App\Console\Commands;

use App\Models\OneCItem;
use App\Services\Integrations\OneCBridge\OneCReadWindow;
use App\Services\TelegramApi;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** The orders chat learns, once a day at most, that the 1C stock is not read during working hours. */
class OneCWatchStockCommand extends Command
{
    private const HOURS = 2;

    protected $signature = 'onec:watch-stock';

    protected $description = 'Warn in Telegram when the 1C stock has not been read for two working hours';

    public function handle(TelegramApi $telegram): int
    {
        $now = now(OneCReadWindow::TIMEZONE);
        $last = OneCItem::query()->max('stock_synced_at');
        $last = $last ? Carbon::parse($last)->setTimezone(OneCReadWindow::TIMEZONE) : null;
        // Nothing is read at night: the day starts counting at the opening of the window.
        $opened = $now->copy()->setTime(9, 0);
        $since = $last?->gt($opened) ? $last : $opened;
        $silent = OneCReadWindow::isOpen() && $since->lt($now->copy()->subHours(self::HOURS));
        $this->line('metric.onec_watch_stock.silent='.(int) $silent);
        $key = 'onec.stock-silent.'.$now->toDateString();
        $chat = config('services.telegram.orders_chat_id');
        if (! $silent || Cache::has($key) || ! $chat || ! config('services.telegram.bot_token')) {
            return self::SUCCESS;
        }
        $answer = $telegram->sendMessage($chat, implode("\n", [
            '⚠️ <b>Остатки из 1С не обновляются больше '.self::HOURS.' часов</b>',
            'Последнее обновление: '.($last?->format('d.m.Y H:i') ?? 'не было').'.',
            'Остатки на сайте и Ozon могут быть неверными. Проверьте, включён ли сервер 1С и работает ли агент.',
            url('/admin/onec-bridge'),
        ]), ['parse_mode' => 'HTML']);
        if ($answer['ok'] ?? false) {
            Cache::put($key, true, now()->addDay());
        }

        return self::SUCCESS;
    }
}
