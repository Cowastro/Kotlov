<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailThread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Explicit read-only invocation. Never enters pilot scope, workflow, claim or record/apply. */
final class AssistantSelectedPreview
{
    public function run(array $threadIds, string $since, int $actorId): array
    {
        if (! $threadIds || count($threadIds) > FiveMessagePilot::LIMIT || count(array_unique($threadIds)) !== count($threadIds)
            || collect($threadIds)->contains(fn ($id) => ! preg_match('/^[1-9]\d*$/D', (string) $id))) {
            throw new RuntimeException('Укажите от 1 до 5 разных явных --thread=ID. Выборки очереди нет.');
        }
        if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $since)) {
            throw new RuntimeException('--since требует ISO 8601 с часовым поясом, например 2026-12-09T15:00:00+03:00.');
        }
        try {
            $boundary = CarbonImmutable::parse($since);
        } catch (\Throwable) {
            throw new RuntimeException('Некорректная дата --since.');
        }
        if ($boundary->format('Y-m-d\\TH:i:sP') !== str_replace('Z', '+00:00', $since)) {
            throw new RuntimeException('Дата --since содержит неверный день или время.');
        }
        if ($boundary->isFuture() || $boundary->lt(now()->subDay())) {
            throw new RuntimeException('Граница должна быть в последних 24 часах, не в будущем.');
        }
        $actor = User::find($actorId);
        if (! $actor?->is_active || ! $actor->isManager()) {
            throw new RuntimeException('Нужен подтверждённый ID действующего менеджера.');
        }
        if (! in_array(DB::table('office_assistant_controls')->where('id', 1)->value('paused'), [true, 1, '1'], true)) {
            throw new RuntimeException('Предпросмотр требует сохранённой общей паузы.');
        }

        // Fail closed on any accidental write added to a reused helper in the future.
        $guard = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$guard) {
            if ($guard && ! preg_match('/^\s*(?:select\b|show\b|pragma\s+(?:table_info|table_xinfo)\b)/i', $sql)) {
                throw new RuntimeException('Предпросмотр остановлен: попытка записи запрещена.');
            }
        });
        $originalHttp = Http::getFacadeRoot();
        Http::swap((clone $originalHttp)->preventStrayRequests());
        try {
            $items = [];
            foreach ($threadIds as $id) {
                $items[] = $this->one((int) $id, $boundary, $actor);
            }

            return ['mode' => 'selected_preview', 'read_only' => true, 'network' => false, 'assignment' => false,
                'since' => $boundary->toIso8601String(), 'thread_ids' => array_map('intval', $threadIds),
                'limit' => FiveMessagePilot::LIMIT, 'checked_at' => now()->toIso8601String(), 'items' => $items,
                'note' => 'Черновики выведены только здесь. В CRM ничего не сохранено; счётчик пилота и общая пауза не менялись.'];
        } finally {
            $guard = false;
            Http::swap($originalHttp);
        }
    }

    private function one(int $id, CarbonImmutable $boundary, User $actor): array
    {
        $row = ['thread_id' => $id, 'url' => '/admin/crm-mail-threads/'.$id, 'state' => 'skipped', 'reason' => null, 'draft' => null];
        $thread = CrmMailThread::visibleTo($actor)->find($id);
        $box = $thread?->mailbox;
        if (! $thread || ! $box?->is_enabled || $box->isPersonal() || $box->isServiceMailbox()
            || ! in_array((int) $box->id, config('office_assistant.mailbox_ids', []), true)) {
            return array_replace($row, ['reason' => 'Карточка недоступна или ящик не входит в разрешённые общие.']);
        }
        $ownership = app(AssistantOwnership::class);
        if (! $ownership->isOpen($thread)) {
            return array_replace($row, ['reason' => 'Карточка закрыта или завершена.']);
        }
        $assistantId = User::where('service_key', AssistantOwnership::SERVICE_KEY)->value('id');
        if ($thread->assigned_user_id && (int) $thread->assigned_user_id !== (int) $assistantId
            && (int) $thread->assigned_user_id !== (int) config('office_assistant.former_manager_id')) {
            return array_replace($row, ['reason' => 'Заявку ведёт сотрудник. Предпросмотр ассистента пропущен.']);
        }
        if ($block = app(AssistantConversationGuard::class)->inspect($thread)) {
            return array_replace($row, ['reason' => $block['reason'], 'conversation_evidence' => $block]);
        }
        if ($thread->order_id || $thread->supplier_order_request_id || $thread->commercialDocuments()->exists()) {
            return array_replace($row, ['reason' => 'В карточке уже есть заказ, запрос поставщику или коммерческий документ.']);
        }
        $message = $thread->messages()->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->first();
        if (! $message || ! $message->received_at || $message->received_at->lt($boundary) || $message->received_at->isFuture()
            || $message->created_at->lt($boundary) || ($message->metadata['closed_prior_to_ingest'] ?? false)) {
            return array_replace($row, ['reason' => 'Нет свежего входящего после заданной границы. Старая очередь не разбирается.']);
        }
        $row['message_id'] = $message->id;
        $row['source'] = ['received_at' => $message->received_at->toIso8601String(),
            'attachment_names' => array_values(array_map(fn ($file) => $file['name'] ?? 'Без имени', $message->metadata['attachments'] ?? []))];
        $meaning = app(MailMeaning::class)->inspect($message);
        if ($meaning['category'] !== 'customer_request') {
            return array_replace($row, ['reason' => $meaning['summary'], 'next_step' => $meaning['next_step'], 'question' => $meaning['question']]);
        }
        $review = app(AssistantIntakeReview::class)->inspect($message, allowPublicSearch: false, actor: $actor, meaning: $meaning);
        // No persistence: if a human claimed the thread while files were read, discard the proposal.
        $current = $thread->fresh();
        if (! $ownership->isOpen($current) || $current->assigned_user_id !== $thread->assigned_user_id
            || ! $message->isLatestInThread() || app(AssistantConversationGuard::class)->inspect($current)) {
            return array_replace($row, ['reason' => 'Карточка или переписка изменилась во время предпросмотра. Обновите данные.']);
        }
        $review['onec']['absence_proven'] = false;
        $review['onec']['note'] = 'Совпадения проверяются только в доступном сохранённом срезе 1С. Пустой результат не означает, что заказа или счёта нет.';

        return array_replace($row, ['state' => $review['blocked'] ? 'needs_document_review' : 'preview', 'reason' => $review['blocked'] ? $review['question'] : null,
            'question' => $review['question'], 'draft' => $review['draft'], 'review' => $review, 'meaning_evidence' => $meaning['evidence'],
            'input_hash' => hash('sha256', json_encode([$message->id, $message->text_body, $message->html_body, $message->metadata]))]);
    }
}
