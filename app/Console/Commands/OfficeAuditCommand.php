<?php

namespace App\Console\Commands;

use App\Services\OfficeAudit\OfficeAudit;
use App\Services\OfficeAudit\OfficeAuditOptions;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

final class OfficeAuditCommand extends Command
{
    protected $signature = 'crm:office-audit
        {--scope=all : mail|orders|suppliers|all}
        {--mailbox=* : Явно выбранные ID рабочих ящиков; личные и служебные исключены}
        {--order= : ID розничного заказа либо retail:ID / b2b:ID}
        {--supplier= : Числовой ID поставщика}
        {--since= : Начало UTC/ISO 8601, по умолчанию 7 дней назад}
        {--until= : Конец UTC/ISO 8601, по умолчанию сейчас; максимум 90 дней}
        {--limit=100 : От 1 до 500 строк на набор и на вывод}
        {--format=table : table|json}';

    protected $description = 'Read-only аудит CRM: ограниченная выборка, доказательства и рекомендации без действий';

    public function handle(OfficeAudit $audit): int
    {
        try {
            if (! in_array($this->option('format'), ['table', 'json'], true)) {
                throw new InvalidArgumentException('format: table или json.');
            }
            $options = OfficeAuditOptions::from($this->options());
            $result = $audit->run($options);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } catch (Throwable) {
            // Query exceptions can contain bindings, data and credentials. Do not log them here.
            $this->error('Аудит не завершён. Проверьте совместимость схемы и доступ к БД. Действия не выполнялись.');

            return self::FAILURE;
        }
        if ($this->option('format') === 'json') {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->line('Только чтение. Отчёт не разрешает действия. Выборка не доказывает отсутствие проблем вне её границ.');
            $this->table(['Набор', 'Прочитано', 'Ограничен', 'Пропущен'], collect($result['coverage'])->map(fn ($v, $k) => [$k, $v['rows'], $v['truncated'] ? 'да' : 'нет', $v['skipped'] ?? ''])->all());
            $this->table(['Сущность', 'Код', 'Доказательство', 'Владелец ID', 'Срок', 'Рекомендация', 'Ссылка'], array_map(fn ($v) => [$v['entity'].':'.$v['id'], $v['code'], json_encode($v['evidence'], JSON_UNESCAPED_UNICODE), $v['owner_id'] ?? '—', $v['due_at'] ?? 'не задан', $v['recommended_action'], $v['url']], $result['findings']));
            $this->line('Найдено в выборке: '.$result['findings_detected_in_sample'].'; выведено: '.$result['findings_returned'].($result['findings_truncated'] ? ' (вывод ограничен)' : ''));
        }

        return self::SUCCESS;
    }
}
