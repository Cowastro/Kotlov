<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** One non-renewable five-message trial. Only an explicit operator command consumes slots. */
final class FiveMessagePilot
{
    public const LIMIT = 5;

    public function prepare(User $actor): object
    {
        return DB::transaction(function () use ($actor) {
            $this->assertPaused($actor);
            $pilot = DB::table('office_assistant_pilots')->where('id', 1)->lockForUpdate()->first();
            if ($pilot->state !== 'disabled') {
                return $pilot;
            }
            $ids = $this->mailboxes($actor);
            if (! $ids) {
                throw new RuntimeException('Нет разрешённых общих ящиков.');
            }
            DB::table('office_assistant_pilots')->where('id', 1)->update(['state' => 'prepared', 'started_at' => now(), 'after_message_id' => (int) CrmMailMessage::reorder()->orderByDesc('id')->lockForUpdate()->value('id'), 'mailbox_ids' => json_encode($ids), 'actor_id' => $actor->id, 'updated_at' => now()]);

            return DB::table('office_assistant_pilots')->where('id', 1)->first();
        }, 5);
    }

    /**
     * Move the boundary of a prepared, still unused pilot to the newest existing message, so mail that
     * piled up behind an old boundary is never taken. Only under the global pause, with 0 used slots and
     * no slot rows, under the same pilot row lock as process(). The budget is not reset and nothing is
     * processed. Without $apply it only reports what would change.
     *
     * @return array{applied: bool, state: string, old_after_message_id: int, new_after_message_id: int, skipped_messages: int}
     */
    public function moveBoundary(User $actor, bool $apply): array
    {
        $retries = 0;
        while (true) {
            try {
                return DB::transaction(function () use ($actor, $apply) {
                    $pilot = DB::table('office_assistant_pilots')->where('id', 1)->lockForUpdate()->first();
                    $this->assertPaused($actor);
                    if ($pilot->state !== 'prepared') {
                        throw new RuntimeException('Границу можно сдвинуть только у подготовленного пилота (сейчас: '.$pilot->state.').');
                    }
                    if ((int) $pilot->used_count !== 0 || DB::table('office_assistant_pilot_entries')->where('pilot_id', 1)->exists()) {
                        throw new RuntimeException('Пилот уже начал работу: граница не сдвигается.');
                    }
                    $old = (int) $pilot->after_message_id;
                    $new = max($old, (int) CrmMailMessage::reorder()->orderByDesc('id')->lockForUpdate()->value('id'));
                    $skipped = CrmMailMessage::whereIn('mailbox_id', json_decode($pilot->mailbox_ids, true) ?: [])->where('direction', 'incoming')
                        ->where('id', '>', $old)->where('id', '<=', $new)->count();
                    $result = ['applied' => false, 'state' => $pilot->state, 'old_after_message_id' => $old, 'new_after_message_id' => $new, 'skipped_messages' => $skipped];
                    if (! $apply || $new === $old) {
                        return $result;
                    }
                    $changed = DB::table('office_assistant_pilots')->where('id', 1)->where('state', 'prepared')->where('used_count', 0)
                        ->where('after_message_id', $old)->whereNotExists(DB::table('office_assistant_pilot_entries')->select(DB::raw(1))->where('pilot_id', 1))
                        ->update(['after_message_id' => $new, 'started_at' => now(), 'updated_at' => now()]);
                    if ($changed !== 1) {
                        throw new RuntimeException('Состояние пилота изменилось; граница не сдвинута.');
                    }
                    Log::info('office_assistant.pilot_boundary_moved', ['actor_id' => $actor->id, 'old_after_message_id' => $old, 'new_after_message_id' => $new, 'skipped_messages' => $skipped]);

                    return ['applied' => true] + $result;
                }, 5);
            } catch (QueryException $e) {
                // Same transient lock conflicts as process(): retry after rollback, nothing was written.
                if (! in_array((int) ($e->errorInfo[1] ?? 0), [5, 6, 1205, 1213], true) || ++$retries > 5) {
                    throw $e;
                }
                usleep(random_int(20000, 80000) * $retries);
            }
        }
    }

    public function process(User $actor): int
    {
        $this->assertPaused($actor);
        $count = 0;
        $retries = 0;
        while (true) {
            try {
                if (! $this->next($actor)) {
                    break;
                }
                $count++;
                $retries = 0;
            } catch (QueryException $e) {
                // Retry only transient database lock conflicts after transaction rollback.
                if (! in_array((int) ($e->errorInfo[1] ?? 0), [5, 6, 1205, 1213], true) || ++$retries > 5) {
                    throw $e;
                }
                usleep(random_int(20000, 80000) * $retries);
            }
        }

        return $count;
    }

    private function next(User $actor): bool
    {
        return DB::transaction(function () use ($actor) {
            // All workers serialize on the same row. The conditional increment is an additional hard cap.
            $pilot = DB::table('office_assistant_pilots')->where('id', 1)->lockForUpdate()->first();
            $this->assertPaused($actor);
            if ($pilot->state !== 'prepared' || $pilot->used_count >= self::LIMIT) {
                return false;
            }
            $ids = array_values(array_intersect(json_decode($pilot->mailbox_ids, true), $this->mailboxes($actor)));
            $message = CrmMailMessage::whereIn('mailbox_id', $ids)->where('direction', 'incoming')
                ->where('id', '>', $pilot->after_message_id)->where('received_at', '>=', $pilot->started_at)->where('created_at', '>=', $pilot->started_at)
                ->whereNotIn('id', DB::table('office_assistant_pilot_entries')->select('message_id'))
                // Marketplace notifications are not client mail: never analysed and never charged to the budget.
                // Exact domain or its subdomains only: a foreign domain merely ending in "21vek.by" stays in scope.
                ->where(fn ($q) => $q->whereNull('from_email')->orWhereRaw(
                    'LOWER(TRIM(from_email)) NOT LIKE ? AND LOWER(TRIM(from_email)) NOT LIKE ?',
                    ['%@'.CrmMailThread::MARKETPLACE_MAIL_DOMAIN, '%.'.CrmMailThread::MARKETPLACE_MAIL_DOMAIN],
                ))
                ->reorder()->orderBy('id')->lockForUpdate()->first();
            if (! $message) {
                return false;
            }
            $changed = DB::table('office_assistant_pilots')->where('id', 1)->where('state', 'prepared')->where('used_count', $pilot->used_count)->where('used_count', '<', self::LIMIT)->update(['used_count' => $pilot->used_count + 1, 'updated_at' => now()]);
            if ($changed !== 1) {
                throw new RuntimeException('Pilot reservation changed; retry the command.');
            }
            $entry = DB::table('office_assistant_pilot_entries')->insertGetId(['pilot_id' => 1, 'message_id' => $message->id, 'thread_id' => $message->thread_id, 'slot' => $pilot->used_count + 1, 'state' => 'processing', 'created_at' => now(), 'updated_at' => now()]);
            try {
                // A failed analysis consumes its slot, but no partial ownership/draft changes survive.
                [$state,$reason] = DB::transaction(fn () => $this->analyse($message, $entry));
            } catch (\Throwable) {
                $state = 'error';
                $reason = 'analysis_requires_review';
            }
            DB::table('office_assistant_pilot_entries')->where('id', $entry)->update(['state' => $state, 'reason' => $reason, 'updated_at' => now()]);
            if ($pilot->used_count + 1 === self::LIMIT) {
                DB::table('office_assistant_pilots')->where('id', 1)->update(['state' => 'finished', 'updated_at' => now()]);
            }

            return true;
        }, 5);
    }

    private function analyse(CrmMailMessage $message, int $entry): array
    {
        $thread = CrmMailThread::withTrashed()->lockForUpdate()->find($message->thread_id);
        if (! $thread || ! app(AssistantOwnership::class)->isOpen($thread) || ($message->metadata['closed_prior_to_ingest'] ?? false)) {
            return ['skipped', 'closed_or_missing'];
        }
        $owner = $thread->assigned_user_id;
        $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->value('id');
        if ($owner && (int) $owner !== (int) $assistant && (int) $owner !== (int) config('office_assistant.former_manager_id')) {
            return ['skipped', 'employee_owned'];
        }
        if (OfficeAssistantCase::where('mail_thread_id', $thread->id)->exists() && ! DB::table('office_assistant_pilot_entries')->where('thread_id', $thread->id)->where('state', 'processed')->exists()) {
            return ['skipped', 'existing_case'];
        }
        if (CrmMailAssessment::where('message_id', $message->id)->whereNotNull('approved_at')->exists()) {
            return ['skipped', 'approved_draft_exists'];
        }
        if (! $message->isLatestInThread()) {
            return ['skipped', 'newer_message_exists'];
        }
        if ($reason = app(AssistantConversationGuard::class)->inspect($thread)) {
            return ['skipped', $reason['code']];
        }
        app(AssistantPilotScope::class)->within($message, $entry, fn () => app(AssistantWorkflow::class)->message($message->id));

        return ['processed', null];
    }

    private function mailboxes(User $actor): array
    {
        $actor = $actor->fresh();

        return CrmMailbox::visibleTo($actor)->whereIn('id', config('office_assistant.mailbox_ids', []))->where('is_enabled', true)->whereDoesntHave('users')->whereNotIn(DB::raw('LOWER(TRIM(email))'), array_keys(CrmMailbox::SERVICE_MAILBOXES))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function assertPaused(User $actor): void
    {
        $actor = $actor->fresh();
        if (! $actor?->is_active || ! $actor->isManager() || ! config('office_assistant.enabled') || ! config('office_assistant.start_at') || ! in_array(DB::table('office_assistant_controls')->where('id', 1)->value('paused'), [true, 1, '1'], true)) {
            throw new RuntimeException('Пилот требует действующего менеджера и сохранённой общей паузы.');
        }
    }
}
