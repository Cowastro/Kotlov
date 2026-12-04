<?php

namespace App\Jobs;

use App\Services\Integrations\OneCBridge\OneCOrderReadyTelegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendOneCOrderReadyToTelegram implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly string $deliveryId) {}

    public function handle(OneCOrderReadyTelegram $sender): void
    {
        if (app()->environment('testing') && ! config('services.telegram.allow_in_tests', false)) {
            return;
        }
        $sender->send($this->deliveryId);
    }
}
