<?php

namespace App\Services\Suppliers;

use RuntimeException;

/** Values-only reader. Empty K becomes zero only for an explicitly confirmed supplier profile. */
final class EcokaminStockFile
{
    public function read(string $path, string $date, string $name, bool $allowXls = false, bool $blankIsZero = false): array
    {
        $before = is_file($path) ? hash_file('sha256', $path) : null;
        $table = app(SafeMailWorkbook::class)->read($path);
        if ($before !== $table['sha256']) {
            throw new RuntimeException('Файл изменился во время чтения.');
        }
        if ($table['format'] !== 'Xlsx' && ! ($allowXls && $table['format'] === 'Xls')) {
            throw new RuntimeException('Нужен оригинальный XLSX ЭкоКамина.');
        }
        // Empty error-typed cells in the 1C export are surfaced as #NULL! by PhpSpreadsheet.
        // Preserve them as unknown in every column, including article/name/unit.
        $rows = array_map(fn ($row) => array_map(fn ($v) => $v === '#NULL!' ? null : $v, $row), $table['rows']);
        $column = null;
        $header = false;
        $start = null;
        foreach ($rows as $i => $row) {
            foreach ([2, 3] as $c) {
                if (trim((string) ($row[$c] ?? '')) === 'Номенклатура' && trim((string) ($row[0] ?? '')) === 'Артикул' && trim((string) ($row[6] ?? '')) === 'Ед. изм.') {
                    $column = $c;
                }
                if (mb_strtoupper(trim((string) ($row[$c] ?? ''))) === 'ПРОДУКЦИЯ ЭКОКАМИН') {
                    if ($start !== null) {
                        throw new RuntimeException('Несколько разделов ЭкоКамина.');
                    }
                    $start = $i;
                }
            }
            if (array_slice($row, 7, 4) === ['В наличии', 'В резерве', 'Отгружается', 'Доступно']) {
                $header = true;
            }
        }
        if ($column === null || ! $header || $start === null || mb_strtoupper(trim((string) ($rows[$start][$column] ?? ''))) !== 'ПРОДУКЦИЯ ЭКОКАМИН') {
            throw new RuntimeException('Не подтверждена структура A / C или D / G / H–K и раздел ЭкоКамина.');
        }
        $control = $rows[$start][10] ?? null;
        if (! is_numeric($control) || (float) $control < 0) {
            throw new RuntimeException('В разделе нет контрольного итога «Доступно».');
        }
        $items = [];
        $sum = 0;
        foreach (array_slice($rows, $start + 1, null, true) as $i => $row) {
            $nameValue = trim((string) ($row[$column] ?? ''));
            $unit = trim((string) ($row[6] ?? ''));
            if ($unit === '' || $nameValue === '') {
                continue;
            }
            $available = $row[10] ?? null;
            // Empty K follows the explicitly confirmed blank-is-zero policy.
            if ($available === '#NULL!') {
                $available = null;
            }
            if ($available !== null && $available !== '' && ! is_numeric($available)) {
                throw new RuntimeException('Нечисловое «Доступно», строка '.($i + 1).'.');
            }
            $sum += (float) ($available ?? 0); // reconciliation only; not a stock value for a blank row
            $items[] = ['row' => $i + 1, 'article' => trim((string) ($row[0] ?? '')), 'name' => $nameValue,
                'unit' => $unit, 'source_available' => $available,
                'available' => $available === null || $available === '' ? ($blankIsZero ? 0.0 : null) : max(0, (float) $available)];
        }
        if ($items === [] || abs($sum - (float) $control) > 0.0005) {
            throw new RuntimeException('Неполный файл: сумма строк не совпадает с итогом раздела.');
        }

        return ['as_of_date' => $date, 'source_file' => $name, 'source_sha256' => $table['sha256'],
            'warehouse_code' => 'ecokamin-moscow', 'warehouse_name' => 'Склад Москва', 'delivery_days' => 7,
            'strict_articles' => true, 'available_only' => true, 'blank_is_zero' => $blankIsZero, 'control_available' => (float) $control, 'name_column' => $column === 2 ? 'C' : 'D', 'items' => $items];
    }
}
