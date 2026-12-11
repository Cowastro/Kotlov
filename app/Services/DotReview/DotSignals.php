<?php

namespace App\Services\DotReview;

use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\User;
use App\Services\TelegramApi;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DotSignals
{
    public function text(DotReviewTask $task): string
    {
        return 'KOTLOV_DOT_V1 '.$task->event_type.' '.$task->code()."\n".$task->cardUrl();
    }

    public function send(int $taskId): bool
    {
        $pending = DotReviewTask::find($taskId);
        if ($pending?->message) {
            app(DotMailControl::class)->ensure($pending->message);
        }
        $claimed = DB::transaction(function () use ($taskId): ?DotReviewTask {
            $task = DotReviewTask::lockForUpdate()->find($taskId);
            $settings = DotReviewConnection::settings();
            if (! $task || ! $settings->enabled || $task->state === 'ready'
                || ! in_array($task->signal_state, ['pending', 'failed'], true)
                || ($task->signal_attempts >= 5)
                || ($task->signal_attempted_at && $task->signal_attempted_at->gt(now()->subMinute()))) {
                return null;
            }
            $tokenId = strstr((string) config('services.telegram.bot_token'), ':', true);
            if (! $settings->telegram_chat_id || $settings->telegram_chat_id !== (string) config('services.telegram.mail_chat_id')
                || $settings->telegram_bot_id !== (string) $tokenId) {
                $task->update(['signal_error' => 'Транспорт изменился. Подтвердите текущего бота и группу в настройках.']);

                return null;
            }
            $review = app(DotReview::class);
            if (! $task->message || $task->message->thread_id !== $task->source_thread_id
                || ! $review->allowed($task->thread) || ! $review->allowed($task->sourceThread) || $review->excluded($task->message)) {
                return null;
            }
            $task->update(['signal_state' => 'sending', 'signal_attempted_at' => now(),
                'signal_attempts' => $task->signal_attempts + 1, 'signal_error' => null]);

            return $task;
        });
        if (! $claimed) {
            return false;
        }
        try {
            $settings = DotReviewConnection::settings();
            if (! $settings->enabled) {
                $claimed->update(['signal_state' => 'pending']);

                return false;
            }
            $response = app(TelegramApi::class)->sendMessage($settings->telegram_chat_id, $this->text($claimed),
                ['parse_mode' => 'HTML', 'disable_web_page_preview' => true]);
            $ok = ($response['ok'] ?? false) === true;
            $claimed->update(['signal_state' => $ok ? 'accepted' : 'failed',
                'signal_sent_at' => $ok ? now() : null,
                'telegram_message_id' => $ok ? (string) ($response['result']['message_id'] ?? '') : null,
                'signal_error' => $ok ? null : 'Telegram отклонил сигнал; задание остаётся в CRM.']);
            DotReviewConnection::whereKey(1)->update($ok ? ['last_signal_at' => now(), 'last_error' => null]
                : ['last_error' => 'telegram_rejected']);

            return $ok;
        } catch (Throwable) {
            $claimed->update(['signal_state' => 'uncertain', 'signal_error' => 'Исход доставки не подтверждён. Можно повторить сигнал с тем же ID; задача не выполнена.']);
            DotReviewConnection::whereKey(1)->update(['last_error' => 'telegram_delivery_unknown']);

            return false;
        }
    }

    public function retry(DotReviewTask $task, User $actor): void
    {
        abort_unless(app(DotReview::class)->canAccess($task, $actor), 403);
        DB::transaction(function () use ($task): void {
            $task = DotReviewTask::lockForUpdate()->findOrFail($task->id);
            if ($task->state !== 'ready' && $task->signal_state !== 'sending') {
                $task->update(['signal_state' => 'pending', 'signal_attempts' => 0,
                    'signal_attempted_at' => null, 'signal_error' => null]);
            }
        });
    }

    public function tick(int $limit = 10): int
    {
        if (! DotReviewConnection::settings()->enabled) {
            return 0;
        }
        app(DotReview::class)->captureMissing();
        DotReviewTask::where('signal_state', 'sending')->where('signal_attempted_at', '<', now()->subMinutes(5))
            ->update(['signal_state' => 'uncertain', 'signal_error' => 'Отправка была прервана; доставка неизвестна. Повторите сигнал вручную.']);
        $sent = 0;
        foreach (DotReviewTask::where('state', 'waiting')->whereIn('signal_state', ['pending', 'failed'])->where('signal_attempts', '<', 5)
            ->where(fn ($q) => $q->whereNull('signal_attempted_at')->orWhere('signal_attempted_at', '<=', now()->subMinute()))
            ->orderBy('id')->limit(min(10, max(1, $limit)))->pluck('id') as $id) {
            $sent += (int) $this->send((int) $id);
        }

        return $sent;
    }
}
