<?php

namespace App\Services\ProductLabels;

use App\Models\Setting;
use DomainException;
use Illuminate\Support\Str;

/** Stores only the mapping of semantic label fields to existing 1C property GUIDs, never master values. */
final class LabelOneCFields
{
    public const NATIVE = ['manufacturer' => ['field' => 'Производитель_Key', 'navigation' => 'Производитель', 'entity' => 'Catalog_Производители'], 'country' => ['field' => 'СтранаПроисхождения_Key', 'navigation' => 'СтранаПроисхождения', 'entity' => 'Catalog_СтраныМира'], 'importer' => ['field' => 'ПроизводительИмпортерКонтрагент_Key', 'navigation' => 'ПроизводительИмпортерКонтрагент', 'entity' => 'Catalog_Контрагенты']];

    public function mapping(): array
    {
        return json_decode(Setting::get('product_label_onec_fields', '{}'), true) ?: [];
    }

    public function saveMap(array $map): void
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->isAdmin(), 403);
        $seen = [];
        foreach ($map as $field => $spec) {
            if (! isset(LabelMarking::FIELDS[$field]) || ! is_array($spec)) {
                throw new DomainException('Неизвестное поле этикетки.');
            }
            if (($spec['kind'] ?? 'additional') === 'native') {
                if (! isset(self::NATIVE[$field])) {
                    throw new DomainException('Неподдерживаемая ссылка номенклатуры.');
                }
                $map[$field] = ['kind' => 'native'] + self::NATIVE[$field];

                continue;
            }
            if (! Str::isUuid($spec['property_key'] ?? '') || ! in_array($spec['column'] ?? '', ['Значение', 'ТекстоваяСтрока'], true)) {
                throw new DomainException('Укажите GUID существующего строкового реквизита 1С и его колонку.');
            }
            if (isset($seen[strtolower($spec['property_key'])])) {
                throw new DomainException('Один реквизит 1С нельзя назначить нескольким полям.');
            }$seen[strtolower($spec['property_key'])] = true;
            $map[$field] = ['kind' => 'additional', 'property_key' => strtolower($spec['property_key']), 'column' => $spec['column']];
            if (filled($spec['contact_kind_key'] ?? null)) {
                if (! in_array($field, ['importer_address', 'importer_contacts'], true) || ! Str::isUuid($spec['contact_kind_key'])) {
                    throw new DomainException('Нужен точный GUID вида контакта импортёра.');
                }
                $map[$field]['contact_kind_key'] = strtolower($spec['contact_kind_key']);
            }
        }
        Setting::set('product_label_onec_fields', json_encode($map, JSON_UNESCAPED_UNICODE));
    }

    public function read(array $item, array $map): array
    {
        $fields = [];
        foreach ($map as $field => $spec) {
            if (($spec['kind'] ?? 'additional') === 'native') {
                $native = self::NATIVE[$field] ?? null;
                if (! $native) {
                    throw new DomainException('Неизвестная ссылка номенклатуры.');
                }$linked = $item[$native['navigation']] ?? null;
                if (! array_key_exists($native['field'], $item)) {
                    throw new DomainException('Поле ссылки не получено из 1С.');
                }
                $fields[$field] = is_array($linked) && ($linked['Ref_Key'] ?? null) === ($item[$native['field']] ?? null) && ($linked['DeletionMark'] ?? true) === false ? (($field === 'importer' && filled($linked['НаименованиеПолное'] ?? null)) ? $linked['НаименованиеПолное'] : ($linked['Description'] ?? '')) : '';

                continue;
            }
            $rows = array_values(array_filter($item['ДополнительныеРеквизиты'] ?? [], fn ($r) => strtolower($r['Свойство_Key'] ?? '') === $spec['property_key']));
            if (count($rows) > 1) {
                throw new DomainException('Дублируется реквизит номенклатуры 1С: '.$spec['property_key']);
            }
            if (! $rows) {
                $fields[$field] = '';
                $r = null;
            } else {
                $r = $rows[0];
                if (($r['Значение_Type'] ?? null) !== 'Edm.String' || ! is_string($r[$spec['column']] ?? null)) {
                    throw new DomainException('Тип/колонка дополнительного реквизита не подтверждены как строка.');
                }
                $other = $spec['column'] === 'Значение' ? 'ТекстоваяСтрока' : 'Значение';
                if (filled($r[$other] ?? null) && $r[$other] !== $r[$spec['column']]) {
                    throw new DomainException('Две колонки реквизита содержат разные значения. Нужна сверка в 1С.');
                }
                $fields[$field] = $r[$spec['column']];
            }
            if (isset($spec['contact_kind_key'])) {
                if (($map['importer']['kind'] ?? null) !== 'native') {
                    throw new DomainException('Роль комбинированной ссылки не подтверждена как импортёр.');
                }
                $cp = $item['ПроизводительИмпортерКонтрагент'] ?? [];
                if (($cp['Ref_Key'] ?? null) !== ($item['ПроизводительИмпортерКонтрагент_Key'] ?? null) || ($cp['DeletionMark'] ?? true) !== false) {
                    continue;
                }
                $contacts = array_values(array_filter($cp['КонтактнаяИнформация'] ?? [], fn ($c) => ($c['Вид_Key'] ?? null) === $spec['contact_kind_key']));
                if (count($contacts) > 1) {
                    throw new DomainException('Несколько контактов указанного вида: нужна сверка в 1С.');
                }
                $value = $contacts[0]['Представление'] ?? '';
                if (! is_string($value)) {
                    throw new DomainException('Неверный формат контакта.');
                }
                if (filled($value) && filled($fields[$field]) && $fields[$field] !== $value) {
                    throw new DomainException('Реквизит номенклатуры расходится с подтверждённым контактом импортёра.');
                }
                if (filled($value)) {
                    $fields[$field] = $value;
                }
            }
        }

        return $fields;
    }

    public function changes(array $item, array $values, array $map): array
    {
        $current = $this->read($item, $map);
        $changes = [];
        foreach ($values as $field => $value) {
            if (! isset($map[$field]) || ! is_string($value) || trim($value) === '' || mb_strlen($value) > 500) {
                throw new DomainException('Нет согласованного поля 1С или подтверждённого значения.');
            }
            $spec = $map[$field];
            if (($spec['kind'] ?? 'additional') === 'native') {
                $native = self::NATIVE[$field] ?? null;
                if (! $native || ! Str::isUuid($value) || ! array_key_exists($native['field'], $item)) {
                    throw new DomainException('Для ссылки нужен точный GUID существующей записи справочника 1С.');
                }
                $existing = strtolower($item[$native['field']]);
                $value = strtolower($value);
                if ($existing === $value) {
                    continue;
                }
                if ($existing !== '' && $existing !== '00000000-0000-0000-0000-000000000000') {
                    throw new DomainException('Ссылка уже заполнена в 1С. Перезапись запрещена.');
                }
                $changes[] = ['kind' => 'reference', 'field' => $field, 'target' => $native['field'], 'entity' => $native['entity'], 'value' => $value];

                continue;
            }
            $matches = array_values(array_filter($item['ДополнительныеРеквизиты'] ?? [], fn ($r) => strtolower($r['Свойство_Key'] ?? '') === $spec['property_key']));
            if (! array_key_exists($field, $current) || count($matches) !== 1) {
                throw new DomainException('Реквизит не добавлен в карточку 1С. Сначала добавьте существующий реквизит в номенклатуру, не создавая новую карточку товара.');
            }
            if (filled($current[$field]) && $current[$field] !== $value) {
                throw new DomainException('Поле уже заполнено в 1С: '.LabelMarking::FIELDS[$field].'. Перезапись запрещена.');
            }
            if ($current[$field] !== $value) {
                $changes[] = ['kind' => 'additional', 'property_key' => $spec['property_key'], 'column' => $spec['column'], 'field' => $field, 'value' => $value];
            }
        }
        if (! $changes) {
            throw new DomainException('Все значения уже есть в 1С. Выполните обратное чтение.');
        }

        return $changes;
    }

    public static function checkReadback(array $item, array $changes): void
    {
        foreach ($changes as $c) {
            if (($c['kind'] ?? 'additional') === 'reference') {
                if (strtolower($item[$c['target']] ?? '') !== $c['value']) {
                    throw new DomainException('Обратное чтение не подтвердило ссылку номенклатуры.');
                }

                continue;
            }
            $rows = array_values(array_filter($item['ДополнительныеРеквизиты'] ?? [], fn ($r) => strtolower($r['Свойство_Key'] ?? '') === $c['property_key']));
            if (count($rows) !== 1 || ($rows[0]['Значение_Type'] ?? null) !== 'Edm.String' || ($rows[0][$c['column']] ?? null) !== $c['value']) {
                throw new DomainException('Обратное чтение 1С не подтвердило записанное значение. Этикетка не готова.');
            }
        }
    }
}
