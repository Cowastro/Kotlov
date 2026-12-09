<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class AssistantDraftGuard
{
    public function assertSendable(CrmMailThread $mail, CrmMailMessage $message, User $actor): void
    {
        if (app(AssistantPilotScope::class)->active()) {
            throw new RuntimeException('Пилот: отправка запрещена.');
        }
        if ($message->metadata['assessment_id'] ?? null) {
            app(MeaningReplyReview::class)->assertSendable($message, $actor);
        }
        if (! Schema::hasTable('office_assistant_drafts')) {
            return;
        }
        $draft = OfficeAssistantDraft::where('mail_thread_id', $mail->id)->first();
        if ($draft && ($draft->payload['pilot_entry_id'] ?? null)) {
            throw new RuntimeException('Пилот: отправка запрещена.');
        }
        if (! $draft) {
            return;
        }
        DB::transaction(function () use ($draft, $message, $actor) {
            $case = OfficeAssistantCase::findOrFail($draft->case_id);
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($case->id);
            $draft = OfficeAssistantDraft::lockForUpdate()->findOrFail($draft->id);
            if (! $actor->is_active || ! $actor->isManager() || ! $thread->mailbox?->isVisibleTo($actor) || ! app(AssistantOwnership::class)->owned($case, $thread) || $draft->state !== 'mail_draft' || $draft->version !== $case->version || ! $draft->approved_by) {
                throw new RuntimeException('Черновик устарел, заявка передана сотруднику или ассистент остановлен. Нужна повторная проверка.');
            }
            if ($blocked = app(AssistantConversationGuard::class)->inspect($thread)) {
                throw new RuntimeException($blocked['reason']);
            }
            if ($draft->kind === 'supplier_request' && ($message->attachments_count || ! empty($message->metadata['attachments']))) {
                throw new RuntimeException('Вложения запроса поставщику не согласованы: реквизиты клиента и файлы других поставщиков запрещены.');
            }
            if ($draft->kind === 'customer_mail' && isset($case->payload['selected_supplier_draft_ids']) && ! app(SupplierOfferCoverage::class)->evaluate($case, $case->payload)['ready']) {
                throw new RuntimeException('Выбранное предложение изменилось. Нужна повторная проверка комплекта.');
            }
            $p = $draft->payload;
            $to = collect($message->to ?? [])->pluck('email')->all();
            if ($to !== [$p['recipient']] || filled($message->cc) || trim((string) $message->text_body) !== trim($p['body']) || $message->subject !== $p['subject']) {
                throw new RuntimeException('Содержимое или адресаты изменены после проверки. Подготовьте новую согласованную версию.');
            }
        });
    }
}
