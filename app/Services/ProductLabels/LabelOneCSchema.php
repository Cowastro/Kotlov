<?php

namespace App\Services\ProductLabels;

use DomainException;

/** Entity/field names must be advertised by this 1C metadata, never presumed available. */
final class LabelOneCSchema
{
    public function discover(string $xml): array
    {
        $dom = new \DOMDocument;
        $before = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadXML($xml, LIBXML_NONET) || $dom->doctype) {
                throw new DomainException('Не удалось безопасно прочитать метаданные 1С.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
        $xp = new \DOMXPath($dom);
        $entities = [];
        foreach ($xp->query('//*[local-name()="EntitySet"]') as $set) {
            $type = explode('.', $set->getAttribute('EntityType'));
            $type = end($type);
            $props = [];
            foreach ($xp->query('//*[local-name()="EntityType"]') as $node) {
                if ($node->getAttribute('Name') === $type) {
                    foreach ($node->childNodes as $prop) {
                        if ($prop instanceof \DOMElement && $prop->localName === 'Property') {
                            $props[] = $prop->getAttribute('Name');
                        }
                    }
                }
            }
            $entities[$set->getAttribute('Name')] = $props;
        }
        $candidates = [];
        foreach ($entities as $name => $fields) {
            if (str_contains($name, 'Штрихкод') && count(array_intersect(['Номенклатура_Key', 'Характеристика_Key', 'Упаковка_Key', 'Штрихкод', 'ТипШтрихкода'], $fields)) === 5) {
                $candidates[] = $name;
            }
        }
        if (count($candidates) !== 1) {
            throw new DomainException('Метаданные не подтверждают единственный реестр с Номенклатура_Key, Характеристика_Key, Упаковка_Key, Штрихкод, ТипШтрихкода. Нужен контракт/публикация администратора 1С; чтение не выдумывается.');
        }
        $required = ['Catalog_Номенклатура' => ['Ref_Key', 'Description', 'Артикул'], 'Catalog_ХарактеристикиНоменклатуры' => ['Ref_Key', 'Description'], 'Catalog_УпаковкиЕдиницыИзмерения' => ['Ref_Key', 'Description']];
        foreach ($required as $name => $fields) {
            if (count(array_intersect($fields, $entities[$name] ?? [])) !== count($fields)) {
                throw new DomainException('В REST не подтверждены поля '.$name.'. Нужна выгрузка точных данных, не сопоставление по названию.');
            }
        }

        $expands = [];
        foreach ($xp->query('//*[local-name()="EntityType" and @Name="Catalog_Номенклатура"]/*[local-name()="NavigationProperty"]') as $nav) {
            if (in_array($nav->getAttribute('Name'), ['Производитель', 'СтранаПроисхождения', 'ПроизводительИмпортерКонтрагент'], true)) {
                $expands[] = $nav->getAttribute('Name');
            }
        }

        return ['barcode_entity' => $candidates[0], 'entities' => $entities, 'nomenclature_expands' => $expands];
    }
}
