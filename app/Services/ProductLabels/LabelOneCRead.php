<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\OneCReference;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCReferences;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Raw read only. No sync flag and no DocumentStatusTaskHandler: no statuses/matching/import. */
final class LabelOneCRead
{
    public function request(array $input): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();
        $v = Validator::make($input, ['number' => 'required|string|max:40', 'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'organization' => 'required|uuid'])->validate();
        if (CarbonImmutable::parse($v['from'])->diffInDays(CarbonImmutable::parse($v['to'])) > 31) {
            throw new \DomainException('Диапазон чтения — не более 31 дня.');
        }
        $filter = "Number eq '".str_replace("'", "''", $v['number'])."' and Date ge datetime'".$v['from']."T00:00:00' and Date lt datetime'".CarbonImmutable::parse($v['to'])->addDay()->format('Y-m-d')."T00:00:00' and Организация_Key eq guid'".$v['organization']."'";

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · чтение '.substr(hash('sha256', json_encode($v)), 0, 16), auth()->user(), ['product_labels' => true, 'queries' => ['label_orders' => ODataReadTaskHandler::path('Document_ЗаказКлиента', ['$filter' => $filter, '$top' => '51'])]]);
    }

    public function metadata(): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · поля обмена', auth()->user(), ['product_labels' => true, 'queries' => ['label_metadata' => '%24metadata?$format=atom']]);
    }

    public function fromReference(OneCReference $ref): array
    {
        $lines = [];
        foreach ($ref->data['transfer']['lines'] ?? [] as $i => $r) {
            if ($r['cancelled'] ?? false) {
                continue;
            }$item = OneCItem::where('ref_key', $r['key'])->first();
            $unit = OneCReference::where('kind', 'unit')->where('ref_key', $r['unit_key'])->first();
            if (! $item || ! $unit || ! in_array(mb_strtolower(trim($unit->description, ' .')), ['шт', 'штука', 'штуки'], true)) {
                throw new \DomainException('Нет точной номенклатуры/штучной упаковки в срезе. Нужна полная выгрузка.');
            }
            $lines[] = ['line_key' => (string) ($i + 1), 'item_key' => $r['key'], 'characteristic_key' => $r['characteristic'] ?: OneCReferences::ZERO, 'package_key' => $r['unit_key'], 'unit' => 'шт', 'quantity' => $r['quantity'], 'name' => $item->description, 'variant' => '', 'article' => $item->article ?? '', 'category' => 'teplov-suhov'];
        }

        return ['version' => 1, 'document_key' => $ref->ref_key, 'number' => $ref->description, 'date' => $ref->code, 'exported_at' => $ref->synced_at?->toIso8601String(), 'organization_key' => $ref->data['org'] ?? '', 'organization' => OneCReference::where('kind', 'organization')->where('ref_key', $ref->data['org'] ?? '')->value('description') ?? '1С', 'source' => 'Срез OneCBridge: штрихкоды, исполнение и маркировка не подтверждены', 'lines' => $lines];
    }

    public function details(OneCAgentTask $orders, OneCAgentTask $metadata, string $key): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();
        abort_unless($orders->created_by === auth()->id() && $metadata->created_by === auth()->id()
            && data_get($orders->payload, 'product_labels') === true && data_get($metadata->payload, 'product_labels') === true, 403);
        $orderPart = ODataReadTaskHandler::part($orders, 'label_orders');
        $meta = ODataReadTaskHandler::part($metadata, 'label_metadata');
        if ($orderPart['code'] !== 200 || $meta['code'] !== 200) {
            throw new \DomainException('Сначала дождитесь успешного чтения заказа и метаданных.');
        }
        $schema = app(LabelOneCSchema::class)->discover($meta['raw']);
        $doc = collect($this->completeRows($orderPart))->first(fn ($d) => strtolower($d['Ref_Key'] ?? '') === strtolower($key));
        if (! $doc) {
            throw new \DomainException('Нет выбранного ID в прочитанном ответе 1С.');
        }
        app(LabelPreview::class)->authorizeDocumentKey($doc['Ref_Key']);
        $parts = (array) ($doc['Товары'] ?? []);
        if (! $parts || count($parts) > 200) {
            throw new \DomainException('Нужен полный заказ до 200 строк.');
        }
        $filter = function (array $keys): string {
            $out = [];
            foreach (array_unique($keys) as $k) {
                if (! Str::isUuid($k)) {
                    throw new \DomainException('В ответе нет точного ID характеристики/упаковки/номенклатуры.');
                }$out[] = "Ref_Key eq guid'".$k."'";
            }

            return implode(' or ', $out);
        };
        $items = array_column($parts, 'Номенклатура_Key');
        $chars = array_filter(array_column($parts, 'Характеристика_Key'), fn ($k) => $k !== OneCReferences::ZERO);
        $packs = array_column($parts, 'Упаковка_Key');
        if (count($items) !== count($parts) || count($packs) !== count($parts)) {
            throw new \DomainException('Ответ не содержит ID упаковки/номенклатуры каждой строки.');
        }
        $queries = ['label_orders' => ODataReadTaskHandler::path('Document_ЗаказКлиента', ['$filter' => "Ref_Key eq guid'".$doc['Ref_Key']."'", '$top' => '2'])];
        $itemQuery = ['$filter' => $filter($items), '$top' => '1001'];
        if ($schema['nomenclature_expands']) {
            $itemQuery['$expand'] = implode(',', $schema['nomenclature_expands']);
        }
        $queries['label_items'] = ODataReadTaskHandler::path('Catalog_Номенклатура', $itemQuery);
        $queries['label_packages'] = ODataReadTaskHandler::path('Catalog_УпаковкиЕдиницыИзмерения', ['$filter' => $filter($packs), '$top' => '1001']);
        if ($chars) {
            $queries['label_characteristics'] = ODataReadTaskHandler::path('Catalog_ХарактеристикиНоменклатуры', ['$filter' => $filter($chars), '$top' => '1001']);
        }
        $barcodeFilter = [];
        foreach (array_unique($items) as $k) {
            $barcodeFilter[] = "Номенклатура_Key eq guid'".$k."'";
        }
        $queries['label_barcodes'] = ODataReadTaskHandler::path($schema['barcode_entity'], ['$filter' => implode(' or ', $barcodeFilter), '$top' => '1001']);

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · полные данные '.$doc['Ref_Key'], auth()->user(), ['product_labels' => true, 'label_document_key' => $doc['Ref_Key'], 'label_field_map' => app(LabelOneCFields::class)->mapping(), 'metadata_task_id' => $metadata->id, 'label_barcode_schema' => $schema['barcode_schema'], 'queries' => $queries]);
    }

    private function completeRows(array $part): array
    {
        $json = $part['json'];
        if ($part['code'] !== 200 || ! is_array($json) || ! isset($json['value']) || ! is_array($json['value']) || isset($json['odata.nextLink']) || isset($json['@odata.nextLink']) || isset($json['__next']) || count($json['value']) >= 1001) {
            throw new \DomainException('Ответ 1С неполный, недоступен или требует следующую страницу. Печать не разрешена.');
        }

        return $json['value'];
    }

    public function fromTask(OneCAgentTask $task, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        app(LabelPreview::class)->authorize(null, $actor);
        abort_unless($task->created_by === $actor->id && data_get($task->payload, 'product_labels') === true, 403);
        $docs = $this->completeRows(ODataReadTaskHandler::part($task, 'label_orders'));
        if (count($docs) !== 1) {
            throw new \DomainException('Для предпросмотра нужен один точно выбранный заказ.');
        }$doc = $docs[0];
        app(LabelPreview::class)->authorizeDocumentKey($doc['Ref_Key'], $actor);
        if (($doc['DeletionMark'] ?? true) !== false) {
            throw new \DomainException('Пометка удаления или её отсутствие: проверьте документ 1С.');
        }
        $items = collect($this->completeRows(ODataReadTaskHandler::part($task, 'label_items')))->keyBy('Ref_Key');
        $packages = collect($this->completeRows(ODataReadTaskHandler::part($task, 'label_packages')))->keyBy('Ref_Key');
        $chars = array_key_exists('label_characteristics', $task->payload['queries']) ? collect($this->completeRows(ODataReadTaskHandler::part($task, 'label_characteristics')))->keyBy('Ref_Key') : collect();
        $barcodePart = ODataReadTaskHandler::part($task, 'label_barcodes');
        $this->completeRows($barcodePart);
        $barcodes = app(LabelOneCBarcodes::class)->normalize($barcodePart['json'], $task->payload['label_barcode_schema'] ?? ['unit_field' => 'Упаковка_Key', 'type_field' => 'ТипШтрихкода']);
        $lines = [];
        foreach ($doc['Товары'] ?? [] as $i => $row) {
            if (($row['Отменено'] ?? false) === true) {
                continue;
            }
            $ik = $row['Номенклатура_Key'] ?? null;
            $ck = $row['Характеристика_Key'] ?? null;
            $pk = $row['Упаковка_Key'] ?? null;
            $item = $items->get($ik);
            $pack = $packages->get($pk);
            $char = $chars->get($ck);
            if (! $item || ! $pack || ! $ck || ($ck !== OneCReferences::ZERO && ! $char) || ($item['DeletionMark'] ?? true) !== false || ($pack['DeletionMark'] ?? true) !== false) {
                throw new \DomainException('Нет полного подтверждения товара, характеристики и упаковки.');
            }
            if (! str_starts_with($item['Артикул'] ?? '', 'TS.') || ! in_array(mb_strtolower(trim($pack['Description'] ?? '', ' .')), ['шт', 'штука', 'штуки'], true) || (! is_numeric($pack['Числитель'] ?? null) || ! is_numeric($pack['Знаменатель'] ?? null) || (float) $pack['Знаменатель'] <= 0 || (float) $pack['Числитель'] / (float) $pack['Знаменатель'] !== 1.0)) {
                throw new \DomainException('Не подтверждены категория Теплов и Сухов, упаковка по 1 штуке и коэффициент 1.');
            }
            $matches = array_values(array_filter($barcodes, fn ($b) => ($b['Номенклатура_Key'] ?? null) === $ik && ($b['Характеристика_Key'] ?? null) === $ck && ($b['Упаковка_Key'] ?? null) === $pk));
            $barcode = null;
            if (count($matches) === 1) {
                $b = $matches[0];
                $type = match ($b['ТипШтрихкода'] ?? null) {
                    'EAN13','EAN-13' => 'EAN13','EAN8','EAN-8' => 'EAN8',default => null
                };
                $barcode = ['code' => (string) ($b['Штрихкод'] ?? ''), 'type' => $type, 'item_key' => $ik, 'characteristic_key' => $ck, 'package_key' => $pk, 'origin' => 'onec_exact', 'evidence' => 'OneCBridge #'.$task->id.' · '.($task->finished_at ?? now())->toIso8601String()];
            }
            $markFields = app(LabelOneCFields::class)->read($item, $task->payload['label_field_map'] ?? []);
            foreach (['manufacturer' => ['Производитель', 'Производитель_Key'], 'country' => ['СтранаПроисхождения', 'СтранаПроисхождения_Key']] as $field => [$expanded, $reference]) {
                $linked = $item[$expanded] ?? null;
                if (is_array($linked) && ($linked['Ref_Key'] ?? null) === ($item[$reference] ?? null) && ($linked['DeletionMark'] ?? true) === false && is_string($linked['Description'] ?? null)) {
                    if (filled($markFields[$field] ?? null) && $markFields[$field] !== $linked['Description']) {
                        throw new \DomainException('Реквизит 1С противоречит собственной ссылке номенклатуры.');
                    }
                    $markFields[$field] = $linked['Description'];
                }
            }
            $marking = ['origin' => 'onec_nomenclature', 'item_key' => $ik, 'characteristic_key' => $ck, 'package_key' => $pk, 'confirmed' => collect(LabelMarking::REQUIRED)->every(fn ($f) => filled($markFields[$f] ?? null)), 'document' => 'Catalog_Номенклатура · OneCBridge #'.$task->id, 'fields' => $markFields];
            $lines[] = ['line_key' => (string) ($row['LineNumber'] ?? ($i + 1)), 'item_key' => $ik, 'characteristic_key' => $ck, 'package_key' => $pk, 'unit' => 'шт', 'quantity' => $row['Количество'] ?? null, 'name' => filled($item['НаименованиеПолное'] ?? null) ? $item['НаименованиеПолное'] : $item['Description'], 'variant' => $char['Description'] ?? '', 'article' => $item['Артикул'], 'category' => 'teplov-suhov', 'barcode' => $barcode, 'marking' => $marking];
        }

        return ['version' => 1, 'document_key' => $doc['Ref_Key'], 'number' => $doc['Number'], 'date' => $doc['Date'], 'exported_at' => ($task->finished_at ?? now())->toIso8601String(), 'organization_key' => $doc['Организация_Key'], 'organization' => OneCReference::where('kind', 'organization')->where('ref_key', $doc['Организация_Key'])->value('description') ?? '1С', 'source' => 'Полное чтение OneCBridge #'.$task->id.'; обязательная маркировка требует паспорта производителя', 'lines' => $lines];
    }
}
