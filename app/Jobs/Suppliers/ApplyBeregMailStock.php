<?php

namespace App\Jobs\Suppliers;

use App\Models\CrmMailMessage;
use App\Services\Suppliers\BeregMailStockImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Runs on the assistant's existing «office-assistant» queue; the standard import takes minutes, not seconds. */
final class ApplyBeregMailStock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public int $timeout = 1800;

    public function __construct(public int $messageId) {}

    public function handle(BeregMailStockImport $import): void
    {
        $message = CrmMailMessage::query()->find($this->messageId);
        if (! $message) {
            return;
        }
        $result = $import->run($message);
        if (($result['state'] ?? null) === 'busy') {
            $this->release(600); // another applying run holds the lock: try again later, not an exception
        }
    }
}
