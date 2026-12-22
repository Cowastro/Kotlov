<?php

namespace App\Services\Suppliers;

use App\Models\SupplierProduct;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

class TeplouchetPriceList
{
    /** Brands of the «склад Минск» sheet that we link besides DAB: the name in the file => the brand in our catalogue. */
    public const LINKED_BRANDS = [
        'IMP PUMPS' => 'imp pumps', 'WILO' => 'wilo', 'SHIMGE' => 'shimge', 'GRANDFAR' => 'grandfar', 'GRUNDFOS' => 'grundfos',
        'SHINHOO' => 'shinhoo', 'GARDANA' => 'gardana', 'UNIPUMP' => 'unipump', 'SPERONI' => 'speroni', 'ALARKO' => 'alarko',
        'WASSERMANN' => 'wassermann', 'SPINOX' => 'spinox', 'JETEX' => 'jetex', 'IBO' => 'ibo', 'SDS' => 'sds', 'PUNPMAN' => 'pumpman',
    ];

    /** @return array{source_date:string, supplier:array<string,string>, rows:array<int,array<string,mixed>>, references:array<int,array<string,mixed>>} */
    public function load(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Файл ТЕПЛОУЧЁТ не найден: {$path}");
        }

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json') {
            $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $payload['rows'] = array_map(fn (array $row): array => $this->normalizeAvailability($row), $payload['rows'] ?? []);
            $payload['brand_rows'] ??= [];
            $this->validate($payload);

            return $payload;
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);
        $main = $book->getSheetByName('склад Минск');
        $stock = $book->getSheetByName('DAB (заказ до 10 р.дней)');
        $cross = $book->getSheetByName('ТАБЛИЦА ПЕРЕПОДБОРА');

        if (! $main || ! $stock || ! $cross) {
            throw new RuntimeException('В прайсе ТЕПЛОУЧЁТ отсутствуют обязательные листы DAB, склада или аналогов.');
        }

        $availability = [];
        for ($row = 2; $row <= $stock->getHighestRow(); $row++) {
            $article = $this->article($this->cell($stock, 'B', $row));
            if ($article !== '') {
                $availability[$article] = [
                    'name' => $this->cell($stock, 'C', $row),
                    'unit' => $this->cell($stock, 'D', $row),
                    'text' => $this->cell($stock, 'E', $row),
                ];
            }
        }

        $analogs = $this->crossReference($cross);
        $references = [];
        foreach ($analogs as $article => $selection) {
            $references[] = [
                'article' => $article,
                'article_key' => $article,
                'name' => $selection['technical']['model'] ?? '',
                'model' => $selection['technical']['model'] ?? '',
                'source_url' => null,
                'source_row' => $selection['source_row'],
                'analogs' => [
                    'grundfos' => array_values(array_unique($selection['grundfos'])),
                    'wilo' => array_values(array_unique($selection['wilo'])),
                ],
                'technical' => $selection['technical'],
            ];
        }
        $rows = [];
        $currentBrand = '';
        for ($row = 3; $row <= $main->getHighestRow(); $row++) {
            $brand = $this->cell($main, 'A', $row);
            $article = $this->article($this->cell($main, 'B', $row));
            $name = $this->cell($main, 'C', $row);
            $wholesale = $this->number($main->getCell("E{$row}")->getCalculatedValue());
            $retail = $this->number($main->getCell("F{$row}")->getCalculatedValue());

            if ($brand !== '' && ! preg_match('/^(?:новинка|акция)$/ui', $brand)) {
                $currentBrand = $brand;
            }
            $effectiveBrand = preg_match('/^(?:новинка|акция)$/ui', $brand) || $brand === '' ? $currentBrand : $brand;

            if (! str_contains(mb_strtolower($effectiveBrand), 'dab') || $article === '' || $name === '' || $wholesale <= 0 || $retail <= 0) {
                continue;
            }

            $inline = $this->inlineAnalogs($this->cell($main, 'D', $row));
            $selection = $analogs[$article] ?? ['grundfos' => [], 'wilo' => [], 'technical' => []];
            $stockRow = $availability[$article] ?? null;
            $rows[] = $this->normalizeAvailability([
                'article' => $this->cell($main, 'B', $row),
                'article_key' => $article,
                'name' => $name,
                'model' => $this->model($name),
                'wholesale' => round($wholesale, 2),
                'retail' => round($retail, 2),
                'margin_percent' => round((($retail - $wholesale) / $retail) * 100, 2),
                'in_stock' => $stockRow === null,
                'stock_quantity' => null,
                'stock_status' => $stockRow ? 'preorder' : SupplierProduct::STOCK_STATUS_ALWAYS_AVAILABLE,
                'stock_text' => $stockRow
                    ? 'Поставка со склада DAB до 10 рабочих дней; наличие у поставщика: '.$stockRow['text']
                    : 'В наличии: склад Минск',
                'warehouse_name' => $stockRow ? 'Склад DAB' : 'Минск',
                'delivery_days' => $stockRow ? 10 : 0,
                'unit' => $stockRow['unit'] ?? null,
                'source_url' => $this->firstUrl($main, $row) ?: 'https://teplouchet.by/',
                'source_row' => $row,
                'analog_note' => $this->cell($main, 'D', $row) ?: null,
                'analogs' => [
                    'grundfos' => array_values(array_unique([...$inline['grundfos'], ...$selection['grundfos']])),
                    'wilo' => array_values(array_unique([...$inline['wilo'], ...$selection['wilo']])),
                ],
                'technical' => $selection['technical'],
            ]);
        }

        $payload = [
            'source_date' => $this->sourceDate($this->cell($main, 'A', 1)),
            'supplier' => [
                'name' => 'ООО «ТЕПЛОУЧЁТ»',
                'address' => 'г. Минск, ул. Серова, 22а',
                'email' => 'vzljotbel@gmail.com',
                'phone' => '+375 29 342-01-07',
                'website' => 'https://teplouchet.by/',
            ],
            'rows' => $rows,
            'brand_rows' => $this->brandRows($main),
            'references' => $references,
        ];
        $this->validate($payload);

        return $payload;
    }

    /** «22.12.2026г.» in the first cell of the sheet. */
    private function sourceDate(string $cell): string
    {
        if (! preg_match('/(\d{2})\.(\d{2})\.(20\d{2})/', $cell, $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            throw new RuntimeException('В прайсе ТЕПЛОУЧЁТ не найдена дата.');
        }

        return "{$m[3]}-{$m[2]}-{$m[1]}";
    }

    /**
     * The priced rows of the other brands (Wilo, IMP Pumps, Shimge…). «По запросу» rows have no price and used pumps
     * («Б/У») are not our goods. A set with adapters keeps its words in the key, so it never becomes the bare pump.
     *
     * @return array<int,array<string,mixed>>
     */
    private function brandRows($main): array
    {
        $rows = [];
        $current = '';
        for ($row = 3; $row <= $main->getHighestRow(); $row++) {
            $label = $this->cell($main, 'A', $row);
            $name = $this->cell($main, 'C', $row);
            $note = $this->cell($main, 'D', $row);
            $brand = $this->linkedBrand($name) ?: ($this->linkedBrand($label) ?: ($label === '' ? $current : ''));
            if ($label !== '' && $name !== '') {
                $current = $brand;
            }
            $wholesale = $this->number($main->getCell("E{$row}")->getCalculatedValue());
            $retail = $this->number($main->getCell("F{$row}")->getCalculatedValue());
            if ($brand === '' || $name === '' || $wholesale <= 0 || preg_match('/Б\/У|под заказ/ui', $note)) {
                continue;
            }
            $key = $this->brandModelKey($name, $brand);
            if (mb_strlen($key) < 4 || ! preg_match('/\d/', $key)) {
                continue;
            }
            $article = '';
            if (! preg_match('/в комплекте/ui', $name)) {
                $article = preg_match('/^\d{7,9}$/', $this->cell($main, 'B', $row)) ? $this->cell($main, 'B', $row)
                    : (preg_match('/(?<!\d)(\d{7}|\d{9})(?!\d)/', $name, $m) ? $m[1] : '');
            }
            $id = $brand.'|'.$key;
            if (isset($rows[$id])) {
                // The same pump twice: one price is one offer, two prices need a person.
                $rows[$id]['conflict'] = $rows[$id]['conflict'] || abs($rows[$id]['wholesale'] - round($wholesale, 2)) > 0.005;

                continue;
            }
            $rows[$id] = [
                'brand' => $brand, 'article' => $article, 'model_key' => $key, 'name' => $name,
                'wholesale' => round($wholesale, 2), 'retail' => $retail > $wholesale ? round($retail, 2) : null,
                'note' => $note ?: null, 'source_row' => $row, 'conflict' => false,
            ];
        }

        return array_values($rows);
    }

    private function linkedBrand(string $value): string
    {
        foreach (array_keys(self::LINKED_BRANDS) as $brand) {
            if (preg_match('/(?<![\p{L}\p{N}])'.str_replace(' ', '\s*', $brand).'/ui', $value)) {
                return $brand;
            }
        }

        return '';
    }

    /** What is left of a pump name without the words, numbers and countries that do not tell one model from another. */
    public function brandModelKey(string $name, string $brand): string
    {
        $value = mb_strtolower($name);
        $value = preg_replace('/\(\s*с гайками\s*\)/u', ' с гайками ', $value);
        $value = preg_replace('/\([^)]*\)/u', ' ', (string) $value);
        $value = preg_replace('/страна\s+(?:происх|ввоза).*$/u', ' ', (string) $value);
        $value = preg_replace('/(?:№|\bno|\bарт(?:икул)?\.?)\s*\d+/u', ' ', (string) $value);
        $value = preg_replace('/(?<!\d)(?:\d{7}|\d{9})(?!\d)/', ' ', (string) $value);
        // PN 6/10 is the ordinary version; PN 16 is another pump and stays in the key.
        $value = preg_replace('/\b(?:pn|py|ру|рn)\s*6(?:\s*\/\s*10)?(?!\d)/u', ' ', (string) $value);
        $value = preg_replace('/(?<![\p{L}\p{N}])(?:циркуляционный|циркуляц|цирк|энергоэффективный|сдвоенный|дренажный|фекальный|насос|для отопления|словения|китай|германия|франция|россия|кнр|нж|2 speeds|row|rus|pumps?|native|'
            .preg_quote(str_replace(' pumps', '', mb_strtolower($brand)), '/').')(?![\p{L}\p{N}])/u', ' ', (string) $value);
        // Cyrillic letters typed instead of the Latin ones: «ЕM», «Т».
        $value = strtr((string) $value, ['а' => 'a', 'в' => 'b', 'е' => 'e', 'к' => 'k', 'м' => 'm', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'х' => 'x']);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
    }

    public function article(?string $value): string
    {
        return mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}-]+/u', '', trim((string) $value)));
    }

    public function modelKey(?string $value): string
    {
        $value = mb_strtolower((string) $value);
        $value = preg_replace('/страна происхождения.*$/u', '', $value);
        $value = preg_replace('/\b(?:циркуляционный|центробежный|дренажный|скважинный|насосная|станция|насос|dab|pumps|италия)\b/ui', ' ', $value);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
    }

    public function coreModelKey(?string $value): string
    {
        $value = mb_strtolower((string) $value);
        $value = preg_replace('/страна происхождения.*$/u', '', $value);
        $value = preg_replace(
            '/\b(?:циркуляционный|центробежный|дренажный|скважинный|поверхностный|погружной|фекальный|канализационный|канализационная|повысительный|повысительная|насосная|установка|станция|насос|для|воды|водоснабжения|dab|pumps|италия)\b/ui',
            ' ',
            $value,
        );

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
    }

    public function sourceUrlKey(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $host = mb_strtolower((string) parse_url($value, PHP_URL_HOST));
        $path = mb_strtolower(rtrim((string) parse_url($value, PHP_URL_PATH), '/'));

        return $host.$path;
    }

    /** @return array<string,array{grundfos:array<int,string>,wilo:array<int,string>,technical:array<string,string>,source_row:int}> */
    private function crossReference($sheet): array
    {
        $result = [];
        $current = null;
        for ($row = 3; $row <= $sheet->getHighestRow(); $row++) {
            $article = $this->article($this->cell($sheet, 'A', $row));
            if ($article !== '' && preg_match('/\d/u', $article)) {
                $current = $article;
                $result[$current] = [
                    'grundfos' => [],
                    'wilo' => [],
                    'source_row' => $row,
                    'technical' => array_filter([
                        'model' => $this->cell($sheet, 'B', $row),
                        'voltage' => $this->cell($sheet, 'C', $row),
                        'dn' => $this->cell($sheet, 'D', $row),
                        'length_mm' => $this->cell($sheet, 'E', $row),
                        'head_m' => $this->cell($sheet, 'F', $row),
                        'flow_m3_h' => $this->cell($sheet, 'G', $row),
                    ], fn ($value) => $value !== ''),
                ];
            }
            if ($current === null) {
                continue;
            }
            foreach (['H' => 'grundfos', 'I' => 'wilo'] as $column => $brand) {
                $value = $this->cell($sheet, $column, $row);
                if ($value !== '' && $value !== '-') {
                    $result[$current][$brand][] = $value;
                }
            }
        }

        return $result;
    }

    private function firstUrl($sheet, int $row): string
    {
        foreach (['G', 'H', 'I', 'J'] as $column) {
            $value = $this->cell($sheet, $column, $row);
            if (filter_var($value, FILTER_VALIDATE_URL)) {
                return $value;
            }
        }

        return '';
    }

    /** @return array{grundfos:array<int,string>,wilo:array<int,string>} */
    private function inlineAnalogs(string $note): array
    {
        $result = ['grundfos' => [], 'wilo' => []];
        if (preg_match('/GRUNDFOS\s+(.+?)(?=\s+WILO\b|$)/iu', $note, $match)) {
            $result['grundfos'][] = trim($match[1]);
        }
        if (preg_match('/WILO\s+(.+)$/iu', $note, $match)) {
            $result['wilo'][] = trim($match[1]);
        }

        return $result;
    }

    private function model(string $name): string
    {
        $name = preg_replace('/страна происхождения.*$/ui', '', $name);
        $name = preg_replace('/^\s*насос\s*,*\s*/ui', '', (string) $name);

        return trim((string) preg_replace('/\s+/u', ' ', $name), " .\t\n\r\0\x0B");
    }

    private function cell($sheet, string $column, int $row): string
    {
        return trim((string) $sheet->getCell($column.$row)->getCalculatedValue());
    }

    private function number(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        return (float) str_replace(',', '.', preg_replace('/[^\d,.-]+/u', '', (string) $value));
    }

    private function validate(array $payload): void
    {
        if (! preg_match('/^20\d{2}-\d{2}-\d{2}$/', (string) ($payload['source_date'] ?? '')) || count($payload['rows'] ?? []) < 150) {
            throw new RuntimeException('Прайс ТЕПЛОУЧЁТ не прошёл контроль полноты или даты.');
        }
        foreach ($payload['rows'] as $row) {
            if (($row['wholesale'] ?? 0) <= 0 || ($row['retail'] ?? 0) <= ($row['wholesale'] ?? 0)) {
                throw new RuntimeException('В прайсе ТЕПЛОУЧЁТ обнаружена некорректная пара опт/РРЦ.');
            }
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeAvailability(array $row): array
    {
        $stockText = mb_strtolower(trim((string) ($row['stock_text'] ?? '')));
        $isSupplierOrder = str_contains($stockText, 'заказ до 10')
            || str_contains($stockText, 'до 10 рабочих дней')
            || (int) ($row['delivery_days'] ?? 0) === 10;

        if ($isSupplierOrder) {
            $row['in_stock'] = false;
            $row['stock_quantity'] = null;
            $row['stock_status'] = 'preorder';
            $row['stock_text'] = 'Поставка со склада DAB до 10 рабочих дней; наличие у поставщика: больше 2';
            $row['warehouse_name'] = 'Склад DAB';
            $row['delivery_days'] = 10;
        } else {
            $row['in_stock'] = true;
            $row['stock_quantity'] = null;
            $row['stock_status'] = SupplierProduct::STOCK_STATUS_ALWAYS_AVAILABLE;
            $row['stock_text'] = 'В наличии: склад Минск';
            $row['warehouse_name'] = 'Минск';
            $row['delivery_days'] = 0;
        }

        return $row;
    }
}
