<?php

namespace App\Console\Commands;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailMessage;
use App\Models\SupplierMailBatch;
use App\Models\SupplierMailProfile;
use App\Services\TelegramApi;
use Illuminate\Console\Command;

final class WatchSupplierMailPrices extends Command
{
    protected $signature = 'crm:mail-price-watch {--notify}';

    protected $description = 'Проверить отсутствие ожидаемого прайса; обычные обновления не отправляются в Telegram';

    public function handle(TelegramApi $telegram): int
    {
        if (! config('mail_intent.enabled')) {
            return self::SUCCESS;
        }
        $now = now()->timezone('Europe/Minsk');
        $count = 0;
        foreach (SupplierMailProfile::whereNotNull('approved_at')->get() as $p) {
            $s = $p->settings;
            if (! in_array($now->isoWeekday(), $s['expected_days'] ?? [], true) || $now->format('H:i') < ($s['expected_by_minsk'] ?? '23:59')) {
                continue;
            }
            $ids = CrmMailMessage::where('direction', 'incoming')->whereIn('from_email', $s['sender_emails'] ?? [])->where('received_at', '>=', $now->copy()->startOfDay()->utc())->pluck('id');
            if (CrmMailAssessment::whereIn('message_id', $ids)->where('category', 'supplier_price')->get()->contains(fn ($a) => ($a->payload['price_preview']['source_date'] ?? null) === $now->toDateString() && ($a->payload['price_preview']['date_matches'] ?? false))) {
                continue;
            }
            $count++;
            if (! $this->option('notify') || ! config('mail_intent.price_alerts_enabled') || ! config('office_assistant.telegram_chat_id')) {
                continue;
            }
            $batch = SupplierMailBatch::firstOrCreate(['profile_id' => $p->id, 'source_hash' => hash('sha256', 'missing:'.$p->id.':'.$now->toDateString())], ['source_date' => $now->toDateString(), 'state' => 'alert', 'payload' => ['reason' => 'Ожидаемый прайс не поступил', 'attempted_at' => now()->toIso8601String()]]);
            if ($batch->wasRecentlyCreated) {
                // One attempt per supplier/day; an uncertain delivery is never resent automatically.
                try {
                    $telegram->sendMessage(config('office_assistant.telegram_chat_id'), 'Не поступил ожидаемый прайс поставщика №'.$p->supplier_id.'. Проверьте почту и обновление остатков.');
                } catch (\Throwable) {
                }
            }
        }
        $this->info('Поставщиков без ожидаемого прайса: '.$count);

        return self::SUCCESS;
    }
}
