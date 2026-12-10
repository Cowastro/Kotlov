<?php

namespace App\Console\Commands;

use App\Services\DotReview\DotSignals;
use Illuminate\Console\Command;

final class SendDotReviewSignals extends Command
{
    protected $signature = 'crm:dot-signals {--limit=10}';

    protected $description = 'Сохранить пропущенные свежие задания и доставить только ID/ссылки через существующий Telegram. Не разбирает письма и не снимает паузу.';

    public function handle(DotSignals $signals): int
    {
        $this->line('signals_sent='.$signals->tick((int) $this->option('limit')));

        return self::SUCCESS;
    }
}
