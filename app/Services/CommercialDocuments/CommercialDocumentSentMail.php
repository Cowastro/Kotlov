<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\CrmMailMessage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CommercialDocumentSentMail
{
    /** Exact recipient AND exact PDF filename; a subject alone proves nothing. */
    public function candidates(CommercialDocument $document, User $actor): Collection
    {
        if (! $actor->is_active || ! $actor->isManager() || $document->type !== 'quote'
            || ! filter_var((string) $document->client_email, FILTER_VALIDATE_EMAIL)) {
            return collect();
        }

        return CrmMailMessage::query()->visibleTo($actor)
            ->whereHas('thread', fn ($query) => $query->visibleTo($actor)->whereNotIn('status', ['spam']))
            ->where('direction', 'outgoing')->whereNotNull('sent_at')
            ->where('sent_at', '>=', $document->created_at->copy()->subDay())
            ->with(['thread', 'sentBy', 'mailbox'])
            ->orderByDesc('sent_at')->get()
            ->filter(fn (CrmMailMessage $message): bool => $this->matches($document, $message))
            ->values();
    }

    private function matches(CommercialDocument $document, CrmMailMessage $message): bool
    {
        $recipient = mb_strtolower(trim((string) $document->client_email));
        $recipients = collect($message->to ?? [])->map(fn ($to): string => mb_strtolower(trim(
            is_array($to) ? (string) ($to['email'] ?? '') : (string) $to
        )));
        if (! $recipients->contains($recipient)) {
            return false;
        }

        $expected = 'Коммерческое-предложение-'.$document->number
            .((int) $document->revision_number > 1 ? '-редакция-'.$document->revision_number : '').'.pdf';

        return collect(data_get($message->metadata, 'attachments', []))
            ->contains(fn ($attachment): bool => is_array($attachment)
                && ($attachment['name'] ?? '') === $expected);
    }

    public function options(CommercialDocument $document, User $actor): array
    {
        return $this->candidates($document, $actor)->mapWithKeys(fn (CrmMailMessage $message): array => [
            $message->id => '№'.$message->id.' · '.$message->sent_at->timezone('Europe/Minsk')->format('d.m.Y H:i')
                .' · '.($message->sentBy?->name ?: $message->from_name ?: $message->from_email)
                .' · '.$message->subject,
        ])->all();
    }

    public function link(CommercialDocument $document, int $messageId, User $actor): void
    {
        abort_unless($actor->is_active && $actor->isManager(), 403);
        DB::transaction(function () use ($document, $messageId, $actor): void {
            $document = CommercialDocument::query()->lockForUpdate()->findOrFail($document->id);
            if ($document->type !== 'quote' || ! in_array($document->status, ['draft', 'sent'], true)
                || $document->newerRevision()) {
                throw new RuntimeException('Связать отправленное письмо можно только с действующим КП.');
            }
            $message = $this->candidates($document, $actor)->firstWhere('id', $messageId);
            if (! $message) {
                throw new RuntimeException('Письмо недоступно или не подтверждает отправку PDF этого КП нужному клиенту.');
            }
            if ($document->sent_mail_message_id == $message->id) {
                return;
            }
            if ($document->sent_mail_message_id
                || ($document->crm_mail_thread_id && $document->crm_mail_thread_id != $message->thread_id)) {
                throw new RuntimeException('КП уже связано с другой отправкой или перепиской. Нужна ручная сверка.');
            }
            $history = $document->contact_history ?? [];
            $history[] = [
                'source' => 'sent_mail_link', 'contacted_at' => now()->toIso8601String(),
                'user_id' => $actor->id, 'user_name' => $actor->name,
                'mail_message_id' => $message->id, 'mail_thread_id' => $message->thread_id,
                'sent_by_user_id' => $message->sent_by_user_id,
                'sent_at' => $message->sent_at->toIso8601String(),
                'note' => 'Связано уже отправленное письмо с PDF КП. Повторной отправки не было.',
            ];
            $document->forceFill([
                'crm_mail_thread_id' => $message->thread_id,
                'sent_mail_message_id' => $message->id,
                'status' => 'sent',
                'sent_at' => $document->sent_at ?: $message->sent_at,
                'follow_up_stage' => $document->follow_up_stage ?: 'proposal_sent',
                'contact_history' => array_slice($history, -100),
            ])->save();
            // The thread's owner, unread state, later customer replies and reminders stay intact.
        });
    }
}
