<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MeaningReplyReview
{
    public function approve(int $assessmentId, User $actor, bool $signAsSelf = false): CrmMailThread
    {
        return DB::transaction(function () use ($assessmentId, $actor, $signAsSelf) {
            $a = CrmMailAssessment::findOrFail($assessmentId);
            $source = CrmMailThread::lockForUpdate()->findOrFail($a->thread_id);
            $a = CrmMailAssessment::lockForUpdate()->findOrFail($a->id);
            $this->access($a, $source, $actor);
            $p = $a->payload;
            if ($p['pilot_entry_id'] ?? null) {
                throw new RuntimeException('Пилот: только внутренний черновик, отправка запрещена.');
            }
            $reply = $p['reply_draft'] ?? null;
            if (! $reply || ! filter_var($reply['recipient'], FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Нет согласованного получателя и черновика ответа.');
            }
            if (isset($p['mail_draft_thread_id'])) {
                return CrmMailThread::findOrFail($p['mail_draft_thread_id']);
            }
            $mail = CrmMailThread::create(['mailbox_id' => $source->mailbox_id, 'source_thread_id' => $source->id, 'thread_key' => hash('sha256', 'meaning-reply:'.$a->id), 'participant_email' => $reply['recipient'], 'subject' => $reply['subject'], 'status' => 'draft', 'assigned_user_id' => $actor->id]);
            CrmMailMessage::create(['thread_id' => $mail->id, 'mailbox_id' => $source->mailbox_id, 'direction' => 'draft', 'from_email' => $source->mailbox->email, 'to' => [['email' => $reply['recipient']]], 'subject' => $reply['subject'], 'text_body' => $reply['body'], 'metadata' => ['source' => 'office_assistant', 'assessment_id' => $a->id, 'prepared_by' => 'ai_order_manager', 'approved_by' => $actor->id, 'sign_as_self' => $signAsSelf, 'signature_name' => $signAsSelf ? $actor->crmSignatureName() : $reply['signature']]]);
            $p['mail_draft_thread_id'] = $mail->id;
            $p['reply_draft']['approved_by'] = $actor->id;
            $a->update(['payload' => $p, 'approved_by' => $actor->id, 'approved_at' => now()]);

            return $mail;
        }, 3);
    }

    public function assertSendable(CrmMailMessage $message, User $actor): void
    {
        $a = CrmMailAssessment::findOrFail($message->metadata['assessment_id']);
        $source = CrmMailThread::findOrFail($a->thread_id);
        $this->access($a, $source, $actor);
        $p = $a->payload;
        if (! $a->approved_at || ($p['mail_draft_thread_id'] ?? null) !== $message->thread_id || $message->text_body !== ($p['reply_draft']['body'] ?? null) || $message->subject !== $p['reply_draft']['subject'] || collect($message->to)->pluck('email')->all() !== [$p['reply_draft']['recipient']] || filled($message->cc)) {
            throw new RuntimeException('Черновик изменён после проверки. Нужно новое утверждение.');
        }
    }

    private function access(CrmMailAssessment $a, CrmMailThread $source, User $actor): void
    {
        $latest = $source->messages()->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->value('id');
        if (! config('mail_intent.enabled') || ! $actor->fresh()->is_active || ! $actor->isManager() || ! $source->mailbox?->isVisibleTo($actor) || ! app(AssistantOwnership::class)->isOpen($source) || ($source->assigned_user_id && (int) $source->assigned_user_id !== (int) $actor->id) || (int) $latest !== (int) $a->message_id || app(AssistantConversationGuard::class)->inspect($source)) {
            throw new RuntimeException('Карточка, владелец или переписка изменились. Нужна проверка актуального письма.');
        }
    }
}
