<?php

namespace App\Services\CrmMail;

use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use App\Services\OfficeAssistant\SupplierQuoteReview;
use App\Services\OfficeAssistant\SupplierReplyLink;
use Illuminate\Auth\Access\AuthorizationException;

/** A read-only projection of existing source_thread_id, drafts and their own messages. */
final class DealCorrespondence
{
    public function read(int $threadId, User $actor): array
    {
        $actor = $actor->fresh();
        if (! $actor?->is_active || ! $actor->isManager()) {
            throw new AuthorizationException;
        }
        $root = CrmMailThread::visibleTo($actor)->findOrFail($threadId);
        $case = OfficeAssistantCase::where('mail_thread_id', $root->id)->first();
        $rows = [];
        $used = [];
        foreach ($case?->drafts()->where('version', $case->version)->where('kind', 'supplier_request')->where('state', '!=', 'superseded')->get() ?? [] as $draft) {
            $mail = $draft->mail_thread_id ? CrmMailThread::visibleTo($actor)->find($draft->mail_thread_id) : null;
            if ($draft->mail_thread_id && ! $mail) {
                continue;
            }
            if ($mail) {
                $used[] = $mail->id;
            }
            $messages = $mail ? $mail->messages()->visibleTo($actor)->reorder()->orderBy('received_at')->orderBy('id')->get() : collect();
            $sent = $messages->first(fn ($m) => $m->direction === 'outgoing' && $m->message_id && $m->sent_at);
            $incoming = $messages->where('direction', 'incoming');
            $reply = $case->payload['supplier_replies'][(string) $draft->id] ?? [];
            $uncertain = $incoming->isNotEmpty() && ! app(SupplierReplyLink::class)->inspect($incoming->last())['automatic'];
            $status = $uncertain || ! empty($reply['decisions']) ? 'На ручной проверке' : ($incoming->isNotEmpty() ? 'Ответ получен — проверить' : ($sent ? 'Запрос отправлен — ждём ответ' : 'Черновик — не отправлен'));
            $rows[] = ['id' => $mail?->id, 'draft_id' => $draft->id, 'recipient' => $draft->payload['recipient'] ?? null, 'subject' => $draft->payload['subject'] ?? $mail?->subject, 'body' => $draft->payload['body'] ?? '', 'state' => $status, 'sent_at' => $sent?->sent_at?->toIso8601String(), 'messages' => $messages, 'confirmations' => $uncertain ? [] : ($reply['confirmations'] ?? []), 'selected' => in_array($draft->id, $case->payload['selected_supplier_draft_ids'] ?? [], true), 'next_step' => $uncertain ? 'Сверить связь письма и отправителя; наличие не подтверждено.' : ($incoming->isNotEmpty() ? 'Проверить предложение и выбранный комплект.' : ($sent ? 'Дождаться ответа этого поставщика.' : 'Проверить адресата и текст. Отправка — отдельным действием.'))];
        }
        foreach ($root->splitRequests()->visibleTo($actor)->whereNotIn('id', $used)->get() as $linked) {
            $rows[] = ['id' => $linked->id, 'draft_id' => null, 'recipient' => $linked->participant_email, 'subject' => $linked->subject, 'body' => '', 'state' => 'Связанный запрос — проверить', 'sent_at' => null, 'messages' => $linked->messages()->visibleTo($actor)->get(), 'confirmations' => [], 'selected' => false, 'next_step' => 'Продолжить эту независимую переписку.'];
        }
        // Legacy supplier threads can mix several deals: project only the explicitly confirmed outgoing and its direct replies.
        foreach (app(\App\Services\DotReview\DotMailLinks::class)->requests($root->id, $actor) as $request) {
            if (in_array($request->thread_id, $used, true)) { continue; }
            $replies = app(\App\Services\DotReview\DotMailLinks::class)->replies($request, $actor);
            $rows[] = ['id' => $request->thread_id, 'request_message_id' => $request->id, 'draft_id' => null,
                'recipient' => implode(', ', app(\App\Services\DotReview\DotMailLinks::class)->recipients($request)),
                'subject' => $request->subject, 'body' => '', 'state' => $replies->isNotEmpty() ? 'Ответ получен — проверить' : 'Запрос отправлен — ждём ответ',
                'sent_at' => $request->sent_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i').' (Минск)',
                'messages' => collect([$request])->concat($replies), 'confirmations' => [], 'selected' => false,
                'next_step' => $replies->isNotEmpty() ? 'Проверить цену, количество, характеристики и срок. Наличие автоматически не подтверждено.' : 'Дождаться ответа на это конкретное письмо. Другие запросы в той же ветке — отдельные дела.'];
        }
        $unresolved = [];
        if ($used) {
            $query = CrmMailMessage::visibleTo($actor)->where('direction', 'incoming')->whereNotIn('thread_id', $used)->where(function ($q) use ($used) {
                foreach ($used as $id) {
                    $q->orWhereJsonContains('metadata->supplier_link_review->candidate_thread_ids', $id);
                }
            });
            foreach ($query->get() as $message) {
                $link = app(SupplierReplyLink::class)->inspect($message);
                if (array_intersect($used, $link['candidate_thread_ids'])) {
                    $unresolved[] = ['message' => $message, 'reason' => $link['reason'] ?: 'Сверьте отдельную карточку с исходным запросом вручную.'];
                }
            }
        }

        $quoteReview = null;
        if ($case && ! empty($case->payload['supplier_replies'])) {
            try {
                $quoteReview = app(SupplierQuoteReview::class)->inspect($case, $actor);
            } catch (\RuntimeException) {
                // A foreign/closed/replied card is still viewable, but no quote preparation is offered.
            }
        }

        return ['rows' => $rows, 'unresolved' => $unresolved, 'quote_review' => $quoteReview];
    }
}
