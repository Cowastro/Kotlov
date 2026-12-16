<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Models\ProductLabelBatch;
use App\Services\Integrations\OneCBridge\LabelCardRepairTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler as Read;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A standalone, explicitly reviewed nomenclature repair; never invents an order for authorisation. */
final class LabelCardRepair
{
    public const ZERO = '00000000-0000-0000-0000-000000000000';

    public const PROPERTIES = ['manufacturer', 'manufacturer_address', 'manufacturer_tax_id', 'importer_address', 'importer_tax_id', 'importer_contacts', 'purpose', 'warranty', 'barcode_type'];

    public const ENTITIES = ['item' => 'Catalog_Номенклатура', 'manufacturer' => 'Catalog_Производители', 'maker_company' => 'Catalog_Контрагенты', 'importer' => 'Catalog_Контрагенты', 'country' => 'Catalog_СтраныМира', 'property_set' => 'Catalog_НаборыДополнительныхРеквизитовИСведений'];

    public function authorize(): void
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->isAdmin(), 403);
    }

    public function request(array $keys): OneCAgentTask
    {
        $this->authorize();
        $queries = [];
        foreach (self::ENTITIES as $name => $entity) {
            if (! Str::isUuid($keys[$name] ?? '') || $keys[$name] === self::ZERO) {
                throw new DomainException('Укажите точные GUID существующих записей: '.$name);
            }
            $keys[$name] = strtolower($keys[$name]);
            $q = ['$filter' => "Ref_Key eq guid'".$keys[$name]."'", '$top' => '2'];
            if ($name === 'item') {
                $q['$expand'] = 'ВидНоменклатуры,ЕдиницаИзмерения,Производитель,ПроизводительИмпортерКонтрагент,СтранаПроисхождения';
            }
            $queries[$name] = Read::path($entity, $q);
        }
        $queries['properties'] = Read::path('ChartOfCharacteristicTypes_ДополнительныеРеквизитыИСведения', ['$top' => '1001']);
        $queries['barcodes'] = Read::path('InformationRegister_ШтрихкодыНоменклатуры', ['$filter' => "Номенклатура_Key eq guid'".$keys['item']."'", '$top' => '1001']);

        return app(OneCAgentTasks::class)->enqueue('odata_read', null, 'Этикетки · карточка '.$keys['item'].' · '.Str::uuid(), auth()->user(), ['product_labels' => true, 'label_card' => true, 'keys' => array_intersect_key($keys, self::ENTITIES), 'queries' => $queries]);
    }

    public function rows(OneCAgentTask $task, string $name): array
    {
        $p = Read::part($task, $name);
        $j = $p['json'];
        if ($p['code'] !== 200 || ! is_array($j['value'] ?? null) || ! array_is_list($j['value']) || count($j['value']) >= 1001 || isset($j['odata.nextLink']) || isset($j['@odata.nextLink'])) {
            throw new DomainException('Нет полного успешного ответа 1С: '.$name);
        }

        return $j['value'];
    }

    public function source(OneCAgentTask $task, int $minutes = 15): array
    {
        $this->authorize();
        abort_unless($task->created_by === auth()->id() && data_get($task->payload, 'label_card') === true, 403);
        if ($task->type !== 'odata_read' || $task->status !== OneCAgentTask::DONE || ! $task->finished_at || $task->finished_at->lt(now()->subMinutes($minutes))) {
            throw new DomainException('Сначала перечитайте карточку и связанные справочники 1С.');
        }
        $out = [];
        foreach (self::ENTITIES as $name => $entity) {
            $r = $this->rows($task, $name);
            if (count($r) !== 1 || ($r[0]['Ref_Key'] ?? null) !== $task->payload['keys'][$name] || ($r[0]['DeletionMark'] ?? true) !== false || ($r[0]['IsFolder'] ?? false) !== false) {
                throw new DomainException('Не подтверждена запись справочника: '.$name);
            }
            $out[$name] = $r[0];
        }
        if (data_get($out, 'item.ВидНоменклатуры.НаборСвойств_Key') !== $out['property_set']['Ref_Key']) {
            throw new DomainException('Набор свойств не принадлежит виду выбранной номенклатуры.');
        }
        $out['properties'] = $this->rows($task, 'properties');
        $out['barcodes'] = $this->rows($task, 'barcodes');

        return $out;
    }

    public function plan(OneCAgentTask $source, array $values, array $proofs, bool $reviewed): array
    {
        $s = $this->source($source);
        if (! $reviewed || array_diff(array_keys($values), self::PROPERTIES)) {
            throw new DomainException('Подтвердите роли справочников и ограниченный состав реквизитов.');
        }
        foreach (self::PROPERTIES as $field) {
            if (! is_string($values[$field] ?? null) || trim($values[$field]) === '' || mb_strlen($values[$field]) > 500 || ! is_string($proofs[$field] ?? null) || trim($proofs[$field]) === '' || mb_strlen($proofs[$field]) > 500) {
                throw new DomainException('Нужно подтверждённое значение и источник: '.$field);
            }
        }
        // Legal data is copied exactly from the confirmed source role, never supplied from a demo.
        foreach (['manufacturer' => ['maker_company', 'НаименованиеПолное'], 'manufacturer_tax_id' => ['maker_company', 'ИНН'], 'importer_tax_id' => ['importer', 'ИНН']] as $f => [$part, $column]) {
            if (($s[$part][$column] ?? '') === '' || $values[$f] !== $s[$part][$column]) {
                throw new DomainException('Значение должно совпадать с подтверждённой записью 1С: '.$f);
            }
        }
        foreach (['manufacturer_address' => 'maker_company', 'importer_address' => 'importer'] as $field => $part) {
            if (! collect($s[$part]['КонтактнаяИнформация'] ?? [])->contains(fn ($c) => ($c['Тип'] ?? '') === 'Адрес' && ($c['Представление'] ?? '') === $values[$field])) {
                throw new DomainException('Адрес отсутствует в контактной информации 1С: '.$field);
            }
        }
        $barcodes = array_values(array_filter($s['barcodes'], fn ($r) => ($r['Номенклатура_Key'] ?? null) === $s['item']['Ref_Key'] && ($r['Характеристика_Key'] ?? null) === self::ZERO && ($r['Упаковка_Key'] ?? null) === self::ZERO));
        if (count($barcodes) !== 1) {
            throw new DomainException('Нужен единственный подтверждённый код точного товара без характеристик/упаковок.');
        }
        app(LabelBarcode::class)->layout($barcodes[0]['Штрихкод'], $values['barcode_type'], 203, '70x100');
        $properties = [];
        foreach (self::PROPERTIES as $field) {
            $name = 'KOTLOVLabel_'.$field;
            $matches = array_values(array_filter($s['properties'], fn ($p) => ($p['Имя'] ?? '') === $name));
            if (count($matches) > 1) {
                throw new DomainException('Несколько определений реквизита: '.$name);
            }
            $key = $matches[0]['Ref_Key'] ?? Str::uuid()->toString();
            if ($matches && (($matches[0]['DeletionMark'] ?? true) !== false || ($matches[0]['ValueType']['Types'] ?? []) !== ['String'] || ($matches[0]['НаборСвойств_Key'] ?? '') !== $s['property_set']['Ref_Key'])) {
                throw new DomainException('Несовместимое существующее определение: '.$name);
            }
            $properties[] = ['field' => $field, 'name' => $name, 'key' => $key, 'value' => $values[$field], 'proof' => $proofs[$field]];
        }
        $references = [];
        foreach (LabelOneCFields::NATIVE as $field => $spec) {
            $references[] = ['field' => $spec['field'], 'entity' => $spec['entity'], 'key' => $s[$field]['Ref_Key'], 'expected' => $s['item'][$spec['field']]];
        }

        return ['contract' => 2, 'item_key' => $s['item']['Ref_Key'], 'article' => $s['item']['Артикул'], 'data_version' => $s['item']['DataVersion'], 'set_key' => $s['property_set']['Ref_Key'], 'references' => $references, 'properties' => $properties, 'barcode' => $barcodes[0]['Штрихкод']];
    }

    public function propose(OneCAgentTask $source, array $values, array $proofs, string $nonce, bool $reviewed): OneCAgentTask
    {
        $this->authorize();
        if (! Str::isUuid($nonce)) {
            throw new DomainException('Некорректный идентификатор подтверждения.');
        }

        return DB::transaction(function () use ($source, $values, $proofs, $nonce, $reviewed) {
            OneCAgentTask::whereKey($source->id)->lockForUpdate()->firstOrFail();
            $existing = OneCAgentTask::where('type', LabelCardRepairTaskHandler::TYPE)->where('created_by', auth()->id())->where('payload->source_task', $source->id)->first();
            if ($existing) {
                return $existing;
            }
            $plan = $this->plan($source, $values, $proofs, $reviewed);
            $p = ['product_labels' => true, 'source_task' => $source->id, 'nonce' => $nonce, 'approved_by' => auth()->id(), 'approved_at' => now()->toIso8601String(), 'plan' => $plan, 'queries' => ['label_item_readback' => Read::path('Catalog_Номенклатура', ['$filter' => "Ref_Key eq guid'".$plan['item_key']."'", '$top' => '2'])]];

            return app(OneCAgentTasks::class)->enqueue(LabelCardRepairTaskHandler::TYPE, null, 'Этикетки · реквизиты '.$plan['item_key'], auth()->user(), $p);
        });
    }

    /** A fresh standalone readback, never a fabricated order or persistent print batch. */
    public function pdf(OneCAgentTask $source, OneCAgentTask $repair): string
    {
        $s = $this->source($source, 2);
        abort_unless($repair->created_by === auth()->id() && $repair->type === LabelCardRepairTaskHandler::TYPE, 403);
        if ($repair->status !== OneCAgentTask::DONE || data_get($source->payload, 'repair_task') !== $repair->id) {
            throw new DomainException('Нужно успешное подтверждение записи и отдельное свежее чтение после неё.');
        }
        $plan = $repair->payload['plan'];
        LabelCardRepairTaskHandler::verify($s['item'], $plan);
        $item = $s['item'];
        $unit = $item['ЕдиницаИзмерения'] ?? [];
        if (($item['ИспользоватьУпаковки'] ?? null) !== false || ($item['ИспользованиеХарактеристик'] ?? '') !== 'НеИспользовать' || ($unit['Ref_Key'] ?? '') !== ($item['ЕдиницаИзмерения_Key'] ?? null) || ($unit['DeletionMark'] ?? true) !== false || ($unit['ТипИзмеряемойВеличины'] ?? '') !== 'КоличествоШтук') {
            throw new DomainException('Не подтверждена базовая штучная единица без упаковок и характеристик.');
        }
        $codes = array_values(array_filter($s['barcodes'], fn ($r) => ($r['Номенклатура_Key'] ?? '') === $item['Ref_Key'] && ($r['Характеристика_Key'] ?? '') === self::ZERO && ($r['Упаковка_Key'] ?? '') === self::ZERO));
        if (count($codes) !== 1 || ($codes[0]['Штрихкод'] ?? '') !== $plan['barcode']) {
            throw new DomainException('Штрихкод изменился либо связь неоднозначна.');
        }
        $fields = [];
        foreach ($plan['properties'] as $p) {
            $row = array_values(array_filter($item['ДополнительныеРеквизиты'], fn ($r) => $r['Свойство_Key'] === $p['key']))[0];
            $fields[$p['field']] = $row['Значение'];
        }
        $fields['country'] = $s['country']['Description'];
        $fields['importer'] = $s['importer']['НаименованиеПолное'];
        $line = ['item_key' => $item['Ref_Key'], 'characteristic_key' => self::ZERO, 'package_key' => self::ZERO, 'name' => $item['Description'], 'variant' => '', 'article' => $item['Артикул'], 'quantity' => 1];
        $line['marking'] = ['origin' => 'onec_nomenclature', 'confirmed' => true, 'document' => 'Номенклатура 1С · чтение №'.$source->id, 'fields' => $fields] + array_intersect_key($line, array_flip(['item_key', 'characteristic_key', 'package_key']));
        $marking = app(LabelMarking::class)->resolve($line);
        if ($marking['errors'] || ! $marking['confirmed']) {
            throw new DomainException(implode(' ', $marking['errors']));
        }
        $line['marking']['lines'] = $marking['print'];
        $line['layout'] = app(LabelBarcode::class)->layout($codes[0]['Штрихкод'], $fields['barcode_type'], 203, '70x100');
        $line['text'] = app(LabelPdf::class)->textLines($line, '70x100', $line['layout']);

        return app(LabelPdf::class)->render(new ProductLabelBatch(['format' => '70x100', 'dpi' => 203, 'lines' => [$line]]));
    }
}
