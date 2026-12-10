<?php

namespace App\Console\Commands;

use App\Services\OfficeAssistant\AssistantPilotAutostart;
use Illuminate\Console\Command;

final class AssistantPilotAutostartCommand extends Command
{
    protected $signature = 'crm:assistant-pilot-autostart {--run : Один серверный тик подтверждённого пилота; без флага только статус}';

    protected $description = 'Выключенный по умолчанию серверный запуск существующего пилота, общий лимит 5';

    public function handle(AssistantPilotAutostart $autostart): int
    {
        try {
            $result = $this->option('run') ? $autostart->run() : $autostart->status();
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Автозапуск пилота не выполнен. Проверьте конфигурацию и журнал; пауза и граница не изменялись.');

            return self::FAILURE;
        }
    }
}
