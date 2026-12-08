<?php

namespace App\Jobs\OfficeAssistant;

use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Services\OfficeAssistant\AssistantConversationGuard;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantWorkflow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ProcessAssistantMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 120;

    public function __construct(public int $messageId) {}

    public function handle(AssistantWorkflow $workflow): void
    {
        if (! app(AssistantOwnership::class)->running()) {
            $this->release(60);

            return;
        }
        try {
            $workflow->message($this->messageId);
        } catch (\Throwable) {
            throw new \RuntimeException('office_assistant_processing_failed');
        }
        if (! app(AssistantOwnership::class)->running()) {
            $this->release(60);
        }
    }

    public function failed(\Throwable $exception): void
    {
        $message = DB::table('crm_mail_messages')->where('id', $this->messageId)->first(['id', 'thread_id']);
        if (! $message) {
            return;
        }
        $linked = OfficeAssistantDraft::where('mail_thread_id', $message->thread_id)->first();
        $case = $linked?->officeCase ?? OfficeAssistantCase::where('mail_thread_id', $message->thread_id)->first();
        if (! $case) {
            return;
        }
        DB::transaction(function () use ($case) {
            $thread = $case->thread()->lockForUpdate()->first();
            $case = OfficeAssistantCase::lockForUpdate()->find($case->id);
            if ($thread && $case && app(AssistantOwnership::class)->owned($case, $thread) && ! app(AssistantConversationGuard::class)->inspect($thread)) {
                $case->update(['state' => 'error', 'last_error' => 'processing_failed', 'attempts' => $case->attempts + 1]);
            }
        });
    }
}
