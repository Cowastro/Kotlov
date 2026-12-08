<?php

namespace App\Console\Commands;

use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Services\OfficeAssistant\AssistantConversationGuard;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AuditAssistantReplies extends Command
{
    protected $signature = 'crm:assistant-audit-replies';

    protected $description = 'Только чтение: назначения из журнала, сделанные после ответа сотрудника';

    public function handle(AssistantConversationGuard $guard): int
    {
        $rows = [];
        OfficeAssistantCase::whereIn('id', DB::table('office_assistant_events')->where('type', 'claimed')->select('case_id'))
            ->orderBy('id')->each(function (OfficeAssistantCase $case) use ($guard, &$rows): void {
                $thread = CrmMailThread::withTrashed()->find($case->mail_thread_id);
                if (! $thread) {
                    return;
                }
                $claims = DB::table('office_assistant_events')->where('case_id', $case->id)->where('type', 'claimed')->get();
                $claimEvidence = [];
                foreach ($claims as $claim) {
                    $evidence = $guard->inspect($thread, Carbon::parse($claim->created_at, config('app.timezone')));
                    if ($evidence) {
                        $claimEvidence[] = ['event_id' => $claim->id, 'claimed_at' => $claim->created_at, 'reason' => $evidence];
                    }
                }
                if (! $claimEvidence) {
                    return;
                }
                $rows[] = [
                    'thread_id' => $thread->id,
                    'url' => url('/admin/crm-mail-threads/'.$thread->id),
                    'case_id' => $case->id,
                    'claimed_at' => $case->claimed_at->toIso8601String(),
                    'claim_event_ids' => DB::table('office_assistant_events')->where('case_id', $case->id)->where('type', 'claimed')->pluck('id')->all(),
                    'previous_owner_id' => $case->previous_owner_id,
                    'current_owner_id' => $thread->assigned_user_id,
                    'still_assistant_owned' => (int) $thread->assigned_user_id === (int) $case->assistant_id,
                    'reason_at_claim' => $claimEvidence[0]['reason'],
                    'claim_evidence' => $claimEvidence,
                    'current_reason' => $guard->inspect($thread),
                ];
            });
        $this->line(json_encode(['read_only' => true, 'count' => count($rows), 'cards' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
