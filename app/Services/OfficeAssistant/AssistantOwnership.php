<?php

namespace App\Services\OfficeAssistant;

use App\Jobs\OfficeAssistant\NotifyAssistantClaimed;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AssistantOwnership
{
    public const SERVICE_KEY = 'ai_order_manager';

    public const OPEN = ['new', 'in_progress', 'waiting_customer', 'waiting_manager'];

    public function running(): bool
    {
        if (! config('office_assistant.enabled')) {
            return false;
        }

        return in_array(DB::table('office_assistant_controls')->where('id', 1)->value('paused'), [false, 0, '0'], true);
    }

    public function enabledFor(CrmMailThread $thread): bool
    {
        return ($this->running() || app(AssistantPilotScope::class)->thread($thread->id)) && $this->allowedMailbox($thread);
    }

    public function allowedMailbox(CrmMailThread $thread): bool
    {
        return config('office_assistant.enabled') && config('office_assistant.start_at')
            && in_array((int) $thread->mailbox_id, config('office_assistant.mailbox_ids', []), true)
            && $thread->mailbox?->is_enabled && ! $thread->mailbox->isPersonal() && ! $thread->mailbox->isServiceMailbox();
    }

    public function isOpen(CrmMailThread $thread): bool
    {
        return ! $thread->trashed() && in_array($thread->status, self::OPEN, true) && ! in_array($thread->sales_stage, ['won', 'lost'], true);
    }

    public function owned(OfficeAssistantCase $case, CrmMailThread $thread): bool
    {
        return $this->enabledFor($thread) && $this->isOpen($thread) && (int) $thread->assigned_user_id === (int) $case->assistant_id;
    }

    public function claim(int $threadId, ?string $identityUnp = null): ?OfficeAssistantCase
    {
        if (! $this->running() && ! app(AssistantPilotScope::class)->thread($threadId)) {
            return null;
        }

        return DB::transaction(function () use ($threadId, $identityUnp) {
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->find($threadId);
            if (! $thread || ! $this->enabledFor($thread) || ! $this->isOpen($thread) || $thread->order_id || $thread->supplier_order_request_id || $thread->commercialDocuments()->exists()) {
                return null;
            }
            if (app(AssistantConversationGuard::class)->inspect($thread)) {
                return null;
            }
            if (app(AssistantIntakeReview::class)->enabled() && app(AssistantIntakeReview::class)->existing($thread, $identityUnp)) {
                return null;
            }
            $assistant = User::where('service_key', self::SERVICE_KEY)->where('is_active', false)->where('role', 'client')->first();
            if (! $assistant) {
                return null;
            }
            $owner = $thread->assigned_user_id;
            $former = (int) config('office_assistant.former_manager_id');
            if ($owner && (int) $owner !== $assistant->id && (! $former || (int) $owner !== $former)) {
                return null;
            }
            if (config('mail_intent.enabled') || app(AssistantPilotScope::class)->active()) {
                $latest = $thread->messages()->where('direction', 'incoming')->reorder()->orderByDesc('received_at')->orderByDesc('id')->first();
                if (! $latest || (app(AssistantPilotScope::class)->active() && ! app(AssistantPilotScope::class)->message($latest->id)) || ($latest->metadata['closed_prior_to_ingest'] ?? false) || app(MailMeaning::class)->inspect($latest)['category'] !== 'customer_request') {
                    return null;
                }
            }
            $case = OfficeAssistantCase::where('mail_thread_id', $thread->id)->lockForUpdate()->first();
            if ($case && $case->assistant_id !== $assistant->id) {
                return null;
            }
            if ($case && (int) $owner === $assistant->id) {
                return $case;
            }
            // Re-check the owner in the UPDATE as well as under the row lock.
            $changed = DB::table('crm_mail_threads')->where('id', $thread->id)->when($owner, fn ($q) => $q->where('assigned_user_id', $owner), fn ($q) => $q->whereNull('assigned_user_id'))
                ->update(['assigned_user_id' => $assistant->id, 'status' => 'in_progress', 'next_follow_up_at' => now()->addDay(), 'follow_up_note' => 'Разбор виртуальным ассистентом', 'updated_at' => now()]);
            if (! $changed && (int) $owner !== $assistant->id) {
                return null;
            }
            if ($case) {
                $case->drafts()->whereIn('state', ['review', 'mail_draft'])->update(['state' => 'superseded', 'updated_at' => now()]);
                $case->update(['previous_owner_id' => $owner, 'claimed_at' => now(), 'state' => 'new', 'version' => $case->version + 1, 'processed_message_id' => null, 'input_hash' => null, 'payload' => null, 'last_error' => null]);
            } else {
                $case = OfficeAssistantCase::create(['mail_thread_id' => $thread->id, 'assistant_id' => $assistant->id, 'previous_owner_id' => $owner, 'claimed_at' => now(), 'state' => 'new']);
            }
            DB::table('office_assistant_events')->insert(['case_id' => $case->id, 'event_key' => 'claimed:'.$case->id.':'.$case->version, 'type' => 'claimed', 'actor_id' => $assistant->id, 'evidence' => json_encode(['previous_owner_id' => $owner, 'mail_thread_id' => $thread->id]), 'created_at' => now(), 'updated_at' => now()]);
            if ((int) $owner !== $assistant->id && ! app(AssistantPilotScope::class)->active()) {
                NotifyAssistantClaimed::dispatch($case->id)->onQueue('office-assistant')->afterCommit();
            }

            return $case;
        }, 3);
    }
}
