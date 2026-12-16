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
        // Index once: real publications contain thousands of types (do not scan the DOM per entity).
        $types = [];
        foreach ($xp->query('//*[local-name()="EntityType"]') as $node) {
            $props = [];
            foreach ($node->childNodes as $prop) {
                if ($prop instanceof \DOMElement && $prop->localName === 'Property') {
                    $props[] = $prop->getAttribute('Name');
                }
            }
            $types[$node->getAttribute('Name')] = $props;
        }
        $entities = [];
        foreach ($xp->query('//*[local-name()="EntitySet"]') as $set) {
            $type = explode('.', $set->getAttribute('EntityType'));
            $entities[$set->getAttribute('Name')] = $types[end($type)] ?? [];
        }
        $candidates = [];
        foreach ($entities as $name => $fields) {
            // Shipment/document tables and supplier item aliases are not the master register.
            if (! str_starts_with($name, 'InformationRegister_') || str_ends_with($name, '_RecordType') || ! str_contains($name, 'Штрихкод')) {
                continue;
            }
            $units = array_values(array_intersect(['Упаковка_Key', 'ЕдиницаИзмерения_Key'], $fields));
            if (count($units) === 1 && count(array_intersect(['Номенклатура_Key', 'Характеристика_Key', 'Штрихкод'], $fields)) === 3) {
                $candidates[$name] = ['entity' => $name, 'unit_field' => $units[0], 'type_field' => in_array('ТипШтрихкода', $fields, true) ? 'ТипШтрихкода' : null];
            }
        }
        if (count($candidates) !== 1) {
            throw new DomainException('Основной реестр товарных штрихкодов не подтверждён публикацией 1С. Нужен ровно один InformationRegister с Номенклатура_Key, Характеристика_Key, Штрихкод и Упаковка_Key либо ЕдиницаИзмерения_Key. Таблицы документов и пустое поле GTIN не заменяют реестр. Администратор 1С должен проверить состав публикации и право чтения; KOTLOV не меняет их автоматически.');
        }
        $barcodeSchema = reset($candidates);
        $required = ['Catalog_Номенклатура' => ['Ref_Key', 'Description', 'Артикул'], 'Catalog_ХарактеристикиНоменклатуры' => ['Ref_Key', 'Description'], 'Catalog_УпаковкиЕдиницыИзмерения' => ['Ref_Key', 'Description']];
        foreach ($required as $name => $fields) {
            if (count(array_intersect($fields, $entities[$name] ?? [])) !== count($fields)) {
                throw new DomainException('В REST не подтверждены поля '.$name.'. Нужна выгрузка точных данных, не сопоставление по названию.');
            }
        }

        $expands = [];
        foreach ($xp->query('//*[local-name()="EntityType" and @Name="Catalog_Номенклатура"]/*[local-name()="NavigationProperty"]') as $nav) {
            if (in_array($nav->getAttribute('Name'), ['Производитель', 'СтранаПроисхождения', 'ПроизводительИмпортерКонтрагент', 'ЕдиницаИзмерения'], true)) {
                $expands[] = $nav->getAttribute('Name');
            }
        }

        return ['template_entity' => count(array_intersect(['Ref_Key', 'Description', 'DeletionMark', 'ТипШтрихкода'], $entities['Catalog_ШаблоныЭтикетокИЦенников'] ?? [])) === 4 ? 'Catalog_ШаблоныЭтикетокИЦенников' : null, 'barcode_entity' => $barcodeSchema['entity'], 'barcode_schema' => $barcodeSchema, 'entities' => $entities, 'nomenclature_expands' => $expands];
    }
}
