<?php

namespace App\Services\DotReview;

use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantDescriptionRequest;
use App\Services\OfficeAssistant\AssistantInput;
use App\Services\OfficeAssistant\CurrentMailText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DotContext
{
    /** Exact stored links only. Similar names, phones or subjects never add a thread here. */
    public function threadIds(DotReviewTask $task, User $actor): array
    {
        $actor = $actor->fresh();
        $case = OfficeAssistantCase::where('mail_thread_id', $task->thread_id)->first();
        $draftIds = $case?->drafts()->where('kind', 'supplier_request')->whereNotNull('mail_thread_id')->pluck('mail_thread_id')->all() ?? [];
        $children = CrmMailThread::where('source_thread_id', $task->thread_id)
            ->pluck('id')->all();

        return CrmMailThread::visibleTo($actor)->whereIn('id', array_unique([$task->thread_id, ...$draftIds, ...$children]))
            ->get()->filter(fn ($t) => app(DotReview::class)->allowed($t, requireOpen: false))->modelKeys();
    }

    private function documents(CrmMailMessage $message): array
    {
        $documents = [];
        foreach (array_slice($message->metadata['attachments'] ?? [], 0, 5) as $file) {
            $name = (string) ($file['name'] ?? 'Вложение');
            $ext = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ext, ['docx', 'pdf', 'xls', 'xlsx', 'txt', 'csv'], true)) {
                $documents[] = ['name' => $name, 'role' => 'manual_view', 'text' => '', 'note' => 'Откройте изображение или документ в штатном просмотре; текст не извлечён.'];

                continue;
            }
            try {
                $copy = clone $message;
                $copy->metadata = ['attachments' => [$file]];
                $sources = app(AssistantInput::class)->sources($copy, currentTextOnly: true);
                $description = app(AssistantDescriptionRequest::class)->analyse($sources);
                $documents[] = ['name' => $name, 'role' => $description['documents'][0]['role'] ?? 'specification_requires_review',
                    'text' => $sources['attachments'][0]['text'] ?? '', 'note' => null];
            } catch (\Throwable) {
                $documents[] = ['name' => $name, 'role' => 'manual_view', 'text' => '', 'note' => 'Текст этого вложения недоступен. Проверьте его в штатном просмотре; данные не выдуманы.'];
            }
        }

        return $documents;
    }

    public function read(DotReviewTask $task, User $actor): array
    {
        $actor = $actor->fresh();
        abort_unless(app(DotReview::class)->canAccess($task, $actor), 403);
        $task = $task->fresh(['message', 'thread', 'sourceThread']);
        $ids = $this->threadIds($task, $actor);
        $linked = app(DotMailLinks::class)->messages($task->thread_id, $actor);
        $messages = CrmMailMessage::visibleTo($actor)->where(fn ($q) => $q->whereIn('thread_id', $ids)->orWhereIn('id', [...$linked->pluck('id')->all(), $task->message_id]))->reorder()->orderBy('id')->get();
        $references = [];
        foreach ($messages as $m) {
            $references['message:'.$m->id] = ['label' => 'Письмо №'.$m->id,
                'url' => url('/admin/crm-mail-threads/'.$m->thread_id).'#message-'.$m->id];
        }
        foreach ($ids as $id) {
            $thread = CrmMailThread::find($id);
            foreach ($thread->commercialDocuments as $doc) {
                $references['document:'.$doc->id] = ['label' => 'Документ №'.$doc->number, 'url' => url('/admin/commercial-documents/'.$doc->id)];
            }
            if ($thread->order_id) {
                $references['order:'.$thread->order_id] = ['label' => 'Связанный заказ №'.$thread->order_id, 'url' => url('/admin/orders/'.$thread->order_id)];
            }
            if ($thread->product_id) {
                $references['product:'.$thread->product_id] = ['label' => 'Товар №'.$thread->product_id, 'url' => url('/admin/products/'.$thread->product_id)];
            }
        }
        // Filename overlap is only a candidate, never a relationship or an availability confirmation.
        $documents = $this->documents($task->message);
        $technicalDocuments = collect($documents)->whereNotIn('role', ['buyer_details', 'manual_view']);
        $technicalNames = $technicalDocuments->pluck('name')->all();
        $technicalText = app(CurrentMailText::class)->extract($task->message)['new_text']."\n".$technicalDocuments->pluck('text')->implode("\n");
        $stems = array_values(array_filter(['фланц', 'клапан', 'затвор', 'насос', 'реле', 'котёл', 'котел'],
            fn ($stem) => mb_stripos($technicalText, $stem) !== false));
        $candidates = collect();
        if ($technicalNames || $stems) {
            $candidates = CrmMailMessage::visibleTo($actor)->where('direction', 'outgoing')->whereNotNull('sent_at')
                ->whereNotIn('thread_id', $ids)->whereIn('mailbox_id', DotReviewConnection::settings()->mailbox_ids)
                ->where('sent_at', '>=', $task->message->received_at)->reorder()->latest('id')->limit(100)->get()
                ->filter(function ($m) use ($technicalNames, $stems, $messages): bool {
                    if ($messages->contains('id', $m->id) || ($m->metadata['dot_deal_link']['thread_id'] ?? null)) {
                        return false;
                    }
                    if (array_intersect($technicalNames, array_column($m->metadata['attachments'] ?? [], 'name'))) {
                        return true;
                    }
                    $text = app(CurrentMailText::class)->extract($m)['new_text'];

                    return (bool) array_filter($stems, fn ($stem) => mb_stripos($text, $stem) !== false);
                })
                ->take(10)->values();
            foreach ($candidates as $candidate) {
                $references['candidate_message:'.$candidate->id] = ['label' => 'Кандидат: отправленное письмо №'.$candidate->id.' (связь не подтверждена)',
                    'url' => url('/admin/crm-mail-threads/'.$candidate->thread_id).'#message-'.$candidate->id];
            }
        }
        $version = hash('sha256', json_encode([
            $messages->map(fn ($m) => [$m->id, $m->thread_id, $m->direction, $m->getRawOriginal('updated_at'),
                hash('sha256', (string) $m->text_body.(string) $m->html_body.json_encode($m->metadata))])->all(),
            array_keys($references),
            $candidates->map(fn ($m) => [$m->id, hash('sha256', (string) $m->text_body.(string) $m->html_body.json_encode($m->metadata))])->all(),
        ]));
        $latest = $messages->where('direction', 'incoming')->max('id') ?? $task->message_id;
        $newer = DotReviewTask::where('thread_id', $task->thread_id)->where('message_id', '>', $task->message_id)->exists();

        return [
            'task' => $task, 'messages' => $messages, 'documents' => $documents, 'candidates' => $candidates, 'source' => $task->message,
            'new_text' => app(CurrentMailText::class)->extract($task->message)['new_text'],
            'references' => $references, 'version' => $version,
            'stale' => $newer || $latest > $task->message_id,
            'onec_note' => 'Пустой результат в доступном срезе 1С не доказывает отсутствие заказа или счёта. Совпадения по реквизитам — кандидаты, пока связь не подтверждена.',
        ];
    }

    /** A manager confirms one outgoing message; mixed supplier threads stay independent. */
    public function linkCorrespondence(DotReviewTask $task, User $actor, int $messageId, string $expectedVersion): void
    {
        $actor = $actor->fresh();
        abort_unless(DotReviewConnection::settings()->enabled && app(DotReview::class)->canAccess($task, $actor), 403);
        DB::transaction(function () use ($task, $actor, $messageId, $expectedVersion): void {
            $root = CrmMailThread::lockForUpdate()->findOrFail($task->thread_id);
            $context = $this->read($task->fresh(), $actor);
            if ($context['stale'] || ! hash_equals($context['version'], $expectedVersion)
                || ! $context['candidates']->contains('id', $messageId)) {
                throw ValidationException::withMessages(['message_id' => 'Источники изменились или письмо не является доступным кандидатом. Откройте задание заново.']);
            }
            $message = CrmMailMessage::lockForUpdate()->findOrFail($messageId);
            $branch = CrmMailThread::visibleTo($actor)->lockForUpdate()->findOrFail($message->thread_id);
            if (! app(DotReview::class)->allowed($root) || ! app(DotReview::class)->allowed($branch)
                || app(DotReview::class)->excluded($message) || $branch->id === $root->id
                || $root->source_thread_id || $branch->source_thread_id || ($message->metadata['dot_deal_link']['thread_id'] ?? null)) {
                throw ValidationException::withMessages(['message_id' => 'Письмо или ветка уже связаны с другим делом. Существующую связь нельзя перезаписать.']);
            }
            $metadata = $message->metadata ?? [];
            $metadata['dot_deal_link'] = ['thread_id' => $root->id, 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String()];
            $message->update(['metadata' => $metadata]);
        });
    }

    public function save(DotReviewTask $task, User $actor, array $data, string $expectedVersion): DotReviewTask
    {
        $actor = $actor->fresh();
        abort_unless(DotReviewConnection::settings()->enabled, 403);
        abort_unless(app(DotReview::class)->canAccess($task, $actor), 403);
        $data = Validator::make($data, [
            'request' => ['required', 'string', 'max:6000'], 'already_done' => ['required', 'string', 'max:6000'],
            'confirmed' => ['required', 'string', 'max:6000'], 'recommendation' => ['required', 'string', 'max:6000'],
            'next_message' => ['required', 'string', 'max:6000'],
            'references' => ['required', 'array', 'min:1', 'max:30'], 'references.*' => ['required', 'string', 'distinct'],
        ])->validate();

        return DB::transaction(function () use ($task, $actor, $data, $expectedVersion): DotReviewTask {
            CrmMailThread::whereKey($task->thread_id)->lockForUpdate()->firstOrFail();
            $task = DotReviewTask::lockForUpdate()->findOrFail($task->id);
            abort_unless(app(DotReview::class)->canAccess($task, $actor), 403);
            if ($task->state === 'ready') {
                // A delivered signal can be repeated; the saved recommendation is immutable for that letter.
                if ($task->result === $data) {
                    return $task;
                }
                throw ValidationException::withMessages(['request' => 'Рекомендация по этому письму уже сохранена. Повторный сигнал не создаёт новую.']);
            }
            abort_unless(app(DotReview::class)->allowed($task->thread) && app(DotReview::class)->allowed($task->sourceThread), 403);
            $context = $this->read($task, $actor);
            if ($context['stale'] || ! hash_equals($context['version'], $expectedVersion)) {
                throw ValidationException::withMessages(['request' => 'Появилось новое письмо или изменились источники. Старый результат не сохранён; откройте актуальное задание.']);
            }
            if (array_diff($data['references'], array_keys($context['references']))) {
                throw ValidationException::withMessages(['references' => 'Источник недоступен или не связан с этой карточкой. Нельзя подставить чужое дело.']);
            }
            $task->update(['result' => $data, 'state' => 'ready', 'ready_at' => now(),
                'prepared_by' => $actor->id, 'result_context_hash' => $context['version']]);
            DotReviewConnection::whereKey(1)->update(['last_result_at' => now()]);

            return $task;
        });
    }
}
