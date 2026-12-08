<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\OfficeAssistant\FiveMessagePilot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AssistantFiveMessagePilot extends Command
{
    protected $signature = 'crm:assistant-pilot {--prepare : Зафиксировать границу новых писем, без обработки} {--process : Обработать доступные новые письма в пределах общего лимита 5} {--actor=}';

    protected $description = 'Отдельный пилот: всего 5 новых писем, общая очередь остаётся на паузе, только внутренние черновики';

    public function handle(FiveMessagePilot $pilot): int
    {
        try {
            if ($this->option('prepare') && $this->option('process')) {
                throw new \RuntimeException('Подготовка и обработка — отдельные действия.');
            }
            if ($this->option('prepare') || $this->option('process')) {
                $actor = User::findOrFail($this->option('actor'));
                if ($this->option('prepare')) {
                    $pilot->prepare($actor);
                } else {
                    $this->info('Проверено новых писем: '.$pilot->process($actor));
                }
            }
            $p = DB::table('office_assistant_pilots')->where('id', 1)->first();
            $this->line(json_encode(['state' => $p->state, 'after_message_id' => $p->after_message_id, 'used' => $p->used_count, 'limit' => FiveMessagePilot::LIMIT, 'remaining' => max(0, FiveMessagePilot::LIMIT - $p->used_count), 'entries' => DB::table('office_assistant_pilot_entries')->orderBy('slot')->get(['slot', 'thread_id', 'state', 'reason'])->all()], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e instanceof \RuntimeException ? $e->getMessage() : 'Пилот не выполнен. Проверьте доступ и состояние.');

            return self::FAILURE;
        }
    }
}
