<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\OfficeAssistant\AssistantSelectedPreview;
use App\Services\OfficeAssistant\FiveMessagePilot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AssistantFiveMessagePilot extends Command
{
    protected $signature = 'crm:assistant-pilot {--prepare : Зафиксировать границу новых писем, без обработки} {--process : Обработать доступные новые письма в пределах общего лимита 5} {--actor=} {--preview : Только read-only предпросмотр явно выбранных свежих карточек} {--thread=* : Явно выбранные ID карточек, от 1 до 5} {--since= : Нижняя граница свежих писем, ISO 8601 с часовым поясом} {--move-boundary : Сдвинуть границу неиспользованного подготовленного пилота на последнее письмо; без --apply только показ} {--apply : Записать сдвиг границы}';

    protected $description = 'Отдельный пилот: всего 5 новых писем, общая очередь остаётся на паузе, только внутренние черновики';

    public function handle(FiveMessagePilot $pilot): int
    {
        try {
            if ($this->option('apply') && ! $this->option('move-boundary')) {
                throw new \RuntimeException('--apply применяется только вместе с --move-boundary.');
            }
            if ($this->option('move-boundary')) {
                if ($this->option('prepare') || $this->option('process') || $this->option('preview') || $this->option('thread') || $this->option('since')) {
                    throw new \RuntimeException('Сдвиг границы — отдельное действие.');
                }
                $result = $pilot->moveBoundary(User::findOrFail($this->option('actor')), (bool) $this->option('apply'));
                $this->line(json_encode(['dry_run' => ! $this->option('apply')] + $result, JSON_UNESCAPED_UNICODE));
                $this->line('metric.assistant_pilot_boundary.applied='.(int) $result['applied']);
                $this->line('metric.assistant_pilot_boundary.old_after_message_id='.$result['old_after_message_id']);
                $this->line('metric.assistant_pilot_boundary.new_after_message_id='.$result['new_after_message_id']);
                $this->line('metric.assistant_pilot_boundary.skipped_messages='.$result['skipped_messages']);

                return self::SUCCESS;
            }
            if ($this->option('preview')) {
                if ($this->option('prepare') || $this->option('process')) {
                    throw new \RuntimeException('Предпросмотр нельзя совмещать с подготовкой или обработкой.');
                }
                $result = app(AssistantSelectedPreview::class)->run($this->option('thread'), (string) $this->option('since'), (int) $this->option('actor'));
                $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            if ($this->option('thread') || $this->option('since')) {
                throw new \RuntimeException('Явные карточки и граница разрешены только вместе с --preview.');
            }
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
            // Ids and counts only, safe for the GitHub Actions log.
            $this->line('metric.assistant_pilot.state_'.preg_replace('/[^a-z_]/', '', (string) $p->state).'=1');
            $this->line('metric.assistant_pilot.used='.(int) $p->used_count);
            $this->line('metric.assistant_pilot.after_message_id='.(int) $p->after_message_id);
            $this->line('metric.assistant_pilot.entries='.DB::table('office_assistant_pilot_entries')->count());
            $this->line('metric.assistant_pilot.paused='.(int) in_array(DB::table('office_assistant_controls')->where('id', 1)->value('paused'), [true, 1, '1'], true));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e instanceof \RuntimeException ? $e->getMessage() : 'Пилот не выполнен. Проверьте доступ и состояние.');

            return self::FAILURE;
        }
    }
}
