<?php

namespace App\Console\Commands;

use App\Models\ContactRequest;
use App\Support\TelegramStartCommand;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ArchiveTelegramStartDialogs extends Command
{
    protected $signature = 'inbox:archive-telegram-start {--apply : Archive the matching conversations}';

    protected $description = 'Find or archive Telegram conversations that contain only /start commands';

    public function handle(): int
    {
        $apply = $this->option('apply');
        $count = 0;

        $candidates = ContactRequest::query()->activeInbox()
            ->where('external_source', 'telegram_bot')->where('message', 'like', '/start%');

        foreach ($candidates->lazyById(100) as $candidate) {
            $count += (int) DB::transaction(function () use ($candidate, $apply): bool {
                $lead = ContactRequest::query()->activeInbox()->whereKey($candidate->id)
                    ->where('external_source', 'telegram_bot')->lockForUpdate()->first();

                if (! $lead || ! collect(preg_split('/\R+/', trim($lead->message)))
                    ->every(TelegramStartCommand::matches(...))) {
                    return false;
                }

                foreach ($lead->leadMessages()->cursor() as $message) {
                    if ($message->direction === 'outgoing' || ! collect(preg_split('/\R+/', trim($message->body)))
                        ->every(TelegramStartCommand::matches(...))) {
                        return false;
                    }
                }

                if ($apply) {
                    $lead->update(['archived_at' => now(), 'needs_attention' => false]);
                }

                return true;
            }, 3);
        }

        $metric = $apply ? 'archived' : 'matched';
        $this->line("metric.telegram_start.{$metric}={$count}");

        return self::SUCCESS;
    }
}
