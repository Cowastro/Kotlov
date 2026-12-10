<?php

namespace App\Services\DotReview;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\OfficeAssistantDraft;
use App\Models\User;
use App\Services\OfficeAssistant\CurrentMailText;
use App\Services\OfficeAssistant\MailMeaning;
use App\Services\OfficeAssistant\SupplierReplyLink;
use App\Services\TelegramApi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DotReview
{
    public function configure(User $actor, array $data): DotReviewConnection
    {
        $actor = $actor->fresh();
        abort_unless($actor?->is_active && $actor->isAdmin(), 403);
        $data = Validator::make($data, [
            'enabled' => ['required', 'boolean'], 'mailbox_ids' => ['required', 'array', 'min:1'],
            'mailbox_ids.*' => ['required', 'integer', 'distinct'],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['in:customer_message,supplier_reply'],
            'confirm_channel' => ['accepted'],
        ])->validate();
        foreach ($data['mailbox_ids'] as $id) {
            $box = CrmMailbox::find($id);
            if (! $box?->is_enabled || $box->isPersonal() || $box->isServiceMailbox()) {
                throw ValidationException::withMessages(['mailbox_ids' => 'Разрешены только включённые общие рабочие ящики.']);
            }
        }
        $chat = (string) config('services.telegram.mail_chat_id');
        $api = app(TelegramApi::class);
        $me = $api->getMe();
        $group = $chat !== '' ? $api->getChat($chat) : [];
        if (! ($me['ok'] ?? false) || mb_strtolower($me['result']['username'] ?? '') !== 'kotlov_notbot' || ! ($group['ok'] ?? false)
            || (string) ($group['result']['id'] ?? '') !== $chat
            || ! in_array($group['result']['type'] ?? '', ['group', 'supergroup'], true)) {
            throw ValidationException::withMessages(['confirm_channel' => 'Не удалось подтвердить текущего бота и рабочую группу CRM. Ничего не включено.']);
        }

        return DB::transaction(function () use ($data, $actor, $chat, $me, $group): DotReviewConnection {
            $settings = DotReviewConnection::firstOrCreate(['id' => 1], ['enabled' => false, 'mailbox_ids' => [], 'event_types' => []]);
            $settings = DotReviewConnection::lockForUpdate()->findOrFail(1);
            if ($data['enabled'] && ! $settings->enabled) {
                $settings->after_message_id = CrmMailMessage::max('id') ?? 0;
                $settings->scanned_message_id = $settings->after_message_id;
                $settings->enabled_at = now()->startOfSecond();
            }
            $settings->fill([
                'enabled' => $data['enabled'], 'mailbox_ids' => array_map('intval', $data['mailbox_ids']),
                'event_types' => array_values(array_unique($data['event_types'])),
                'telegram_chat_id' => $chat, 'telegram_bot_id' => (string) $me['result']['id'],
                'telegram_username' => $me['result']['username'] ?? null,
                'telegram_chat_title' => $group['result']['title'] ?? null,
                'verified_at' => now(), 'updated_by' => $actor->id, 'last_error' => null,
            ])->save();

            return $settings;
        });
    }

    public function allowed(CrmMailThread $thread, ?DotReviewConnection $settings = null, bool $requireOpen = true): bool
    {
        $settings ??= DotReviewConnection::settings();
        $thread = CrmMailThread::find($thread->id);
        if (! $thread) {
            return false;
        }
        $box = $thread->mailbox;

        return in_array((int) $thread->mailbox_id, $settings->mailbox_ids ?? [], true)
            && $box?->is_enabled && ! $box->isPersonal() && ! $box->isServiceMailbox()
            && (! $requireOpen || ! in_array($thread->status, ['closed', 'spam', 'trash', 'draft'], true))
            && ! $thread->trashed();
    }

    public function excluded(CrmMailMessage $message): bool
    {
        $domain = mb_strtolower(trim((string) substr(strrchr((string) $message->from_email, '@') ?: '', 1)));

        return $domain === '21vek.by' || str_ends_with($domain, '.21vek.by')
            || CrmMailThread::isMarketplaceEmail($message->thread?->participant_email);
    }

    public function canAccess(DotReviewTask $task, ?User $actor): bool
    {
        $actor = $actor?->fresh();
        $task = $task->fresh(['thread.mailbox', 'sourceThread.mailbox', 'message']);

        return $task && $actor?->is_active && $actor->isManager()
            && CrmMailThread::visibleTo($actor)->whereKey($task->thread_id)->exists()
            && CrmMailThread::visibleTo($actor)->whereKey($task->source_thread_id)->exists()
            && $this->allowed($task->thread, requireOpen: false) && $this->allowed($task->sourceThread, requireOpen: false)
            && $task->message && $task->message->thread_id === $task->source_thread_id
            && ! $this->excluded($task->message);
    }

    public function suppressesLegacy(CrmMailMessage $message): bool
    {
        if (! $message->exists || $this->excluded($message)) {
            return false;
        }
        $settings = DotReviewConnection::settings();

        // No fallback to a body preview during pause, a transport error or a retry.
        return filled($settings->telegram_chat_id)
            && in_array((int) $message->mailbox_id, $settings->mailbox_ids ?? [], true);
    }

    public function incoming(int $messageId): ?DotReviewTask
    {
        $settings = DotReviewConnection::settings();
        $message = CrmMailMessage::find($messageId);
        if (! $settings->enabled || ! $settings->enabled_at || ! $message
            || $message->id <= $settings->after_message_id || $message->direction !== 'incoming'
            || ! $message->received_at || $message->received_at->lt($settings->enabled_at)
            || $message->created_at->lt($settings->enabled_at) || $this->excluded($message)
            || ! $message->thread || ! $this->allowed($message->thread, $settings)) {
            return null;
        }
        $history = $message->thread->messages()->where('id', '!=', $message->id)->reorder()->latest('id')->limit(20)->get()->map(fn ($m) => ['id' => $m->id, 'direction' => $m->direction, 'text' => app(CurrentMailText::class)->extract($m)['new_text']])->all();
        $meaning = app(MailMeaning::class)->inspect($message, $history ?: [['id' => 0, 'direction' => 'context', 'text' => '']]);
        $type = match ($meaning['category']) {
            'customer_request', 'document', 'complaint', 'cancellation', 'unclear' => 'customer_message', 'supplier_reply' => 'supplier_reply', default => null,
        };
        $link = app(SupplierReplyLink::class)->inspect($message);
        if ($link['candidate_thread_ids'] || $this->supplierRoot($message->thread) || app(DotMailLinks::class)->inspectIncoming($message)) {
            $type = 'supplier_reply';
        }
        if (! $type || ! in_array($type, $settings->event_types, true)) {
            return null;
        }

        return $this->create($message, $type);
    }

    public function request(CrmMailThread $thread, User $actor): DotReviewTask
    {
        $actor = $actor->fresh();
        abort_unless($actor?->is_active && $actor->isManager()
            && CrmMailThread::visibleTo($actor)->whereKey($thread->id)->exists(), 403);
        $settings = DotReviewConnection::settings();
        abort_unless($settings->enabled && $this->allowed($thread, $settings), 403);
        $message = $thread->messages()->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->first();
        abort_unless($message && ! $this->excluded($message), 403);

        return $this->create($message, 'manual_review', $actor);
    }

    private function supplierRoot(CrmMailThread $thread): ?int
    {
        if ($thread->source_thread_id && ($thread->supplier_id || $thread->supplier_order_request_id
        )) {
            return (int) $thread->source_thread_id;
        }
        $roots = OfficeAssistantDraft::where('kind', 'supplier_request')->where('mail_thread_id', $thread->id)
            ->with('officeCase')->get()->pluck('officeCase.mail_thread_id')->filter()->unique()->values();

        return $roots->count() === 1 ? (int) $roots->first() : null;
    }

    private function create(CrmMailMessage $message, string $type, ?User $actor = null): DotReviewTask
    {
        return DB::transaction(function () use ($message, $type, $actor): DotReviewTask {
            $message = CrmMailMessage::lockForUpdate()->findOrFail($message->id);
            $link = app(SupplierReplyLink::class)->inspect($message);
            $root = $this->supplierRoot($message->thread);
            $messageLink = app(DotMailLinks::class)->inspectIncoming($message);
            $explicit = (bool) ($message->thread->source_thread_id && $root);
            if (! $root && $link['automatic'] && count($link['candidate_thread_ids']) === 1) {
                $branch = CrmMailThread::find($link['candidate_thread_ids'][0]);
                $root = $branch ? $this->supplierRoot($branch) : null;
                $explicit = (bool) $root;
            } elseif ($root && ! $explicit) {
                $explicit = $link['automatic'];
            }
            if (! $root && ($messageLink['automatic'] ?? false)) {
                $root = $messageLink['root_id'];
                $explicit = true;
            }
            $target = $root && $explicit ? CrmMailThread::find($root) : $message->thread;
            if (! $target || ! $this->allowed($target) || CrmMailThread::isMarketplaceEmail($target->participant_email)) {
                $target = $message->thread;
                $explicit = false;
            }
            abort_unless($target && $this->allowed($target)
                && ! CrmMailThread::isMarketplaceEmail($target->participant_email), 403);
            if ($actor) {
                abort_unless(CrmMailThread::visibleTo($actor)->whereKey($target->id)->exists(), 403);
            }

            return DotReviewTask::firstOrCreate(['message_id' => $message->id], [
                'thread_id' => $target->id, 'source_thread_id' => $message->thread_id,
                'event_type' => $type, 'link_state' => $type === 'supplier_reply' && ! $explicit ? 'review' : 'explicit',
                'link_note' => $type === 'supplier_reply' && ! $explicit ? 'Связь с исходной сделкой не подтверждена. Проверьте отдельную входящую ветку; совпадения по теме недостаточно.' : null,
                'requested_by' => $actor?->id,
            ]);
        });
    }

    public function captureMissing(int $limit = 50): int
    {
        $settings = DotReviewConnection::settings();
        if (! $settings->enabled || ! $settings->enabled_at) {
            return 0;
        }
        $ids = CrmMailMessage::where('id', '>', max($settings->after_message_id, $settings->scanned_message_id))
            ->orderBy('id')->limit(min(50, max(1, $limit)))->pluck('id');
        foreach ($ids as $id) {
            $this->incoming((int) $id);
            DotReviewConnection::whereKey(1)->where('scanned_message_id', '<', $id)->update(['scanned_message_id' => $id]);
        }

        return $ids->count();
    }

    public function opened(DotReviewTask $task, User $actor): void
    {
        abort_unless($this->canAccess($task, $actor), 403);
        if (! $task->opened_at) {
            $task->update(['opened_at' => now(), 'opened_by' => $actor->id]);
        }
        DotReviewConnection::whereKey(1)->update(['last_opened_at' => now()]);
        // Opening is a receipt only. Never marks the task ready.
    }
}
