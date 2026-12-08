<?php

namespace App\Console\Commands;

use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Services\OfficeAssistant\MailMeaning;
use Illuminate\Console\Command;

final class PreviewMailMeaning extends Command
{
    protected $signature = 'crm:mail-meaning-preview {--message=} {--thread=}';

    protected $description = 'Разобрать ровно одно письмо без записей и отправки; вывод содержит данные переписки, только для приватного просмотра';

    public function handle(MailMeaning $meaning): int
    {
        if ((bool) $this->option('message') === (bool) $this->option('thread')) {
            $this->error('Укажите ровно один ID письма или карточки.');

            return self::INVALID;
        }
        $message = $this->option('message') ? CrmMailMessage::where('direction', 'incoming')->find($this->option('message')) : CrmMailThread::find($this->option('thread'))?->messages()->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->first();
        if (! $message) {
            $this->error('Входящее письмо не найдено.');

            return self::FAILURE;
        }
        $this->line(json_encode($meaning->inspect($message), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
