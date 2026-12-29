<?php

namespace App\Console\Commands;

use App\Services\PriceList\SupplierPriceDiff;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

final class SupplierPriceDiffCommand extends Command
{
    protected $signature = 'supplier:price-diff
        {supplier : Код поставщика}
        {--import-id= : Версия (ID supplier_price_imports); по умолчанию последняя}
        {--previous-id= : Предыдущая версия для сравнения; по умолчанию последняя не failed перед ней}
        {--jump-percent=50 : Порог скачка цены, %}
        {--partial-percent=50 : Версия меньше этой доли базы считается частичной, %}
        {--limit=100 : Строк на категорию в выводе, 1–1000}
        {--format=table : table|json}';

    protected $description = 'Полный read-only diff версии прайса из staging против текущих предложений поставщика. Ничего не применяет.';

    public function handle(SupplierPriceDiff $diff): int
    {
        try {
            if (! in_array($this->option('format'), ['table', 'json'], true)) {
                throw new InvalidArgumentException('format: table или json.');
            }
            $options = ['jump_percent' => $this->number('jump-percent'), 'partial_percent' => $this->number('partial-percent'), 'limit' => (int) $this->number('limit')];
            foreach (['import-id' => 'import_id', 'previous-id' => 'previous_id'] as $option => $key) {
                if ($this->option($option) !== null) {
                    if (! ctype_digit((string) $this->option($option))) {
                        throw new InvalidArgumentException("--$option: положительное целое.");
                    }
                    $options[$key] = (int) $this->option($option);
                }
            }
            $result = $diff->run((string) $this->argument('supplier'), $options);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } catch (Throwable) {
            // Query exceptions can contain bindings and data. Do not print or log them.
            $this->error('Diff не построен. Проверьте схему и доступ к БД. Изменения не выполнялись.');

            return self::FAILURE;
        }

        if ($this->option('format') === 'json') {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $v = $result['version'];
        $this->line('Только чтение. Diff не применяет цены и не разрешает их применение.');
        $this->line("Версия #{$v['import_id']} ({$v['status']}): строк {$v['staged_rows']} из заявленных {$v['declared_rows']}, артикулов {$v['distinct_articles']}, sha256 ".substr($v['content_sha256'], 0, 12));
        $this->line('База: предложений '.$result['baseline']['current_offers'].', предыдущая версия '.($result['baseline']['previous_import_id'] ?? '—'));
        $c = $result['coverage'];
        $this->line($c['percent'] === null
            ? 'Покрытие: недоступно — нет базы для сравнения'
            : "Покрытие базы ({$c['base_source']}): {$c['covered_base_articles']} из {$c['base_unique_articles']} уникальных артикулов = {$c['percent']}%; порог {$c['threshold_percent']}% — сигнал, не доказательство полноты. В версии {$c['version_unique_articles']} уникальных, вне базы {$c['version_articles_not_in_base']}.");
        $this->table(['Категория', 'Строк'], collect($result['counts'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line('Флаги: '.($result['flags'] === [] ? '—' : implode(', ', $result['flags'])));
        $this->line('Готовность: '.$result['apply_readiness'].($result['blocking_flags'] !== [] ? ' ('.implode(', ', $result['blocking_flags']).')' : ''));
        foreach (['price_jump', 'link_conflict', 'currency_mismatch', 'non_positive_price', 'stock_changed', 'quantity_changed', 'quantity_not_comparable', 'price_changed', 'new', 'absent_in_file'] as $category) {
            $d = $result['details'][$category];
            if ($d['total'] === 0) {
                continue;
            }
            $this->line("$category: {$d['total']}".($d['truncated'] ? ' (вывод ограничен)' : ''));
            $this->table(['Артикул', 'Сейчас', 'В версии', 'Δ %', 'Количество'], array_map(fn ($r) => [
                $r['article'],
                $r['current'] ? ($r['current']['price'] ?? '—').' '.$r['current']['currency'].($r['current']['in_stock'] ? ' в наличии' : ' нет') : '—',
                isset($r['staged']) ? $r['staged']['price'].' '.$r['staged']['currency'].($r['staged']['in_stock'] ? ' в наличии' : ' нет') : 'нет в файле',
                $r['delta']['percent'] ?? '',
                $this->quantity($r['quantity']),
            ], $d['rows']));
        }
        $this->line('Не записано в staging: '.implode(', ', $result['not_recorded_in_staging']).'. Отсутствие строки в файле не означает нулевой остаток; количество сравнивается только между двумя записанными числами.');

        return self::SUCCESS;
    }

    /** «20 → 1 (−19)» only for two recorded numbers; otherwise why the comparison is unavailable. */
    private function quantity(array $q): string
    {
        if ($q['comparable']) {
            return $q['old'].' → '.$q['new'].' ('.($q['change'] > 0 ? '+' : ($q['change'] < 0 ? '−' : '±')).abs($q['change']).')';
        }
        $side = fn (?int $value, string $state) => $value ?? match ($state) {
            'absent_from_file' => 'нет в файле', 'no_current_offer' => 'нет предложения', 'derived_from_absence' => 'ноль за отсутствие', default => 'не записано',
        };

        return 'недоступно: '.$side($q['old'], $q['old_state']).' / '.$side($q['new'], $q['new_state']);
    }

    private function number(string $option): float
    {
        $value = (string) $this->option($option);
        if (! is_numeric($value)) {
            throw new InvalidArgumentException("--$option: число.");
        }

        return (float) $value;
    }
}
