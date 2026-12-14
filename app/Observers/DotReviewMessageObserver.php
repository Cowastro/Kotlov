<?php

namespace App\Observers;

use App\Models\CrmMailMessage;
use App\Services\DotReview\DotReview;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;

final class DotReviewMessageObserver implements ShouldHandleEventsAfterCommit
{
    public function created(CrmMailMessage $message): void
    {
        // A durable CRM task, only after commit. No Telegram polling and no assistant claim.
        try {
            app(DotReview::class)->incoming($message->id);
        } catch (\Throwable $error) {
            // The fresh-boundary cursor in crm:dot-signals recovers missed post-commit captures.
            Log::warning('dot_capture_pending', ['message_id' => $message->id, 'error_type' => $error::class]);
        }
    }
}
