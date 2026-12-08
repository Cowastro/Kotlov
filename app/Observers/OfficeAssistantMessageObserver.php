<?php

namespace App\Observers;

use App\Jobs\OfficeAssistant\ProcessAssistantMessage;
use App\Models\CrmMailMessage;
use App\Services\OfficeAssistant\AssistantOwnership;
use Carbon\Carbon;

final class OfficeAssistantMessageObserver
{
    public function created(CrmMailMessage $message): void
    {
        if (app(AssistantOwnership::class)->running() && config('office_assistant.enabled') && $message->thread && app(AssistantOwnership::class)->allowedMailbox($message->thread) && $message->direction === 'incoming' && config('office_assistant.start_at') && $message->created_at->gte(Carbon::parse(config('office_assistant.start_at')))) {
            ProcessAssistantMessage::dispatch($message->id)->onQueue('office-assistant')->afterCommit();
        }
    }

    public function updated(CrmMailMessage $message): void
    {
        if (app(AssistantOwnership::class)->running() && config('office_assistant.enabled') && $message->thread && app(AssistantOwnership::class)->allowedMailbox($message->thread) && $message->wasChanged('direction') && $message->direction === 'outgoing') {
            ProcessAssistantMessage::dispatch($message->id)->onQueue('office-assistant')->afterCommit();
        }
    }
}
