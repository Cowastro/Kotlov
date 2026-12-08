<?php

namespace App\Jobs\OfficeAssistant;

use App\Models\OfficeAssistantCase;
use App\Services\OfficeAssistant\AssistantConversationGuard;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\TelegramApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\DB;

final class NotifyAssistantClaimed implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public function __construct(public int $caseId) {}

    public function middleware(): array
    {
        return [(new RateLimited('office-assistant-telegram'))->releaseAfter(5)];
    }

    public function handle(AssistantOwnership $ownership, TelegramApi $telegram): void
    {
        if (! config('office_assistant.telegram_enabled') || ! config('office_assistant.telegram_chat_id')) {
            return;
        }
        $claimed = DB::transaction(function () use ($ownership) {
            $case = OfficeAssistantCase::find($this->caseId);
            $thread = $case?->thread()->lockForUpdate()->first();
            $case = OfficeAssistantCase::lockForUpdate()->find($this->caseId);
            if (! $case || ! $thread || ! $ownership->owned($case, $thread) || $case->telegram_attempted_at || app(AssistantConversationGuard::class)->inspect($thread)) {
                return null;
            }
            // At most one attempt. A timeout is uncertain: never retry a potentially delivered notification.
            $case->update(['telegram_attempted_at' => now(), 'telegram_result' => 'attempted']);

            return $case;
        });
        if (! $claimed) {
            return;
        }
        try {
            $url = htmlspecialchars(url('/admin/crm-mail-threads/'.$claimed->mail_thread_id), ENT_QUOTES, 'UTF-8');
            $result = $telegram->sendMessage(config('office_assistant.telegram_chat_id'), 'Виртуальный ассистент взял заявку №'.$claimed->mail_thread_id.' в работу'."\n".'<a href="'.$url.'">Открыть заявку в CRM</a>', ['parse_mode' => 'HTML', 'disable_web_page_preview' => true]);
            $claimed->update(['telegram_result' => ($result['ok'] ?? false) ? 'sent' : 'unconfirmed', 'telegram_sent_at' => ($result['ok'] ?? false) ? now() : null]);
        } catch (\Throwable) {
            $claimed->update(['telegram_result' => 'uncertain']);
        }
    }
}
