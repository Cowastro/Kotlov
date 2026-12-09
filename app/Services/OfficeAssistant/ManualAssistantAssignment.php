<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManualAssistantAssignment
{
    public function assistant(): ?User
    {
        return User::where('service_key', AssistantOwnership::SERVICE_KEY)
            ->where('is_active', false)->where('role', 'client')->where('is_crm_user', false)->first();
    }

    public function available(CrmMailThread $thread, ?User $actor): bool
    {
        return $actor?->is_active && $actor->isManager()
            && $thread->mailbox?->isVisibleTo($actor)
            && app(AssistantOwnership::class)->allowedMailbox($thread)
            && app(AssistantOwnership::class)->isOpen($thread)
            && ! $thread->order_id && ! $thread->supplier_order_request_id
            && ! $thread->commercialDocuments()->exists()
            && (! $thread->assigned_user_id || $thread->assigned_user_id === $actor->id
                || $actor->isAdmin() || $thread->assigned_user_id === $this->assistant()?->id);
    }

    /** Explicit single-card handoff. No jobs, notifications, parsing or pilot changes. */
    public function assign(int $threadId, int $expectedOwnerId, User $actor): OfficeAssistantCase
    {
        return DB::transaction(function () use ($threadId, $expectedOwnerId, $actor): OfficeAssistantCase {
            $actor = $actor->fresh();
            $thread = CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($threadId);
            $assistant = $this->assistant();
            if (! $assistant || ! $this->available($thread, $actor)) {
                throw ValidationException::withMessages(['assigned_user_id' => 'Передача ассистенту недоступна: проверьте доступ, владельца и состояние заявки.']);
            }
            $case = OfficeAssistantCase::where('mail_thread_id', $thread->id)->lockForUpdate()->first();
            if ($case && (int) $case->assistant_id !== $assistant->id) {
                throw ValidationException::withMessages(['assigned_user_id' => 'Заявка связана с другим служебным исполнителем.']);
            }
            if ((int) $thread->assigned_user_id === $assistant->id && $case) {
                return $case;
            }
            if ((int) $thread->assigned_user_id !== $expectedOwnerId) {
                throw ValidationException::withMessages(['assigned_user_id' => 'Ответственный уже изменился. Обновите карточку.']);
            }
            $previous = $thread->assigned_user_id;
            if ((int) $thread->assigned_user_id !== $assistant->id) {
                $changed = DB::table('crm_mail_threads')->where('id', $thread->id)
                    ->when($previous, fn ($q) => $q->where('assigned_user_id', $previous), fn ($q) => $q->whereNull('assigned_user_id'))
                    ->update(['assigned_user_id' => $assistant->id, 'updated_at' => now()]);
                if (! $changed) {
                    throw ValidationException::withMessages(['assigned_user_id' => 'Ответственный уже изменился. Обновите карточку.']);
                }
            }
            $case ??= new OfficeAssistantCase(['mail_thread_id' => $thread->id, 'assistant_id' => $assistant->id, 'state' => 'new']);
            $case->fill(['previous_owner_id' => $previous, 'claimed_at' => now()])->save();
            DB::table('office_assistant_events')->insert([
                'case_id' => $case->id, 'event_key' => 'manual-assigned:'.Str::uuid(), 'type' => 'manual_assigned',
                'actor_id' => $actor->id,
                'evidence' => json_encode(['previous_owner_id' => $previous, 'mail_thread_id' => $thread->id, 'processing_started' => false]),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $case;
        }, 3);
    }
}
