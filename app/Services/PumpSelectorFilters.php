<?php

namespace App\Services;

use App\Models\Attribute;
use App\Models\Product;
use App\Support\Catalog\HouseholdPumpFacts;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Support\Facades\DB;

/** Filter only stated technical properties; model-name numbers are not dimensions. */
final class PumpSelectorFilters
{
    public const LABELS = ['purpose' => 'Назначение', 'execution' => 'Исполнение', 'length' => 'Монтажная длина, мм', 'dn' => 'DN патрубка, мм', 'connection' => 'Присоединение', 'material' => 'Материал корпуса', 'control' => 'Управление'];

    public const EXTRA_LABELS = ['construction' => 'Конструкция насоса', 'outlet_size' => 'Выход, дюймы', 'impeller_material' => 'Материал крыльчатки', 'winding' => 'Материал обмотки'];

    public const NUMERIC = [
        'diameter_max' => ['Диаметр насоса не более, мм', 'diameter', false],
        'cable_min' => ['Кабель не короче, м', 'cable', true],
        'immersion_min' => ['Погружение не менее, м', 'immersion', true],
        'suction_min' => ['Всасывание не менее, м', 'suction', true],
        'tank_min' => ['Бак не менее, л', 'tank', true],
        'solids_min' => ['Частицы до, не менее мм', 'solids', true],
    ];

    /** A type has its own fields; obsolete parameters in shared URLs cannot filter it. */
    public static function fields(string $type): array
    {
        $keys = match ($type) {
            'circulation' => ['purpose', 'execution', 'length', 'dn', 'connection', 'material', 'control'],
            'borehole' => ['construction', 'outlet_size', 'material'],
            'stations', 'surface' => ['purpose', 'construction', 'outlet_size', 'material', 'impeller_material', 'winding', 'control'],
            'drainage' => ['purpose', 'construction', 'outlet_size', 'material', 'control'],
            'sewage' => ['purpose', 'construction', 'dn', 'connection', 'material', 'control'],
            default => ['purpose', 'execution', 'dn', 'connection', 'material', 'control'],
        };

        return array_replace(array_fill_keys($keys, ''), array_intersect_key(self::LABELS + self::EXTRA_LABELS, array_flip($keys)));
    }

    public static function numericFields(string $type): array
    {
        $keys = match ($type) {
            'borehole' => ['diameter_max', 'cable_min', 'immersion_min'],
            'stations' => ['suction_min', 'tank_min'],
            'surface' => ['suction_min'],
            'drainage' => ['solids_min', 'cable_min', 'immersion_min'],
            'sewage' => ['solids_min'],
            default => [],
        };

        return array_intersect_key(self::NUMERIC, array_flip($keys));
    }

    private const NAMES = '/назначени|область.*примен|исполнени|ротор|монтажн.*длин|условн.*проход|патруб|присоедин|подключени|материал|управлен|регулиров|автоматик|мощност|напряжени|электросет|тип.*насос|принцип.*работ|конструкци|диаметр.*насос|кабел|погружен|всасыван|объ[её]м|гидроаккум|частиц|включен|свободн.*проход/iu';

    private ?array $attributeIds = null;

    public function rowsFor(array $ids): array
    {
        $this->attributeIds ??= Attribute::get(['id', 'name'])->filter(fn ($attribute) => preg_match(self::NAMES, $attribute->name))->pluck('id')->all();
        $rows = DB::table('product_attribute_values as pv')->join('attributes as a', 'a.id', '=', 'pv.attribute_id')
            ->leftJoin('attribute_options as ao', 'ao.id', '=', 'pv.option_id')
            ->whereIn('pv.product_id', $ids)->whereIn('pv.attribute_id', $this->attributeIds)
            ->get(['pv.product_id', 'a.name as key', 'a.suffix as unit', DB::raw('COALESCE(ao.name, pv.value) as value')]);

        return $rows->groupBy('product_id')->map(fn ($rows) => $rows->map(fn ($row) => ['key' => $row->key, 'value' => $row->value, 'unit' => $row->unit])->all())->all();
    }

    public function facts(Product $product, array $attributes): array
    {
        $rows = [];
        foreach ($product->specs ?? [] as $key => $value) {
            $rows[] = is_array($value) ? $value : ['key' => $key, 'value' => $value];
        }
        $rows = [...$rows, ...$attributes];
        $values = [];
        $labels = [];
        $powers = [];
        $quantities = [];
        foreach ($rows as $row) {
            if (! is_scalar($row['value'] ?? null)) {
                continue;
            }
            $name = mb_strtolower(trim((string) ($row['key'] ?? '')));
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $row['value'])));
            $unit = mb_strtolower((string) ($row['unit'] ?? ''));
            if ($text === '' || in_array($text, ['—', '-', '0'], true) || mb_strlen($text) > 100) {
                continue;
            }
            $field = match (true) {
                (bool) preg_match('/назначени|область.*примен/u', $name) => 'purpose',
                (bool) preg_match('/исполнени|тип.*ротор/u', $name) => 'execution',
                (bool) preg_match('/монтажн.*длин/u', $name) => 'length',
                (bool) preg_match('/условн.*проход|\bdn\b|диаметр.*патруб/u', $name) => 'dn',
                (bool) preg_match('/материал.*корпус/u', $name) => 'material',
                (bool) preg_match('/управлен|регулиров|автоматик/u', $name) => 'control',
                (bool) preg_match('/принцип.*работ|конструкци/u', $name) => 'construction',
                (bool) preg_match('/материал.*(?:крыльчат|рабоч.*колес)/u', $name) => 'impeller_material',
                (bool) preg_match('/материал.*обмот/u', $name) => 'winding',
                default => null,
            };
            if ($field === null && preg_match('/тип.*насос/u', $name) && preg_match('/центробеж|винтов|вибрацион|вихрев|многоступен|консоль|дренаж|канализац/u', mb_strtolower($text))) {
                $field = 'construction';
            }
            // Inch threads are distinct from nominal DN millimetres.
            if (preg_match('/выход|напорн.*патруб|диаметр.*патруб/u', $name)
                && preg_match('/дюйм|inch|["″]/u', $name.' '.$unit.' '.$text)
                && preg_match('/^(?:g|rp?|bsp)?\s*(\d+(?:[.,]\d+)?(?:\s+\d+\/\d+)?|\d+\/\d+)\s*(?:дюйм\w*|inch|["″])?$/iu', $text, $size)) {
                $field = 'outlet_size';
                $text = str_replace(',', '.', trim($size[1]));
            }
            $quantity = match (true) {
                (bool) preg_match('/(?:диаметр|ø).*насос/u', $name) => ['diameter', 'мм'],
                (bool) preg_match('/длин.*кабел/u', $name) => ['cable', 'м'],
                (bool) preg_match('/(?:глубин|высот).*погружен/u', $name) => ['immersion', 'м'],
                (bool) preg_match('/(?:глубин|высот).*всасыван/u', $name) => ['suction', 'м'],
                (bool) preg_match('/объ[её]м.*(?:бак|гидроаккум)/u', $name)
                    || ($product->category->slug === 'nasosnyie-stantsii' && preg_match('/^объ[её]м(?:\s|,|$)/u', $name)) => ['tank', 'л'],
                (bool) preg_match('/размер.*(?:частиц|включен)|свободн.*проход/u', $name) => ['solids', 'мм'],
                default => null,
            };
            if ($quantity && preg_match('/^(\d+(?:[.,]\d+)?)\s*(мм|м|л)?$/u', $text, $number)) {
                $statedUnit = $number[2] ?? $unit;
                if ($statedUnit === '' && preg_match('/(?:^|[\s,(])'.preg_quote($quantity[1], '/').'(?:$|[\s,)])/u', $name)) {
                    $statedUnit = $quantity[1];
                }
                if ($statedUnit === $quantity[1]) {
                    $quantities[$quantity[0]][] = (float) str_replace(',', '.', $number[1]);
                }
            }
            if ($field) {
                $key = mb_strtolower($text);
                $label = $text;
                if (in_array($field, ['length', 'dn'], true)) {
                    $numeric = str_replace(',', '.', $text);
                    if ($field === 'dn' && preg_match('/^dn\s*(\d+(?:\.\d+)?)$/i', $numeric, $match)) {
                        $numeric = $match[1];
                    } elseif (preg_match('/^(\d+(?:\.\d+)?)\s*мм$/u', $numeric, $match)) {
                        $numeric = $match[1];
                    } elseif (! preg_match('/мм|\bdn\b/u', $name.' '.$unit)) {
                        continue;
                    }
                    if (! is_numeric($numeric) || (float) $numeric <= 0 || (float) $numeric > 10000) {
                        continue;
                    }
                    $key = $label = (string) (0 + $numeric);
                }
                $values[$field][$key] = $label;
                $labels[$field][$key] = $label;
            }
            if (preg_match('/присоедин|подключени|патруб/u', $name)) {
                $lower = mb_strtolower($text);
                if (str_contains($lower, 'фланц') && ! str_contains($lower, 'резьб')) {
                    $values['connection']['flanged'] = $labels['connection']['flanged'] = 'Фланцевое';
                } elseif ((str_contains($lower, 'резьб') && ! str_contains($lower, 'фланц')) || preg_match('/^(?:g|rp?|bsp)\s*\d/u', $lower)) {
                    $values['connection']['threaded'] = $labels['connection']['threaded'] = 'Резьбовое';
                }
            }
            if (preg_match('/мощност/u', $name) && ! preg_match('/гидравл|теплов|максим/u', $name)) {
                if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(квт|kw|вт|w)?$/iu', $text, $match)) {
                    $powerUnit = mb_strtolower($match[2] ?? $unit);
                    if ($powerUnit === '' && preg_match('/(?:^|[\s,(])(квт|kw|вт|w)(?:$|[\s,)])/u', $name, $namedUnit)) {
                        $powerUnit = $namedUnit[1];
                    }
                    $power = (float) str_replace(',', '.', $match[1]);
                    if (in_array($powerUnit, ['квт', 'kw', 'вт', 'w'], true) && $power > 0) {
                        $powers[] = in_array($powerUnit, ['вт', 'w'], true) ? $power / 1000 : $power;
                    }
                }
            }
        }
        $options = [];
        foreach ($values as $field => $variants) {
            if (count($variants) === 1) {
                $options[$field] = (string) array_key_first($variants);
            } else {
                unset($labels[$field]);
            }
        }
        $copy = clone $product;
        $copy->specs = $rows;
        $catalog = app(PumpCatalog::class);
        $catalogFacts = $catalog->productFacts($copy, $product->category->slug, $catalog->dimensions($product->category->slug));
        $installation = [];
        $numbers = [];
        foreach ($quantities as $key => $variants) {
            if (max($variants) - min($variants) < .00001) {
                $numbers[$key] = $variants[0];
            }
        }
        // Exact manufacturer registry remains authoritative when available.
        if ($record = HouseholdPumpFacts::verified($product, $product->category->slug)) {
            $numbers = array_diff_key(array_replace($numbers, $catalogFacts['numbers']), $record['conflicts'] ?? []);
        }
        if (count($catalogFacts['options']['voltage'] ?? []) === 1) {
            $installation['voltage'] = $catalogFacts['options']['voltage'][0];
        }
        if (isset($options['connection'])) {
            $installation['connection'] = $options['connection'];
        }
        $execution = $options['execution'] ?? '';
        if (str_contains($execution, 'вертикаль') && ! str_contains($execution, 'горизонталь')) {
            $installation['orientation'] = 'vertical';
        } elseif (str_contains($execution, 'горизонталь') && ! str_contains($execution, 'вертикаль')) {
            $installation['orientation'] = 'horizontal';
        }
        if ($powers && max($powers) - min($powers) <= .00001) {
            $installation['power_kw'] = $powers[0];
        }

        return ['options' => $options, 'labels' => $labels, 'numbers' => $numbers, 'installation' => $installation, 'catalog' => $catalogFacts];
    }
}
