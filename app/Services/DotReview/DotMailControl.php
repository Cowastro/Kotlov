<?php

namespace App\Services\DotReview;

use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\User;
use App\Services\OfficeAssistant\CurrentMailText;
use App\Services\OfficeAssistant\MailMeaning;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/** A durable, assigned CRM fallback. It never sends mail, SMS or a second Telegram signal. */
final class DotMailControl
{
    public function ensure(CrmMailMessage $message): bool
    {
        $review = app(DotReview::class);
        if (! $review->suppressesLegacy($message) || $message->direction !== 'incoming'
            || ! $message->thread || ! $review->allowed($message->thread)) {
            return false;
        }
        $task = DotReviewTask::where('message_id', $message->id)->first();
        if ($task && ($task->state === 'ready' || $task->signal_state === 'accepted')) {
            return false;
        }
        $history = $message->thread->messages()->where('id', '<', $message->id)->reorder()->latest('id')->limit(20)->get()
            ->map(fn ($m) => ['id' => $m->id, 'direction' => $m->direction, 'text' => app(CurrentMailText::class)->extract($m)['new_text']])->all();
        try {
            $meaning = app(MailMeaning::class)->inspect($message, $history ?: [['id' => 0, 'direction' => 'context', 'text' => '']]);
            if (! $meaning['action_required']) {
                return false;
            }
        } catch (\Throwable) {
            // A parser failure needs a human, never a body preview in Telegram.
        }

        return DB::transaction(function () use ($message): bool {
            $message = CrmMailMessage::lockForUpdate()->findOrFail($message->id);
            $currentTask = DotReviewTask::where('message_id', $message->id)->first();
            if ($currentTask && ($currentTask->state === 'ready' || $currentTask->signal_state === 'accepted')) {
                return false;
            }
            $settings = DotReviewConnection::settings();
            $owner = User::find($message->thread->assigned_user_id);
            $controller = User::find($settings->updated_by);
            $target = $owner?->is_active && $owner->isManager() ? $owner
                : ($controller?->is_active && $controller->isManager() ? $controller
                    : User::where('is_active', true)->where('role', 'admin')->whereNull('service_key')->orderBy('id')->first());
            if (! $target || ! app(DotReview::class)->allowed($message->thread)
                || ! CrmMailThread::visibleTo($target)->whereKey($message->thread_id)->exists()) {
                DotReviewConnection::whereKey(1)->update(['last_error' => 'manual_control_recipient_missing']);
                Log::critical('dot_manual_control_recipient_missing', ['message_id' => $message->id]);

                return false;
            }
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'kotlov:dot-mail-control:'.$message->id)->toString();
            $due = now()->addMinutes(15);
            $url = url('/admin/crm-mail-threads/'.$message->thread_id).'#message-'.$message->id;
            $data = Notification::make()->title('Резервный контроль · письмо №'.$message->id)
                ->body('Проверьте письмо в CRM. Контроль до '.$due->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i').' (Минск). Получение сигнала не означает готовность разбора.')
                ->warning()->actions([Action::make('open')->label('Открыть письмо в CRM')->url($url)])->getDatabaseMessage();
            $data['dot_mail_control'] = ['message_id' => $message->id, 'thread_id' => $message->thread_id,
                'controller_id' => $target->id, 'due_at' => $due->toIso8601String()];
            $notice = DatabaseNotification::firstOrCreate(['id' => $id], ['type' => \Filament\Notifications\DatabaseNotification::class,
                'notifiable_type' => $target->getMorphClass(), 'notifiable_id' => $target->id, 'data' => $data]);

            if ((int) $notice->notifiable_id !== $target->id) {
                $data = $notice->data;
                $data['dot_mail_control']['controller_id'] = $target->id;
                $notice->update(['notifiable_id' => $target->id, 'data' => $data, 'read_at' => null]);
            }

            return true;
        });
    }
}
