<?php

namespace App\Jobs\Suppliers;

use App\Models\CrmMailMessage;
use App\Services\Suppliers\EcokaminMailStockImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ApplyEcokaminMailStock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(public int $messageId)
    {
        $this->onConnection(ApplyBeregMailStock::CONNECTION)->onQueue(ApplyBeregMailStock::QUEUE);
    }

    public function handle(EcokaminMailStockImport $import): void
    {
        if ($message = CrmMailMessage::find($this->messageId)) {
            $import->run($message);
        }
    }
}
