<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailMessage;
use App\Models\OfficeAssistantDraft;

/** RFC evidence only. Subject similarity is never a supplier-request identity. */
final class SupplierReplyLink
{
    public function inspect(CrmMailMessage $message): array
    {
        $ids = $this->ids((string) $message->in_reply_to.' '.(string) ($message->metadata['references'] ?? ''));
        preg_match_all('/^\s*Message-ID:\s*<?([^<>\s]+)>?/mi', mb_substr((string) $message->text_body, 0, 40000), $embedded);
        $ids = array_values(array_unique([...$ids, ...array_slice($embedded[1], 0, 30)]));
        $variants = array_merge($ids, array_map(fn ($id) => '<'.$id.'>', $ids));
        $candidates = CrmMailMessage::where('mailbox_id', $message->mailbox_id)->where('direction', 'outgoing')
            ->whereIn('message_id', $variants)->whereIn('thread_id', OfficeAssistantDraft::where('kind', 'supplier_request')->whereNotNull('mail_thread_id')->select('mail_thread_id'))
            ->pluck('thread_id')->unique()->values()->all();
        if ($message->thread_id && OfficeAssistantDraft::where('kind', 'supplier_request')->where('mail_thread_id', $message->thread_id)->exists()) {
            $candidates[] = (int) $message->thread_id;
        }
        $candidates = array_values(array_unique(array_map('intval', $candidates)));
        if (! $candidates) {
            return ['candidate_thread_ids' => [], 'automatic' => false, 'reason' => null];
        }
        $draft = count($candidates) === 1 ? OfficeAssistantDraft::where('kind', 'supplier_request')->where('mail_thread_id', $candidates[0])->first() : null;
        $recipient = mb_strtolower(trim((string) ($draft?->payload['recipient'] ?? '')));
        $direct = trim((string) $message->in_reply_to, "<> \t\r\n");
        $sent = $draft && $direct !== '' && CrmMailMessage::where('thread_id', $draft->mail_thread_id)->where('mailbox_id', $message->mailbox_id)
            ->where('direction', 'outgoing')->whereNotNull('sent_at')->whereIn('message_id', [$direct, '<'.$direct.'>'])->exists();
        $forward = preg_match('/^(?:fw|fwd|пересылка)\s*:/iu', trim((string) $message->subject)) || preg_match('/forwarded message|пересылаемое сообщение/iu', mb_substr((string) $message->text_body, 0, 1000));
        $automatic = count($candidates) === 1 && $sent && ! $forward && $recipient !== '' && $recipient === mb_strtolower(trim((string) $message->from_email));

        return ['candidate_thread_ids' => $candidates, 'automatic' => (bool) $automatic, 'reason' => $automatic ? null : (count($candidates) > 1 ? 'Ответ ссылается на несколько независимых запросов — сверьте нужного поставщика вручную.' : 'Сверьте отправителя и связь с запросом вручную: References, переадресация или непрямой ответ не подтверждают наличие.')];
    }

    public function ids(string $headers): array
    {
        preg_match_all('/<([^<>]+)>/', $headers, $matches);

        return array_slice(array_values(array_unique(array_filter($matches[1] ?: preg_split('/\s+/', trim($headers), -1, PREG_SPLIT_NO_EMPTY)))), 0, 60);
    }
}
