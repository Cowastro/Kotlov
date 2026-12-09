<?php

namespace App\Jobs\Suppliers;

use App\Models\CrmMailMessage;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\Suppliers\BeregMailStockImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs the standard Чистый берег import for one letter. Own connection and queue («supplier-mail»):
 * retry_after 2400 s outlives the 1800 s timeout, so a running import is never handed to a second worker,
 * and the minutes-long import never holds up the assistant's customer mail on «office-assistant».
 * The assistant's global pause holds the job; the five-letter pilot limit is not touched.
 */
final class ApplyBeregMailStock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONNECTION = 'supplier-mail';

    public const QUEUE = 'supplier-mail';

    /** Busy lock or pause: try again after this many seconds, until retryUntil(). */
    public const RETRY_SECONDS = 600;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 1800;

    public function __construct(public int $messageId)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    /** Busy and paused retries end here; then a person gets the letter as an exception. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(BeregMailStockImport $import): void
    {
        $message = CrmMailMessage::query()->find($this->messageId);
        if (! $message) {
            return;
        }
        if (! app(AssistantOwnership::class)->running()) {
            $this->release(self::RETRY_SECONDS); // the assistant's global pause holds supplier imports too

            return;
        }
        $result = $import->run($message);
        if (($result['state'] ?? null) === 'busy') {
            $this->release(self::RETRY_SECONDS); // another applying run holds the lock: not an exception
        }
    }

    public function failed(\Throwable $exception): void
    {
        $message = CrmMailMessage::query()->find($this->messageId);
        if ($message) {
            app(BeregMailStockImport::class)->giveUp($message, 'Импорт из письма не выполнен: '.class_basename($exception).'. Проверьте журнал и примените файл вручную.');
        }
    }
}
