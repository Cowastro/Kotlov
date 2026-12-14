<?php

namespace App\Services\DotReview;

use App\Models\CrmMailMessage;
use App\Models\DotReviewConnection;
use App\Models\User;
use App\Services\OfficeAssistant\SupplierReplyLink;
use Illuminate\Support\Collection;

/** Confirmed outgoing MESSAGE links, never the whole mixed supplier mailbox thread. */
final class DotMailLinks
{
    public function requests(int $rootId, User $actor): Collection
    {
        return CrmMailMessage::visibleTo($actor)->where('direction', 'outgoing')->whereNotNull('sent_at')
            ->where('metadata->dot_deal_link->thread_id', $rootId)
            ->whereNotNull('metadata->dot_deal_link->confirmed_by')
            ->whereIn('mailbox_id', DotReviewConnection::settings()->mailbox_ids)->reorder()->orderBy('id')->get()
            ->filter(fn ($m) => $m->thread && app(DotReview::class)->allowed($m->thread, requireOpen: false) && ! app(DotReview::class)->excluded($m));
    }

    public function recipients(CrmMailMessage $request): array
    {
        return collect($request->to ?? [])->map(fn ($r) => mb_strtolower(trim(is_string($r) ? $r : ($r['email'] ?? ''))))->filter()->values()->all();
    }

    public function replies(CrmMailMessage $request, User $actor): Collection
    {
        $id = trim((string) $request->message_id, "<> \t\r\n");
        if ($id === '') {
            return collect();
        }

        return CrmMailMessage::visibleTo($actor)->where('direction', 'incoming')->where('mailbox_id', $request->mailbox_id)
            ->whereIn('in_reply_to', [$id, '<'.$id.'>'])->where('received_at', '>=', $request->sent_at)->reorder()->orderBy('id')->get()
            ->filter(fn ($m) => app(DotReview::class)->allowed($m->thread, requireOpen: false) && ! app(DotReview::class)->excluded($m)
                && in_array(mb_strtolower(trim((string) $m->from_email)), $this->recipients($request), true));
    }

    public function messages(int $rootId, User $actor): Collection
    {
        $result = collect();
        foreach ($this->requests($rootId, $actor) as $request) {
            $result->push($request);
            $result = $result->concat($this->replies($request, $actor));
        }

        return $result->unique('id')->values();
    }

    public function inspectIncoming(CrmMailMessage $message): ?array
    {
        $direct = trim((string) $message->in_reply_to, "<> \t\r\n");
        $ids = app(SupplierReplyLink::class)->ids((string) $message->in_reply_to.' '.(string) ($message->metadata['references'] ?? ''));
        if (! $ids) {
            return null;
        }
        $variants = array_merge($ids, array_map(fn ($id) => '<'.$id.'>', $ids));
        $requests = CrmMailMessage::where('mailbox_id', $message->mailbox_id)->where('direction', 'outgoing')->whereNotNull('sent_at')
            ->whereIn('message_id', $variants)->whereNotNull('metadata->dot_deal_link->confirmed_by')->get();
        $roots = $requests->pluck('metadata.dot_deal_link.thread_id')->filter()->unique();
        if ($roots->count() !== 1) {
            return $requests->isNotEmpty() ? ['root_id' => null, 'automatic' => false] : null;
        }
        $known = $requests->first(fn ($r) => $direct !== '' && trim((string) $r->message_id, '<> ') === $direct
            && in_array(mb_strtolower(trim((string) $message->from_email)), $this->recipients($r), true));
        $forward = preg_match('/^(?:fw|fwd|пересылка)\s*:/iu', trim((string) $message->subject))
            || preg_match('/forwarded message|пересылаемое сообщение/iu', mb_substr((string) $message->text_body, 0, 1000));

        return ['root_id' => (int) $roots->first(), 'automatic' => (bool) ($known && ! $forward)];
    }
}
