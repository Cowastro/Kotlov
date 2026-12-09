<?php

namespace App\Services\OfficeAssistant;

use App\Jobs\OfficeAssistant\ProcessAssistantMessage;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class AssistantWorkflow
{
    public function __construct(private AssistantOwnership $ownership, private AssistantInput $input, private AssistantCatalog $catalog) {}

    public function message(int $messageId): void
    {
        $pilot = app(AssistantPilotScope::class);
        if (($pilot->active() && ! $pilot->message($messageId)) || (! $this->ownership->running() && ! $pilot->message($messageId))) {
            return;
        }
        // Only identifiers are read before mailbox/ownership policy. Personal bodies never enter the assistant.
        $header = DB::table('crm_mail_messages')->where('id', $messageId)->first(['id', 'thread_id', 'mailbox_id', 'direction']);
        if (! $header || ! in_array($header->direction, ['incoming', 'outgoing'], true)) {
            return;
        }
        $source = CrmMailThread::withTrashed()->find($header->thread_id);
        if (! $source || ! $this->ownership->enabledFor($source)) {
            return;
        }
        $supplierDraft = OfficeAssistantDraft::where('mail_thread_id', $header->thread_id)->where('kind', 'supplier_request')->exists();
        $linkedPolicy = OfficeAssistantDraft::where('mail_thread_id', $header->thread_id)->first();
        if ($linkedPolicy && (! $linkedPolicy->officeCase || ! $this->ownership->owned($linkedPolicy->officeCase, $linkedPolicy->officeCase->thread))) {
            return;
        }
        $assistantId = User::where('service_key', AssistantOwnership::SERVICE_KEY)->value('id');
        if (! $linkedPolicy && $source->assigned_user_id && ! in_array((int) $source->assigned_user_id, [(int) $assistantId, (int) config('office_assistant.former_manager_id')], true)) {
            return;
        }
        if ($header->direction === 'incoming' && ! $supplierDraft) {
            $candidate = CrmMailMessage::select(['id', 'thread_id', 'mailbox_id', 'from_email', 'in_reply_to', 'subject', 'metadata'])->findOrFail($messageId);
            if (($candidate->metadata['supplier_link_review']['candidate_thread_ids'] ?? []) || app(SupplierReplyLink::class)->inspect($candidate)['candidate_thread_ids']) {
                return; // Unlinked/ambiguous supplier replies stay visible for manual association, never a new claimed case.
            }
        }
        if ((config('mail_intent.enabled') || $pilot->active()) && $header->direction === 'incoming') {
            if (! $this->ownership->isOpen($source)) {
                return;
            }
            $assessment = app(MailMeaning::class)->record(CrmMailMessage::findOrFail($messageId), previewOnly: $pilot->active());
            if (! $supplierDraft && ! in_array($assessment->category, ['customer_request', 'supplier_reply'], true)) {
                return;
            }
        }
        $linked = OfficeAssistantDraft::where('mail_thread_id', $header->thread_id)->first();
        if ($linked) {
            $case = $linked->officeCase;
            if (! $case || ! $this->ownership->owned($case, $case->thread) || app(AssistantConversationGuard::class)->inspect($case->thread)) {
                return;
            }
            $message = CrmMailMessage::findOrFail($messageId);
            if ($linked->kind === 'supplier_request') {
                $this->supplierMessage($linked, $message);
            } elseif ($message->direction === 'incoming') {
                $this->prepare($linked->case_id, $message);
            } elseif ($linked->kind === 'customer_mail' && $message->message_id && $message->sent_at) {
                DB::transaction(function () use ($linked, $message) {
                    $case = OfficeAssistantCase::findOrFail($linked->case_id);
                    $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
                    $case = OfficeAssistantCase::lockForUpdate()->findOrFail($case->id);
                    $draft = OfficeAssistantDraft::lockForUpdate()->findOrFail($linked->id);
                    if (! $this->ownership->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread) || $draft->version !== $case->version || $draft->state !== 'mail_draft') {
                        return;
                    }
                    $draft->update(['state' => 'sent']);
                    $case->update(['state' => 'waiting_customer', 'next_control_at' => now()->addDay()]);
                    DB::table('crm_mail_threads')->where('id', $thread->id)->where('assigned_user_id', $case->assistant_id)->update(['follow_up_note' => 'Ждём клиента', 'next_follow_up_at' => now()->addDay(), 'updated_at' => now()]);
                    $this->event($case, 'customer-sent:'.$draft->id, 'customer_mail_sent', ['draft_id' => $draft->id, 'message_id' => $message->id], $message->sent_by_user_id);
                });
            }

            return;
        }
        if ($header->direction !== 'incoming') {
            return;
        }
        $priorCase = OfficeAssistantCase::where('mail_thread_id', $header->thread_id)->first();
        if ($priorCase && ($priorCase->processed_message_id ?? 0) >= $messageId) {
            return;
        }
        $intake = app(AssistantIntakeReview::class);
        if ($intake->enabled()) {
            $owner = $source->fresh()->assigned_user_id;
            $assistantId = User::where('service_key', AssistantOwnership::SERVICE_KEY)->value('id');
            if ($owner && (int) $owner !== (int) $assistantId && (int) $owner !== (int) config('office_assistant.former_manager_id')) {
                return;
            }
        }
        $review = $intake->enabled() ? $intake->inspect(CrmMailMessage::findOrFail($messageId)) : null;
        if ($review) {
            $assessment = CrmMailAssessment::where('message_id', $messageId)->firstOrFail();
            $assessment->update(['payload' => array_replace($assessment->payload, ['intake_review' => $review])]);
            if ($review['blocked']) {
                return;
            }
        }
        $case = $this->ownership->claim($header->thread_id, $review['unp'] ?? null);
        if ($case) {
            if ($review) {
                $this->prepareIntake($case->id, CrmMailMessage::findOrFail($messageId), $review);
            } else {
                $this->prepare($case->id, CrmMailMessage::findOrFail($messageId));
            }
        }
    }

    /** Only the existing local five-message trial may enter this draft-only path. */
    private function prepareIntake(int $caseId, CrmMailMessage $message, array $review): void
    {
        DB::transaction(function () use ($caseId, $message, $review) {
            $case = OfficeAssistantCase::findOrFail($caseId);
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($caseId);
            if (! app(AssistantIntakeReview::class)->enabled() || ! $this->mayPrepare($case, $thread, $message, null)
                || ! $message->isLatestInThread() || app(AssistantIntakeReview::class)->existing($thread, $review['unp'])) {
                return;
            }
            $version = $case->processed_message_id ? $case->version + 1 : $case->version;
            $case->drafts()->whereIn('state', ['review', 'mail_draft'])->update(['state' => 'superseded']);
            $case->update(['version' => $version, 'processed_message_id' => $message->id,
                'input_hash' => hash('sha256', $message->text_body ?? ''), 'attempts' => $case->attempts + 1,
                'state' => $review['draft']['kind'] === 'supplier_request' ? 'supplier_review' : 'manager_decision',
                'payload' => ['intake_review' => $review, 'documents' => $review['documents'], 'review_questions' => []],
                'last_error' => null, 'next_control_at' => now()->addDay()]);
            DB::table('crm_mail_threads')->where('id', $thread->id)->where('assigned_user_id', $case->assistant_id)
                ->update(['follow_up_note' => $review['question'], 'next_follow_up_at' => now()->addDay(), 'updated_at' => now()]);
            $this->draft($case, 'intake', $review['draft']['kind'], $review['draft']);
            $this->event($case, 'input:'.$case->id.':'.$message->id, 'intake_prepared', ['message_id' => $message->id, 'version' => $version]);
        }, 3);
    }

    public function start(int $threadId, User $actor): ?OfficeAssistantCase
    {
        $thread = CrmMailThread::find($threadId);
        if (! $actor->is_active || ! $actor->isManager() || ! $thread || ! $thread->mailbox?->isVisibleTo($actor)) {
            throw new RuntimeException('Доступ запрещён.');
        }
        $case = $this->ownership->claim($threadId);
        if ($case) {
            $latest = $thread->messages()->where('direction', 'incoming')->reorder()->latest('id')->first();
            if ($latest) {
                ProcessAssistantMessage::dispatch($latest->id)->onQueue('office-assistant')->afterCommit();
            }
        }

        return $case;
    }

    /** Explicit single-card operation. Normal queue deliveries still skip processed input. */
    public function reanalyseDescription(int $threadId, int $expectedVersion, int $expectedMessageId, User $actor): OfficeAssistantCase
    {
        $eventKey = 'manual-description:'.$threadId.':'.$expectedVersion.':'.$expectedMessageId;
        [$case, $message] = DB::transaction(function () use ($threadId, $expectedVersion, $expectedMessageId, $actor, $eventKey) {
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->find($threadId);
            $case = OfficeAssistantCase::where('mail_thread_id', $threadId)->lockForUpdate()->first();
            if (! $thread || ! $case || ! $this->reanalysisAccess($case, $thread, $actor->fresh())) {
                throw new RuntimeException('Повторный разбор недоступен: проверьте доступ, владельца, состояние заявки и паузу пилота.');
            }
            if ($blocked = app(AssistantConversationGuard::class)->inspect($thread)) {
                throw new RuntimeException($blocked['reason']);
            }
            // A replay of this exact human operation returns its result without touching ownership or drafts.
            if (DB::table('office_assistant_events')->where('event_key', $eventKey)->exists()) {
                return [$case, null];
            }
            if (! $this->manualReviewAvailable($case) || (int) $case->version !== $expectedVersion || (int) $case->processed_message_id !== $expectedMessageId) {
                throw new RuntimeException('Карточка изменилась или уже есть подготовленные документы. Обновите заявку.');
            }
            $latest = $thread->messages()->where('direction', 'incoming')->reorder()->latest('id')->value('id');
            if ((int) $latest !== $expectedMessageId) {
                throw new RuntimeException('Появилось новое письмо. Обновите карточку перед повторным разбором.');
            }

            return [$case, CrmMailMessage::where('thread_id', $threadId)->where('direction', 'incoming')->findOrFail($expectedMessageId)];
        }, 3);
        if ($message) {
            $this->prepare($case->id, $message, ['version' => $expectedVersion, 'actor_id' => $actor->id, 'event_key' => $eventKey]);
            if (! DB::table('office_assistant_events')->where('event_key', $eventKey)->exists()) {
                throw new RuntimeException('Карточка изменилась во время разбора. Результат не сохранён. Обновите заявку.');
            }
        }

        return $case->fresh();
    }

    public function canReanalyseDescription(CrmMailThread $thread, User $actor): bool
    {
        $case = OfficeAssistantCase::where('mail_thread_id', $thread->id)->first();

        return $case && $this->reanalysisAccess($case, $thread, $actor) && $this->manualReviewAvailable($case)
            && ! app(AssistantConversationGuard::class)->inspect($thread);
    }

    private function reanalysisAccess(OfficeAssistantCase $case, CrmMailThread $thread, ?User $actor): bool
    {
        return $actor?->is_active && $actor->isManager() && $thread->mailbox?->isVisibleTo($actor)
            && $this->ownership->owned($case, $thread)
            && ! $thread->order_id && ! $thread->supplier_order_request_id && ! $thread->commercialDocuments()->exists()
            && User::whereKey($case->assistant_id)->where('service_key', AssistantOwnership::SERVICE_KEY)->where('is_active', false)->where('role', 'client')->exists();
    }

    private function manualReviewAvailable(OfficeAssistantCase $case): bool
    {
        return $case->state === 'manager_decision' && $case->processed_message_id
            && ! $case->drafts()->where(fn ($q) => $q->where('state', '!=', 'superseded')->orWhereNotNull('mail_thread_id')->orWhereNotNull('approved_at'))->exists();
    }

    private function mayPrepare(OfficeAssistantCase $case, CrmMailThread $thread, CrmMailMessage $message, ?array $manual): bool
    {
        if (! $this->ownership->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread)) {
            return false;
        }
        if (! $manual) {
            return ($case->processed_message_id ?? 0) < $message->id;
        }

        return $this->reanalysisAccess($case, $thread, User::find($manual['actor_id'])) && $this->manualReviewAvailable($case)
            && (int) $case->version === $manual['version'] && (int) $case->processed_message_id === $message->id;
    }

    private function prepare(int $caseId, CrmMailMessage $message, ?array $manual = null): void
    {
        $case = OfficeAssistantCase::find($caseId);
        if (! $case || ! $this->mayPrepare($case, $case->thread, $message, $manual)) {
            return;
        }
        $description = null;
        $text = '';
        try {
            $sources = $this->input->sources($message);
            $description = app(AssistantDescriptionRequest::class)->analyse($sources);
            $goods = array_filter($sources['attachments'], fn ($file, $index) => $description['documents'][$index]['role'] !== 'buyer_details', ARRAY_FILTER_USE_BOTH);
            $text = implode("\n", [$sources['body'], ...array_column($goods, 'text')]);
            $lines = $manual ? [] : $this->catalog->lines($text);
            $error = null;
        } catch (\Throwable $e) {
            $lines = [];
            $error = $e instanceof RuntimeException && preg_match('/^[a-z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'analysis_requires_review';
        }
        $descriptive = $description && ($manual || in_array($error, ['line_format_requires_review', 'exact_sku_and_quantity_required'], true));
        if ($descriptive) {
            $error = $description['issues'] ? 'description_requires_review' : null;
        }
        DB::transaction(function () use ($caseId, $message, $text, $lines, $error, $description, $descriptive, $manual) {
            // Every write, including drafts, is gated by fresh ownership under lock.
            $case = OfficeAssistantCase::findOrFail($caseId);
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($caseId);
            if (! $this->mayPrepare($case, $thread, $message, $manual)) {
                return;
            }
            $latest = $thread->messages()->where('direction', 'incoming')->reorder()->latest('id')->value('id');
            if ($message->thread_id === $thread->id && $latest !== $message->id) {
                return;
            }
            $version = $case->processed_message_id ? $case->version + 1 : $case->version;
            $case->drafts()->whereIn('state', ['review', 'mail_draft'])->update(['state' => 'superseded', 'updated_at' => now()]);
            $case->update(['version' => $version, 'processed_message_id' => $message->id, 'input_hash' => hash('sha256', $text), 'attempts' => $case->attempts + 1, 'last_error' => $error, 'state' => $error ? 'manager_decision' : 'in_progress', 'payload' => ['lines' => $lines, 'input_message_id' => $message->id, 'documents' => $description['documents'] ?? [], 'review_questions' => $descriptive ? $description['issues'] : []], 'next_control_at' => now()->addDay()]);
            $this->event($case, 'input:'.$case->id.':'.$message->id, 'input_prepared', ['message_id' => $message->id, 'version' => $version, 'error' => $error]);
            if ($manual) {
                $this->event($case, $manual['event_key'], 'manual_description_reanalysis', ['message_id' => $message->id, 'previous_version' => $manual['version'], 'version' => $version, 'error' => $error], $manual['actor_id']);
            }
            if ($error) {
                DB::table('crm_mail_threads')->where('id', $thread->id)->where('assigned_user_id', $case->assistant_id)->update(['follow_up_note' => 'Нужно решение менеджера по исходным данным', 'next_follow_up_at' => now()->addDay(), 'updated_at' => now()]);

                return;
            }
            if ($descriptive) {
                $this->draft($case, 'supplier:description', 'supplier_request', app(AssistantDescriptionRequest::class)->draft($description['request'], $thread->id, $case->id, $version));
                $case->update(['state' => 'supplier_review']);
                DB::table('crm_mail_threads')->where('id', $thread->id)->where('assigned_user_id', $case->assistant_id)->update(['follow_up_note' => 'Проверить внутренний запрос по описанию и выбрать поставщика', 'next_follow_up_at' => now()->addDay(), 'updated_at' => now()]);

                return;
            }
            $groups = collect($lines)->where('stock_confirmed', false)->groupBy('supplier_id');
            foreach ($groups as $supplierId => $rows) {
                $rows = $rows->map(fn ($l) => array_replace($l, ['ordered_quantity' => $l['quantity'], 'quantity' => $l['needed_quantity'] ?? $l['quantity']]));
                $list = $rows->map(fn ($l) => $l['requested_sku'].'; '.$l['quantity'].' '.($l['unit'] ?? 'шт.'))->implode("\n");
                $this->draft($case, 'supplier:'.$supplierId, 'supplier_request', app(SupplierQuotePolicy::class)->request(['supplier_id' => (int) $supplierId, 'recipient' => $rows->first()['supplier_email'], 'subject' => 'Запрос цены и наличия', 'body_template' => "Здравствуйте! Просим подтвердить наличие, количество, {price_question} и ориентировочную дату поставки:\n".$list."\nУкажите по каждой позиции: артикул; количество; {price_column}; дата; подтверждение наличия. Замены просим указывать отдельно.", 'requested_lines' => $rows->values()->all()]));
            }
            if ($groups->isNotEmpty()) {
                $case->update(['state' => 'supplier_review']);
            } else {
                $this->customerDrafts($case, $thread, $lines);
            }
        }, 3);
    }

    private function supplierMessage(OfficeAssistantDraft $draft, CrmMailMessage $message): void
    {
        $current = $draft->officeCase;
        if (! $current || ! $this->ownership->owned($current, $current->thread) || app(AssistantConversationGuard::class)->inspect($current->thread)) {
            return;
        }
        if ($message->direction === 'outgoing') {
            DB::transaction(function () use ($draft, $message) {
                $case = OfficeAssistantCase::findOrFail($draft->case_id);
                $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
                $case = OfficeAssistantCase::lockForUpdate()->findOrFail($case->id);
                $draft = OfficeAssistantDraft::lockForUpdate()->findOrFail($draft->id);
                if (! $this->ownership->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread) || $draft->version !== $case->version || $draft->state !== 'mail_draft' || ! $message->message_id || ! $message->sent_at) {
                    return;
                }
                $draft->update(['state' => 'sent']);
                $case->update(['state' => 'waiting_supplier', 'next_control_at' => now()->addDay()]);
                DB::table('crm_mail_threads')->where('id', $thread->id)->where('assigned_user_id', $case->assistant_id)->update(['follow_up_note' => 'Ждём поставщика', 'next_follow_up_at' => now()->addDay(), 'updated_at' => now()]);
                $this->event($case, 'supplier-sent:'.$draft->id, 'supplier_request_sent', ['draft_id' => $draft->id, 'message_id' => $message->id], $message->sent_by_user_id);
            });

            return;
        }
        $request = $draft->payload;
        $sent = CrmMailMessage::where('thread_id', $draft->mail_thread_id)->where('direction', 'outgoing')->whereNotNull('message_id')->latest('id')->first();
        $link = app(SupplierReplyLink::class)->inspect($message);
        if (! $sent || ! $link['automatic']) {
            $this->recordSupplierReply($draft, $message, [], [['sku' => 'Связь письма', 'reason' => 'reply_link_requires_review']]);

            return;
        }
        if ($draft->state === 'mail_draft') {
            $this->supplierMessage($draft, $sent);
        }
        try {
            $currentText = clone $message;
            $currentText->text_body = app(CurrentMailText::class)->extract($message)['new_text'];
            $currentText->html_body = null;
            $reply = $this->input->read($currentText);
        } catch (\Throwable) {
            $reply = '';
        }
        if (($request['mode'] ?? null) === 'description_only') {
            // Product selection and suitability require an explicit manager decision, never an invoice.
            DB::transaction(function () use ($draft) {
                $case = OfficeAssistantCase::findOrFail($draft->case_id);
                $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
                $case = OfficeAssistantCase::lockForUpdate()->findOrFail($case->id);
                if ($this->ownership->owned($case, $thread) && ! app(AssistantConversationGuard::class)->inspect($thread) && $draft->version === $case->version) {
                    $case->update(['state' => 'manager_decision', 'last_error' => 'description_product_confirmation_required']);
                }
            });

            return;
        }
        $confirmations = [];
        $decisions = [];
        if (preg_match('/замен|аналог|нет в наличии/iu', $reply)) {
            $decisions[] = ['sku' => 'Все позиции', 'reason' => 'partial_or_replacement_requires_review'];
        }
        foreach ($request['requested_lines'] as $line) {
            // Conservative pilot: incomplete or nonstandard confirmations go to a manager.
            $sku = preg_quote($line['requested_sku'], '/');
            $pattern = '/^\s*'.$sku.'\s*;\s*(\d+(?:[.,]\d+)?)\s*;\s*(\d+(?:[.,]\d+)?)\s*;\s*([^;\r\n]*)\s*;\s*(\d{4}-\d{2}-\d{2})\s*;\s*(?:есть|подтверждено|в наличии)\s*$/imu';
            preg_match_all($pattern, $reply, $matches, PREG_SET_ORDER);
            if (count(array_unique(array_map(fn ($m) => json_encode([(float) str_replace(',', '.', $m[1]), (float) str_replace(',', '.', $m[2]), $m[3], $m[4]]), $matches))) > 1) {
                $decisions[] = ['sku' => $line['requested_sku'], 'reason' => 'contradictory_supplier_evidence'];

                continue;
            }
            $m = $matches[0] ?? null;
            if (! $m || (float) str_replace(',', '.', $m[1]) <= 0 || (float) str_replace(',', '.', $m[1]) > (float) $line['quantity'] || (float) str_replace(',', '.', $m[2]) <= 0) {
                $decisions[] = ['sku' => $line['requested_sku'], 'reason' => 'quantity_price_date_or_exact_product_unconfirmed'];

                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $m[4]);
            if (! $date || $date->format('Y-m-d') !== $m[4] || $m[4] < now()->toDateString()) {
                $decisions[] = ['sku' => $line['requested_sku'], 'reason' => 'delivery_date_requires_review'];

                continue;
            }
            $money = app(SupplierQuoteMoney::class)->parse($m[2], trim($m[3]), $message->id);
            if (trim(mb_strtoupper($m[3])) === 'BYN' && ! in_array($request['price_basis'] ?? null, ['final_byn', 'final_unit_price'], true)) {
                $money['cost_byn_gross'] = null;
                $money['money_issue'] = 'final_price_required';
                $money['conversion'] = ['state' => 'review'];
            }
            if ($money['money_issue']) {
                $decisions[] = ['sku' => $line['requested_sku'], 'reason' => $money['money_issue']];
            } elseif ($reason = $this->moneyReviewReason($line, $money)) {
                $decisions[] = ['sku' => $line['requested_sku'], 'reason' => $reason];
            }
            if ((float) str_replace(',', '.', $m[1]) < (float) $line['quantity']) {
                $decisions[] = ['sku' => $line['requested_sku'], 'reason' => 'partial_supply'];
            }
            $confirmations[$line['product_id']] = $money + ['sku' => $line['requested_sku'], 'quantity' => (float) str_replace(',', '.', $m[1]), 'date' => $m[4], 'message_id' => $message->id];
        }
        if (preg_match('/частич/iu', $reply) && ! collect($decisions)->contains(fn ($d) => $d['reason'] === 'partial_supply')) {
            $decisions[] = ['sku' => 'Все позиции', 'reason' => 'partial_text_requires_review'];
        }
        $this->recordSupplierReply($draft, $message, $confirmations, $decisions);
    }

    private function moneyReviewReason(array $line, array $quote): ?string
    {
        if ((float) ($line['unit_price'] ?? 0) <= 0) {
            return 'sale_price_requires_review';
        }
        $margin = ((float) $line['unit_price'] - $quote['cost_byn_gross']) / (float) $line['unit_price'] * 100;

        return $margin < (float) config('shop.order_management.minimum_margin_percent', 10) ? 'margin_requires_review' : null;
    }

    /** Locks the owning card before any internal country or money approval. */
    private function lockReview(int $caseId, int $version, User $actor): OfficeAssistantCase
    {
        $case = OfficeAssistantCase::findOrFail($caseId);
        $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
        $case = OfficeAssistantCase::lockForUpdate()->findOrFail($caseId);
        $actor = $actor->fresh();
        if (! $actor?->is_active || ! $actor->isManager() || ! $thread->mailbox?->isVisibleTo($actor)
            || ! $this->ownership->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread)
            || $case->version !== $version
            || $case->drafts()->where('version', $version)->where('kind', 'customer_mail')->where('state', 'sent')->exists()) {
            throw new RuntimeException('Проверка недоступна: изменились права, владелец, версия или пауза.');
        }

        return $case;
    }

    public function confirmSupplierCountry(int $caseId, int $version, int $draftId, string $country, string $evidence, User $actor): void
    {
        Validator::make(compact('country', 'evidence'), ['country' => 'required|in:belarus,foreign', 'evidence' => 'required|string|min:5|max:500'])->validate();
        DB::transaction(function () use ($caseId, $version, $draftId, $country, $evidence, $actor) {
            $case = $this->lockReview($caseId, $version, $actor);
            $draft = $case->drafts()->where('version', $version)->where('kind', 'supplier_request')->lockForUpdate()->findOrFail($draftId);
            if ($draft->state !== 'review' || $draft->mail_thread_id || $draft->approved_at || empty($draft->payload['body_template'])) {
                throw new RuntimeException('Можно изменить только новый внутренний запрос до утверждения.');
            }
            $supplierId = $draft->payload['supplier_id'] ?? null;
            Supplier::whereKey($supplierId)->where('is_active', true)->firstOrFail();
            $profile = SupplierMailProfile::firstOrCreate(['supplier_id' => $supplierId], ['settings' => [], 'automatic_updates' => false]);
            $profile = SupplierMailProfile::lockForUpdate()->findOrFail($profile->id);
            $settings = $profile->settings;
            $settings['assistant_country'] = ['classification' => $country, 'evidence' => trim($evidence), 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String()];
            $profile->update(['settings' => $settings]);
            $draft->update(['payload' => app(SupplierQuotePolicy::class)->request($draft->payload)]);
            $this->event($case, 'supplier-country:'.$draft->id.':'.hash('sha256', json_encode($settings['assistant_country'])), 'supplier_country_confirmed', ['draft_id' => $draft->id, 'country' => $country], $actor->id);
        }, 3);
    }

    public function confirmSupplierConversion(int $caseId, int $version, string $fingerprint, int $draftId, int $productId, float $rate, float $amount, string $evidence, User $actor): void
    {
        DB::transaction(function () use ($caseId, $version, $fingerprint, $draftId, $productId, $rate, $amount, $evidence, $actor) {
            $case = $this->lockReview($caseId, $version, $actor);
            if (! hash_equals(app(SupplierOfferCoverage::class)->fingerprint($case), $fingerprint)) {
                throw new RuntimeException('Предложение изменилось. Обновите карточку.');
            }
            $draft = $case->drafts()->where('version', $version)->where('kind', 'supplier_request')->where('state', 'sent')->lockForUpdate()->findOrFail($draftId);
            $payload = $case->payload;
            $reply = $payload['supplier_replies'][(string) $draftId] ?? [];
            $quote = $reply['confirmations'][$productId] ?? null;
            $latest = CrmMailMessage::where('thread_id', $draft->mail_thread_id)->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->value('id');
            $line = collect($draft->payload['requested_lines'] ?? [])->firstWhere('product_id', $productId);
            if (! $quote || ! $line || (int) $latest !== (int) ($reply['message_id'] ?? 0)
                || (int) ($quote['source_message_id'] ?? 0) !== (int) $reply['message_id']
                || app(SupplierQuoteMoney::class)->confirmed($quote)) {
                throw new RuntimeException('Нужно актуальное предложение с неподтверждённым пересчётом.');
            }
            $quote = app(SupplierQuoteMoney::class)->approve($quote, $rate, $amount, $evidence, $actor);
            $reply['confirmations'][$productId] = $quote;
            $reply['decisions'] = array_values(array_filter($reply['decisions'] ?? [], fn ($d) => ! (($d['sku'] ?? null) === $line['requested_sku'] && in_array($d['reason'], ['exchange_rate_required', 'sale_price_requires_review', 'margin_requires_review'], true))));
            if ($reason = $this->moneyReviewReason($line, $quote)) {
                $reply['decisions'][] = ['sku' => $line['requested_sku'], 'reason' => $reason];
            }
            $payload['supplier_replies'][(string) $draftId] = $reply;
            $case->update(['payload' => $payload]);
            $this->event($case, 'supplier-conversion:'.$draftId.':'.$productId.':'.substr($fingerprint, 0, 20), 'supplier_conversion_confirmed', ['draft_id' => $draftId, 'product_id' => $productId, 'message_id' => $reply['message_id']], $actor->id);
            // Selection is a separate explicit action: approving a rate never prepares or sends a customer letter.
        }, 3);
    }

    private function recordSupplierReply(OfficeAssistantDraft $draft, CrmMailMessage $message, array $confirmations, array $decisions): void
    {
        DB::transaction(function () use ($draft, $message, $confirmations, $decisions) {
            $case = OfficeAssistantCase::findOrFail($draft->case_id);
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($case->id);
            $draft = OfficeAssistantDraft::lockForUpdate()->findOrFail($draft->id);
            if (! $this->ownership->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread) || $draft->version !== $case->version || ! in_array($draft->state, ['sent', 'mail_draft'], true)) {
                return;
            }
            if (DB::table('office_assistant_events')->where('event_key', 'supplier-reply:'.$message->id)->exists()) {
                return;
            }
            $payload = $case->payload;
            $payload['supplier_replies'][(string) $draft->id] = ['message_id' => $message->id, 'confirmations' => $confirmations, 'decisions' => $decisions];
            $plan = app(SupplierOfferCoverage::class)->evaluate($case, $payload);
            $alreadyPrepared = $case->drafts()->whereIn('kind', ['invoice', 'customer_mail'])->where('version', $case->version)->where('state', '!=', 'superseded')->exists();
            $affectsSelection = in_array($draft->id, $plan['draft_ids'], true);
            if ($alreadyPrepared && $affectsSelection) {
                $case->drafts()->whereIn('kind', ['invoice', 'customer_mail'])->where('version', $case->version)->update(['state' => 'superseded']);
            }
            if ($plan['ready']) {
                $payload['selected_supplier_draft_ids'] = $plan['draft_ids'];
            }
            $case->update(['payload' => $payload]);
            $this->event($case, 'supplier-reply:'.$message->id, 'supplier_reply_prepared', ['message_id' => $message->id, 'draft_id' => $draft->id, 'decisions' => count($decisions)]);
            if ($alreadyPrepared && ! $affectsSelection) {
                return; // An alternative partial quotation cannot revoke a selected complete supply.
            }
            if ($plan['ready']) {
                $this->customerDrafts($case, $thread, $payload['lines']);
            } else {
                $case->update(['state' => 'manager_decision', 'last_error' => 'supplier_confirmation_requires_review']);
            }
        }, 3);
    }

    /** Explicit version-bound manager selection, internal documents only, no send/reserve. */
    public function selectSupplierOffers(int $caseId, int $version, string $evidence, array $draftIds, User $actor): OfficeAssistantCase
    {
        return DB::transaction(function () use ($caseId, $version, $evidence, $draftIds, $actor) {
            $case = OfficeAssistantCase::findOrFail($caseId);
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($caseId);
            $actor = $actor->fresh();
            if (! $actor?->is_active || ! $actor->isManager() || ! $thread->mailbox?->isVisibleTo($actor) || ! $this->ownership->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread)) {
                throw new RuntimeException('Выбор недоступен: проверьте доступ, владельца и паузу.');
            }
            $coverage = app(SupplierOfferCoverage::class);
            if ($case->version !== $version || ! hash_equals($coverage->fingerprint($case), $evidence)) {
                throw new RuntimeException('Предложения изменились. Обновите карточку.');
            }
            if ($case->drafts()->where('version', $version)->where('kind', 'customer_mail')->where('state', 'sent')->exists()) {
                throw new RuntimeException('Письмо клиенту уже отправлено. Требуется отдельное согласование изменения.');
            }
            $payload = $case->payload;
            $payload['selected_supplier_draft_ids'] = array_values(array_unique(array_map('intval', $draftIds)));
            $plan = $coverage->evaluate($case, $payload);
            if (! $plan['ready']) {
                throw new RuntimeException($plan['reason']);
            }
            if (($case->payload['selected_supplier_draft_ids'] ?? null) === $plan['draft_ids'] && $case->state === 'customer_review') {
                return $case;
            }
            $case->drafts()->where('version', $version)->whereIn('kind', ['invoice', 'customer_mail'])->update(['state' => 'superseded']);
            $case->update(['payload' => $payload]);
            $this->customerDrafts($case, $thread, $payload['lines']);
            $this->event($case, 'supplier-selection:'.$case->id.':'.substr($evidence, 0, 20).':'.substr(hash('sha256', json_encode($plan['draft_ids'])), 0, 20), 'supplier_offers_selected', ['draft_ids' => $plan['draft_ids']], $actor->id);

            return $case->fresh();
        }, 3);
    }

    private function customerDrafts(OfficeAssistantCase $case, CrmMailThread $thread, array $lines): void
    {
        if (app(SupplierQuoteReview::class)->required($case)) {
            $case->update(['state' => 'manager_decision', 'last_error' => 'Сверьте характеристики ответа поставщика и утвердите розничные цены.']);

            return;
        }
        // A proposal, not an issued fiscal/accounting document. No number, reserve or workflow transition.
        $public = array_map(fn ($l) => array_intersect_key($l, array_flip(['product_id', 'sku', 'name', 'unit', 'quantity', 'unit_price'])), $lines);
        $total = round(array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit_price'], $public)), 2);
        $selected = $case->payload['selected_supplier_draft_ids'] ?? [];
        $revision = $selected ? ':'.substr(hash('sha256', json_encode(collect($case->payload['supplier_replies'] ?? [])->only(array_map('strval', $selected))->all())), 0, 20) : '';
        $this->draft($case, 'invoice'.$revision, 'invoice', ['title' => 'Черновик счёта — на проверку', 'issued' => false, 'number' => null, 'lines' => $public, 'currency' => 'BYN', 'total' => $total, 'required_review' => ['Продавец и реквизиты', 'Данные покупателя', 'НДС, доставка и условия оплаты', 'Актуальность наличия на момент выпуска']]);
        $body = "Здравствуйте! Подготовили предложение по вашей заявке:\n".collect($public)->map(fn ($l) => $l['name'].' ['.$l['sku'].'] — '.$l['quantity'].' × '.number_format($l['unit_price'], 2, '.', '').' BYN')->implode("\n")."\nИтого за товары: ".number_format($total, 2, '.', '').' BYN. Условия оплаты и доставки уточнит менеджер.';
        $this->draft($case, 'customer'.$revision, 'customer_mail', ['recipient' => $thread->participant_email, 'subject' => 'Предложение KOTLOV.BY', 'body' => $body]);
        $case->update(['state' => 'customer_review', 'last_error' => null]);
        DB::table('crm_mail_threads')->where('id', $thread->id)->where('assigned_user_id', $case->assistant_id)->update(['follow_up_note' => 'Проверить счёт и письмо клиенту', 'next_follow_up_at' => now()->addDay(), 'updated_at' => now()]);
    }

    private function draft(OfficeAssistantCase $case, string $key, string $kind, array $payload): void
    {
        if ($entry = app(AssistantPilotScope::class)->entryId()) {
            $payload['pilot_entry_id'] = $entry;
        }
        $draft = OfficeAssistantDraft::firstOrCreate(['case_id' => $case->id, 'version' => $case->version, 'key' => $key], ['kind' => $kind, 'payload' => $payload, 'state' => 'review']);
        if ($draft->state === 'superseded' && ! $draft->mail_thread_id && ! $draft->approved_at) {
            $draft->update(['payload' => $payload, 'state' => 'review']);
        }
    }

    private function event(OfficeAssistantCase $case, string $key, string $type, array $evidence, ?int $actor = null): void
    {
        DB::table('office_assistant_events')->insertOrIgnore(['case_id' => $case->id, 'event_key' => $key, 'type' => $type, 'actor_id' => $actor ?? $case->assistant_id, 'evidence' => json_encode($evidence), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Review creates an ordinary CRM mail draft; this method never sends it. */
    public function approveMailDraft(int $draftId, int $expectedVersion, User $actor, bool $signAsSelf = false): CrmMailThread
    {
        return DB::transaction(function () use ($draftId, $expectedVersion, $actor, $signAsSelf) {
            $draft = OfficeAssistantDraft::findOrFail($draftId);
            if ($draft->payload['pilot_entry_id'] ?? null) {
                throw new RuntimeException('Пилот: только внутренний черновик, отправка и выпуск запрещены.');
            }
            $case = OfficeAssistantCase::findOrFail($draft->case_id);
            $source = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($case->id);
            $draft = OfficeAssistantDraft::lockForUpdate()->findOrFail($draftId);
            if (! $actor->is_active || ! $actor->isManager() || ! $source->mailbox?->isVisibleTo($actor) || ! $this->ownership->owned($case, $source)) {
                throw new RuntimeException('Заявку уже ведёт другой сотрудник или процесс остановлен.');
            }
            if ($blocked = app(AssistantConversationGuard::class)->inspect($source)) {
                throw new RuntimeException($blocked['reason']);
            }
            if ($draft->version !== $expectedVersion || $case->version !== $expectedVersion || ! in_array($draft->state, ['review', 'mail_draft'], true) || ! in_array($draft->kind, ['supplier_request', 'customer_mail'], true)) {
                throw new RuntimeException('Версия черновика изменилась. Обновите заявку.');
            }
            if ($draft->mail_thread_id) {
                return CrmMailThread::findOrFail($draft->mail_thread_id);
            }
            if ($draft->kind === 'customer_mail' && isset($case->payload['selected_supplier_draft_ids']) && ! app(SupplierOfferCoverage::class)->evaluate($case, $case->payload)['ready']) {
                throw new RuntimeException('Выбранное предложение изменилось. Нужна повторная проверка комплекта.');
            }
            $p = $draft->payload;
            $p['subject'] = trim(preg_replace('/\s*\[VA-\d+-\d+\]/u', '', $p['subject']));
            $draft->update(['payload' => $p]);
            if (! filter_var($p['recipient'] ?? '', FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Проверьте адресата.');
            }
            $thread = CrmMailThread::create(['mailbox_id' => $source->mailbox_id, 'assigned_user_id' => $case->assistant_id, 'source_thread_id' => $source->id, 'thread_key' => hash('sha256', 'office-draft:'.$draft->id), 'participant_email' => $p['recipient'], 'subject' => $p['subject'], 'status' => 'draft']);
            CrmMailMessage::create(['thread_id' => $thread->id, 'mailbox_id' => $thread->mailbox_id, 'direction' => 'draft', 'from_email' => $source->mailbox->email, 'to' => [['email' => $p['recipient']]], 'subject' => $p['subject'], 'text_body' => $p['body'], 'sent_by_user_id' => $actor->id, 'metadata' => ['source' => 'office_assistant', 'prepared_by' => AssistantOwnership::SERVICE_KEY, 'prepared_by_user_id' => $case->assistant_id, 'approved_by' => $actor->id, 'sign_as_self' => $signAsSelf, 'signature_name' => $signAsSelf ? $actor->crmSignatureName() : ($draft->kind === 'supplier_request' ? 'Отдел закупок KOTLOV.BY' : 'Отдел продаж KOTLOV.BY'), 'case_id' => $case->id, 'draft_id' => $draft->id, 'version' => $expectedVersion]]);
            $thread->updateQuietly(['messages_count' => 1, 'last_message_at' => now()]);
            $draft->update(['state' => 'mail_draft', 'mail_thread_id' => $thread->id, 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->event($case, 'reviewed:'.$draft->id, 'mail_draft_reviewed', ['draft_id' => $draft->id, 'version' => $expectedVersion], $actor->id);

            return $thread;
        }, 3);
    }
}
