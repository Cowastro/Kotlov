<?php

namespace App\Services\ProductLabels;

final class LabelMarking
{
    public const FIELDS = [
        'manufacturer' => 'Изготовитель', 'manufacturer_address' => 'Адрес изготовителя', 'country' => 'Страна производства',
        'importer' => 'Импортёр', 'importer_address' => 'Адрес импортёра', 'importer_contacts' => 'Контакты импортёра',
        'purpose' => 'Назначение', 'standard' => 'Нормативный документ / обозначение', 'instructions' => 'Применение и безопасность',
        'service_life' => 'Срок службы', 'warranty' => 'Гарантия', 'manufactured_at' => 'Дата изготовления / партия',
        'storage' => 'Хранение', 'disposal' => 'Утилизация', 'conformity' => 'Подтверждение соответствия', 'notice' => 'Дополнительные сведения'];

    public const REQUIRED = ['manufacturer', 'manufacturer_address', 'country', 'importer', 'importer_address', 'importer_contacts', 'purpose', 'standard', 'instructions'];

    public function resolve(array $line): array
    {
        $m = $line['marking'] ?? [];
        $fields = [];
        $sources = [];
        $errors = [];
        foreach (self::FIELDS as $key => $label) {
            $from1c = trim((string) ($m['fields'][$key] ?? ''));
            $fields[$key] = $from1c;
            $sources[$key] = $from1c !== '' ? ($m['document'] ?? 'Номенклатура 1С: источник не подтверждён') : null;
            if (in_array($key, self::REQUIRED, true) && $fields[$key] === '') {
                $errors[] = 'Не заполнено: '.$label.'.';
            }
        }
        if (($m['origin'] ?? null) !== 'onec_nomenclature') {
            $errors[] = 'Сведения должны быть подтверждены в номенклатуре 1С, а не сохранены только в KOTLOV.';
        }
        foreach (['item_key', 'characteristic_key', 'package_key'] as $key) {
            if (($m[$key] ?? null) !== $line[$key]) {
                $errors[] = 'Не подтверждена связь реквизитов с точной номенклатурой/характеристикой/упаковкой 1С.';
            }
        }
        $print = [];
        $group = function (array $keys) use ($fields): string {
            return implode(', ', array_values(array_filter(array_map(fn ($k) => $fields[$k], $keys), fn ($v) => $v !== '')));
        };
        $maker = $group(['manufacturer', 'country', 'manufacturer_address']);
        if ($maker !== '') {
            $print[] = 'Изготовитель: '.$maker;
        }
        $importer = $group(['importer', 'importer_address', 'importer_contacts']);
        if ($importer !== '') {
            $print[] = 'Импортёр: '.$importer;
        }
        foreach (['purpose' => 'Назначение', 'standard' => 'Стандарт', 'manufactured_at' => 'Дата / партия', 'conformity' => 'Соответствие', 'notice' => 'Примечание'] as $k => $label) {
            if ($fields[$k] !== '') {
                $print[] = $label.': '.$fields[$k];
            }
        }
        // Share an identical value only; distinct warranty, lifetime and instructions remain distinct facts.
        $byValue = [];
        foreach (['instructions' => 'Применение и безопасность', 'service_life' => 'Срок службы', 'warranty' => 'Гарантия', 'storage' => 'Хранение', 'disposal' => 'Утилизация'] as $k => $label) {
            if ($fields[$k] !== '') {
                $byValue[$fields[$k]][] = $label;
            }
        }
        foreach ($byValue as $value => $labels) {
            $print[] = implode(', ', $labels).': '.$value;
        }

        return ['fields' => $fields, 'sources' => $sources, 'print' => $print, 'errors' => $errors, 'confirmed' => (($m['confirmed'] ?? false) === true && ! empty($m['document']))];
    }
}
