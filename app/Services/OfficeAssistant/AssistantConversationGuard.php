<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only evidence from the conversation, independent of the current CRM owner. */
final class AssistantConversationGuard
{
    private const HEADERS = ['id', 'thread_id', 'mailbox_id', 'direction', 'sent_by_user_id', 'message_id', 'in_reply_to', 'from_email', 'to', 'received_at', 'sent_at', 'created_at', 'metadata'];

    public function inspect(CrmMailThread $thread, ?CarbonInterface $at = null): ?array
    {
        $messages = $this->messages($thread)->filter(fn ($m) => ! $at || $this->time($m) <= $at->timestamp);
        $incoming = $messages->where('direction', 'incoming')->sortByDesc(fn ($m) => [$this->time($m), $m->id])->first();
        if (! $incoming) {
            return null;
        }
        $clients = $messages->where('direction', 'incoming')->pluck('from_email')->filter()->map(fn ($email) => mb_strtolower(trim($email)))->unique();
        $reply = $messages->first(fn ($m) => $m->direction === 'outgoing'
            && ($m->sent_at || ($m->message_id && $m->received_at))
            && (! $m->to || collect($m->to)->contains(fn ($to) => $clients->contains(mb_strtolower(trim(is_array($to) ? ($to['email'] ?? '') : $to))))));
        if (! $reply) {
            return null;
        }
        $answered = [$this->time($reply), $reply->id] >= [$this->time($incoming), $incoming->id];
        $invoice = collect($reply->metadata['attachments'] ?? [])->contains(fn ($file) => preg_match('/(?:сч[её]т|invoice)/iu', (string) ($file['name'] ?? '')) === 1);

        return [
            'code' => $answered ? ($invoice ? 'manager_replied_with_invoice' : 'manager_already_replied') : 'manager_conversation_continues',
            'reason' => $answered
                ? ($invoice ? 'Менеджер уже ответил и отправил счёт' : 'Менеджер уже ответил на последний запрос')
                : 'Клиент написал снова — заявку продолжает менеджер',
            'incoming_message_id' => $incoming->id,
            'reply_message_id' => $reply->id,
            'reply_thread_id' => $reply->thread_id,
            'reply_user_id' => $reply->sent_by_user_id,
            'reply_at' => ($reply->sent_at ?? $reply->received_at)->toIso8601String(),
        ];
    }

    /** Follow actual RFC message links across shared mailboxes, never all orders of one client. */
    private function messages(CrmMailThread $thread): Collection
    {
        $mailboxes = CrmMailbox::where('is_enabled', true)->whereDoesntHave('users')
            ->whereNotIn(DB::raw('LOWER(TRIM(email))'), array_keys(CrmMailbox::SERVICE_MAILBOXES))->pluck('id');
        $threadIds = [$thread->id];
        do {
            $parents = CrmMailThread::withTrashed()->whereIn('id', $threadIds)->pluck('source_thread_id')->filter();
            // CRM may create a separate reply card without RFC reply headers.
            // Only the same recipient's explicit source links belong here, never supplier RFQs.
            $linkedIds = CrmMailThread::withTrashed()->whereIn('mailbox_id', $mailboxes)
                ->whereRaw('LOWER(TRIM(participant_email)) = ?', [mb_strtolower(trim((string) $thread->participant_email))])
                ->where(fn ($q) => $q->whereIn('id', $parents)->orWhereIn('source_thread_id', $threadIds))->pluck('id');
            $newIds = $linkedIds->diff($threadIds)->all();
            $threadIds = array_merge($threadIds, $newIds);
        } while ($newIds);
        $messages = CrmMailMessage::whereIn('thread_id', $threadIds)->get(self::HEADERS)->keyBy('id');
        $seen = [];
        do {
            $keys = $messages->flatMap(fn ($m) => [$m->message_id, $m->in_reply_to])
                ->filter()->map(fn ($id) => trim($id, "<> \t\r\n"))->filter()->unique()->diff($seen)->values()->all();
            if (! $keys) {
                break;
            }
            $seen = array_merge($seen, $keys);
            $variants = array_merge($keys, array_map(fn ($id) => '<'.$id.'>', $keys));
            $linked = CrmMailMessage::whereIn('mailbox_id', $mailboxes)
                ->where(fn ($q) => $q->whereIn('message_id', $variants)->orWhereIn('in_reply_to', $variants))
                ->get(['thread_id']);
            // Include the complete linked card, so a newer incoming reply cannot be missed.
            $messages = $messages->union(CrmMailMessage::whereIn('thread_id', $linked->pluck('thread_id'))->whereIn('mailbox_id', $mailboxes)->get(self::HEADERS)->keyBy('id'));
        } while (true);

        return $messages->sortByDesc(fn ($m) => [$this->time($m), $m->id])->values();
    }

    private function time(CrmMailMessage $message): int
    {
        return ($message->direction === 'outgoing'
            ? ($message->sent_at ?? $message->received_at ?? $message->created_at)
            : ($message->received_at ?? $message->created_at))->timestamp;
    }
}
