<?php

namespace App\Services\Suppliers;

use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

final class SafeMailWorkbook
{
    public function read(string $path, ?string $sheetName = null): array
    {
        if (! is_file($path) || filesize($path) > 10000000) {
            throw new RuntimeException('Таблица недоступна или превышает 10 МБ.');
        }
        $type = IOFactory::identify($path);
        if (! in_array($type, ['Xls', 'Xlsx'], true)) {
            throw new RuntimeException('Файл не является настоящей таблицей XLS/XLSX.');
        }
        $reader = IOFactory::createReader($type);
        $reader->setReadDataOnly(true);
        $info = $reader->listWorksheetInfo($path);
        $chosen = $sheetName ?? ($info[0]['worksheetName'] ?? null);
        $sheetInfo = collect($info)->firstWhere('worksheetName', $chosen);
        if (! $sheetInfo || $sheetInfo['totalRows'] > 30000 || $sheetInfo['totalColumns'] > 60 || $sheetInfo['totalRows'] * $sheetInfo['totalColumns'] > 400000) {
            throw new RuntimeException('Проверьте лист и размер таблицы: до 30000 строк и 60 столбцов.');
        }
        $reader->setLoadSheetsOnly([$chosen]);
        $book = $reader->load($path);
        try {
            $sheet = $book->getSheetByName($chosen);
            $rows = $sheet->toArray(null, false, false, false);
            foreach ($rows as $cells) {
                foreach ($cells as $value) {
                    if (is_string($value) && str_starts_with(ltrim($value), '=')) {
                        throw new RuntimeException('В таблице есть формулы. Нужна выгрузка значений; формулы не вычисляются.');
                    }
                }
            }

            // No Excel/COM, macros, formula calculation or external-link resolution is ever invoked.
            return ['format' => $type, 'sheet' => $chosen, 'rows' => $rows, 'sha256' => hash_file('sha256', $path)];
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
