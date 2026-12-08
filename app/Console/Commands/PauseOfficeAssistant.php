<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PauseOfficeAssistant extends Command
{
    protected $signature = 'crm:assistant-pause {--resume : Снять аварийную паузу после настройки и разрешения пилота}';

    protected $description = 'Остановить новые назначения и подготовку ассистентом во всех процессах CRM';

    public function handle(): int
    {
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => ! $this->option('resume')]);
        $this->info($this->option('resume') ? 'Пауза снята. Разрешения ящиков и действий продолжают действовать.' : 'Ассистент остановлен. Новые назначения, подготовка и отправка его черновиков заблокированы.');

        return self::SUCCESS;
    }
}
