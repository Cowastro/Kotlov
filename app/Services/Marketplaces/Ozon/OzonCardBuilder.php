<?php

namespace App\Services\Marketplaces\Ozon;

/**
 * Turns a card written by names (category, type, characteristics) into an Ozon import item: finds the ids and
 * the dictionary values through the API. Whatever Ozon would refuse, or fill in its own way, is a problem here.
 */
class OzonCardBuilder
{
    /** @var list<array{category: string, type: string, category_id: int, type_id: int}>|null */
    private ?array $types = null;

    /** @var array<string, list<array<string, mixed>>> */
    private array $attributes = [];

    public function __construct(private readonly OzonClient $client) {}

    /**
     * @param  array<string, mixed>  $card
     * @return array{item: array<string, mixed>, problems: list<string>}
     */
    public function build(string $offerId, array $card): array
    {
        $problems = [];
        foreach (['name', 'category', 'type', 'price', 'vat', 'images'] as $field) {
            if (blank($card[$field] ?? null)) {
                $problems[] = "нет поля «{$field}»";
            }
        }
        foreach (['depth_mm', 'width_mm', 'height_mm', 'weight_g'] as $field) {
            if ((int) ($card[$field] ?? 0) <= 0) {
                $problems[] = "нет размера упаковки «{$field}»";
            }
        }
        if ((float) ($card['price'] ?? 0) <= 0) {
            $problems[] = 'цена не больше нуля';
        }
        if (mb_strlen($offerId) > 50) {
            $problems[] = 'артикул длиннее 50 знаков';
        }
        foreach ((array) ($card['images'] ?? []) as $image) {
            if (! preg_match('~^https://\S+\.(jpe?g|png)$~i', (string) $image)) {
                $problems[] = 'картинка не JPG/PNG по https: '.$image;
            }
        }
        if ($problems !== []) {
            return ['item' => [], 'problems' => $problems];
        }

        $found = array_values(array_filter($this->types(), fn (array $t): bool => $this->same($t['type'], $card['type']) && $this->same($t['category'], $card['category'])));
        if (count($found) !== 1) {
            return ['item' => [], 'problems' => ['категория «'.$card['category'].' / '.$card['type'].'»: найдено '.count($found)]];
        }
        ['category_id' => $categoryId, 'type_id' => $typeId] = $found[0];
        [$attributes, $problems] = $this->characteristics($categoryId, $typeId, (array) ($card['attributes'] ?? []));

        return ['problems' => $problems, 'item' => [
            'offer_id' => $offerId,
            'name' => (string) $card['name'],
            'description_category_id' => $categoryId,
            'type_id' => $typeId,
            'price' => number_format((float) $card['price'], 2, '.', ''),
            'currency_code' => 'BYN',
            'vat' => (string) $card['vat'],
            'depth' => (int) $card['depth_mm'],
            'width' => (int) $card['width_mm'],
            'height' => (int) $card['height_mm'],
            'dimension_unit' => 'mm',
            'weight' => (int) $card['weight_g'],
            'weight_unit' => 'g',
            'images' => array_values($card['images']),
            'attributes' => $attributes,
            // Ozon turns this paid service on by itself for new goods.
            'promotions' => [['operation' => 'DISABLE', 'type' => 'REVIEWS_PROMO']],
        ] + (filled($card['barcode'] ?? null) ? ['barcode' => (string) $card['barcode']] : [])];
    }

    /**
     * @param  array<string, mixed>  $wanted  name => value or values
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function characteristics(int $categoryId, int $typeId, array $wanted): array
    {
        $known = $this->attributes[$categoryId.':'.$typeId] ??= $this->client->attributes($categoryId, $typeId);
        $result = $problems = $given = [];
        foreach ($wanted as $name => $values) {
            $matches = array_values(array_filter($known, fn (array $a): bool => $this->same((string) $a['name'], (string) $name)));
            if (count($matches) !== 1) {
                $problems[] = "характеристика «{$name}»: найдено ".count($matches);

                continue;
            }
            $attribute = $matches[0];
            $id = (int) $attribute['id'];
            $given[] = $id;
            $values = array_values((array) $values);
            if (count($values) > 1 && ! ($attribute['is_collection'] ?? false)) {
                $problems[] = "характеристика «{$name}» принимает одно значение";

                continue;
            }
            $rows = [];
            foreach ($values as $value) {
                $value = trim((string) $value);
                if ((int) ($attribute['dictionary_id'] ?? 0) === 0) {
                    $rows[] = ['value' => $value];

                    continue;
                }
                $options = $this->client->searchAttributeValues($categoryId, $typeId, $id, $value);
                $exact = array_values(array_filter($options, fn (array $o): bool => $this->same((string) $o['value'], $value)));
                if ($exact === []) {
                    $problems[] = "характеристика «{$name}»: в списке Ozon нет «{$value}»".($options ? ' (есть: '.implode('; ', array_slice(array_column($options, 'value'), 0, 5)).')' : '');

                    continue;
                }
                $rows[] = ['dictionary_value_id' => (int) $exact[0]['id'], 'value' => (string) $exact[0]['value']];
            }
            if ($rows !== []) {
                $result[] = ['complex_id' => 0, 'id' => $id, 'values' => $rows];
            }
        }
        foreach ($known as $attribute) {
            // 8229 «Тип» comes from type_id.
            if (($attribute['is_required'] ?? false) && (int) $attribute['id'] !== 8229 && ! in_array((int) $attribute['id'], $given, true)) {
                $problems[] = 'нет обязательной характеристики «'.$attribute['name'].'»';
            }
        }

        return [$result, $problems];
    }

    /** @return list<array{category: string, type: string, category_id: int, type_id: int}> */
    private function types(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $this->types = [];
        $walk = function (array $nodes, string $category, int $categoryId) use (&$walk): void {
            foreach ($nodes as $node) {
                if ($node['disabled'] ?? false) {
                    continue;
                }
                if (isset($node['type_id']) && (int) $node['type_id'] > 0) {
                    $this->types[] = ['category' => $category, 'type' => (string) $node['type_name'], 'category_id' => $categoryId, 'type_id' => (int) $node['type_id']];

                    continue;
                }
                $walk((array) ($node['children'] ?? []), (string) ($node['category_name'] ?? ''), (int) ($node['description_category_id'] ?? 0));
            }
        };
        $walk($this->client->categoryTree(), '', 0);

        return $this->types;
    }

    private function same(string $a, string $b): bool
    {
        $plain = fn (string $v): string => str_replace('ё', 'е', mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $v))));

        return $plain($a) === $plain($b);
    }
}
