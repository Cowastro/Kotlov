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
    public const ENTITIES = ['order' => 'Document_ЗаказКлиента', 'shipment' => 'Document_РеализацияТоваровУслуг'];

    public function lookup(array $input): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();
        $v = Validator::make($input, ['number' => 'required|string|max:40', 'document_type' => 'required|in:order,shipment', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'organization' => 'nullable|uuid'])->validate();
        $number = trim($v['number']);
        $short = preg_match('/^[0-9]{1,12}$/D', $number) === 1;
        $escaped = str_replace("'", "''", $number);
        $filter = $short ? "endswith(Number,'".$escaped."')" : "Number eq '".$escaped."'";
        $from = $v['from'] ?? now('Europe/Minsk')->startOfYear()->format('Y-m-d');
        $to = $v['to'] ?? now('Europe/Minsk')->endOfYear()->format('Y-m-d');
        if (CarbonImmutable::parse($to)->lt(CarbonImmutable::parse($from)) || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw new \DomainException('Уточните даты: поиск ограничен одним годом.');
        }
        $filter .= " and Date ge datetime'".$from."T00:00:00' and Date lt datetime'".CarbonImmutable::parse($to)->addDay()->format('Y-m-d')."T00:00:00'";
        if (! empty($v['organization'])) {
            $filter .= " and Организация_Key eq guid'".$v['organization']."'";
        }
        $metadata = OneCAgentTask::where('created_by', auth()->id())->where('payload->product_labels', true)->whereNotNull('payload->queries->label_metadata')->whereIn('status', array_merge(OneCAgentTask::ACTIVE, [OneCAgentTask::DONE]))->where('created_at', '>=', now()->subHour())->latest('id')->first() ?? $this->metadata();

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · поиск '.substr(hash('sha256', json_encode($v)), 0, 16), auth()->user(), ['product_labels' => true, 'label_entity' => self::ENTITIES[$v['document_type']], 'label_lookup_number' => $number, 'metadata_task_id' => $metadata->id, 'queries' => ['label_orders' => ODataReadTaskHandler::path(self::ENTITIES[$v['document_type']], ['$filter' => $filter, '$top' => '51'])]]);
    }

    public function request(array $input): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();
        $v = Validator::make($input, ['number' => 'required|string|max:40', 'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'organization' => 'required|uuid', 'document_type' => 'nullable|in:order,shipment'])->validate();
        if (CarbonImmutable::parse($v['from'])->diffInDays(CarbonImmutable::parse($v['to'])) > 31) {
            throw new \DomainException('Диапазон чтения — не более 31 дня.');
        }
        $entity = self::ENTITIES[$v['document_type'] ?? 'order'];
        $filter = "Number eq '".str_replace("'", "''", $v['number'])."' and Date ge datetime'".$v['from']."T00:00:00' and Date lt datetime'".CarbonImmutable::parse($v['to'])->addDay()->format('Y-m-d')."T00:00:00' and Организация_Key eq guid'".$v['organization']."'";

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · чтение '.substr(hash('sha256', json_encode($v)), 0, 16), auth()->user(), ['product_labels' => true, 'label_entity' => $entity, 'queries' => ['label_orders' => ODataReadTaskHandler::path($entity, ['$filter' => $filter, '$top' => '51'])]]);
    }

    public static function lookupMatches(string $number, string $candidate): bool
    {
        return preg_match('/^[0-9]{1,12}$/D', $number) === 1
            ? preg_match('/(?:^|-)0*'.preg_quote(ltrim($number, '0') ?: '0', '/').'$/uD', $candidate) === 1
            : $number === $candidate;
    }

    public function authorizeRelatedOrders(array $document, ?User $actor = null): void
    {
        foreach (array_merge([$document], $document['Товары'] ?? []) as $row) {
            if (($row['ЗаказКлиента_Type'] ?? null) === 'StandardODATA.Document_ЗаказКлиента' && Str::isUuid($row['ЗаказКлиента'] ?? '') && $row['ЗаказКлиента'] !== OneCReferences::ZERO) {
                app(LabelPreview::class)->authorizeDocumentKey($row['ЗаказКлиента'], $actor);
            }
        }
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

        if (! $lines) {
            throw new \DomainException('В документе нет действующих строк для печати: строки отменены либо состав не получен. Проверьте документ 1С; отменённые позиции не печатаются.');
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
        if (isset($orders->payload['label_lookup_number']) && ! self::lookupMatches($orders->payload['label_lookup_number'], $doc['Number'] ?? '')) {
            throw new \DomainException('Номер документа не соответствует поиску.');
        }
        $this->authorizeRelatedOrders($doc);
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
        $entity = $orders->payload['label_entity'] ?? self::ENTITIES['order'];
        if (! in_array($entity, self::ENTITIES, true)) {
            throw new \DomainException('Неизвестный тип документа.');
        }
        $queries = ['label_orders' => ODataReadTaskHandler::path($entity, ['$filter' => "Ref_Key eq guid'".$doc['Ref_Key']."'", '$top' => '2'])];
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
        if ($schema['template_entity']) {
            $queries['label_templates'] = ODataReadTaskHandler::path($schema['template_entity'], ['$select' => 'Ref_Key,Description,DeletionMark,ТипШтрихкода,Назначение,ДляЧего,ДляЧего_Type', '$filter' => 'DeletionMark eq false', '$top' => '1001']);
        }

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · полные данные '.$doc['Ref_Key'], auth()->user(), ['product_labels' => true, 'label_entity' => $entity, 'label_document_key' => $doc['Ref_Key'], 'label_field_map' => app(LabelOneCFields::class)->mapping(), 'metadata_task_id' => $metadata->id, 'label_barcode_schema' => $schema['barcode_schema'], 'queries' => app(LabelParties::class)->queries($queries, app(LabelLibrary::class)->bindings($doc['Ref_Key'], $doc['Организация_Key'] ?? '', $parts))]);
    }

    /** Explicit manager choice of an existing 1C print template; never write a 1C setting. */
    public function withTemplate(OneCAgentTask $source, string $key): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();
        abort_unless($source->created_by === auth()->id() && data_get($source->payload, 'product_labels') === true, 403);
        $templates = $this->templates($source);
        if (! collect($templates)->contains('Ref_Key', $key) || ! isset($source->payload['label_document_key'])) {
            throw new \DomainException('Выбранный шаблон не подтверждён ответом 1С.');
        }
        $p = $source->payload;
        $queries = $p['queries'];
        $queries['label_templates'] = ODataReadTaskHandler::path('Catalog_ШаблоныЭтикетокИЦенников', ['$filter' => "Ref_Key eq guid'".$key."'", '$select' => 'Ref_Key,Description,DeletionMark,ТипШтрихкода,Назначение,ДляЧего,ДляЧего_Type', '$top' => '2']);

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · шаблон '.$key.' · '.$source->id, auth()->user(), array_merge(array_intersect_key($p, array_flip(['product_labels', 'label_entity', 'label_document_key', 'label_field_map', 'metadata_task_id', 'label_barcode_schema'])), ['queries' => $queries, 'label_template_key' => $key]));
    }

    public function templates(OneCAgentTask $task): array
    {
        if (! isset($task->payload['queries']['label_templates'])) {
            return [];
        }

        $items = array_column($this->completeRows(ODataReadTaskHandler::part($task, 'label_items')), 'Ref_Key');

        return array_values(array_filter($this->completeRows(ODataReadTaskHandler::part($task, 'label_templates')), fn ($t) => ($t['DeletionMark'] ?? true) === false && Str::isUuid($t['Ref_Key'] ?? '') && in_array($t['ТипШтрихкода'] ?? null, ['EAN13', 'EAN8'], true) && ($t['Назначение'] ?? null) === 'ЭтикеткаДляТоваров' && ($t['ДляЧего_Type'] ?? null) === 'StandardODATA.Catalog_Номенклатура' && (($t['ДляЧего'] ?? null) === OneCReferences::ZERO || (count(array_unique($items)) === 1 && in_array($t['ДляЧего'] ?? null, $items, true)))));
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
        $this->authorizeRelatedOrders($doc, $actor);
        $items = collect($this->completeRows(ODataReadTaskHandler::part($task, 'label_items')))->keyBy('Ref_Key');
        $packages = collect($this->completeRows(ODataReadTaskHandler::part($task, 'label_packages')))->keyBy('Ref_Key');
        $chars = array_key_exists('label_characteristics', $task->payload['queries']) ? collect($this->completeRows(ODataReadTaskHandler::part($task, 'label_characteristics')))->keyBy('Ref_Key') : collect();
        $barcodePart = ODataReadTaskHandler::part($task, 'label_barcodes');
        $this->completeRows($barcodePart);
        $barcodes = app(LabelOneCBarcodes::class)->normalize($barcodePart['json'], $task->payload['label_barcode_schema'] ?? ['unit_field' => 'Упаковка_Key', 'type_field' => 'ТипШтрихкода']);
        $template = null;
        if ($key = data_get($task->payload, 'label_template_key')) {
            $template = collect($this->templates($task))->firstWhere('Ref_Key', $key);
            if (! $template) {
                throw new \DomainException('Выбранный шаблон 1С удалён, недоступен или имеет неподдерживаемый тип.');
            }
        }
        $parties = app(LabelParties::class);
        $profile = isset($task->payload['queries']['label_party_factory']) ? app(LabelLibrary::class)->bindings($doc['Ref_Key'], $doc['Организация_Key'] ?? '', $doc['Товары'] ?? []) : null;
        $lines = [];
        foreach ($doc['Товары'] ?? [] as $i => $row) {
            if (($row['Отменено'] ?? false) === true) {
                continue;
            }
            $ik = $row['Номенклатура_Key'] ?? null;
            $ck = $row['Характеристика_Key'] ?? null;
            $pk = $row['Упаковка_Key'] ?? null;
            $item = $items->get($ik);
            $char = $chars->get($ck);
            if (! $item || ! $ck || ($ck !== OneCReferences::ZERO && ! $char) || ($item['DeletionMark'] ?? true) !== false) {
                throw new \DomainException('Нет полного подтверждения товара и характеристики.');
            }
            $matches = array_values(array_filter($barcodes, fn ($b) => ($b['Номенклатура_Key'] ?? null) === $ik && ($b['Характеристика_Key'] ?? null) === $ck && ($b['Упаковка_Key'] ?? null) === $pk));
            if ($pk === OneCReferences::ZERO) {
                $pack = $item['ЕдиницаИзмерения'] ?? null;
                // A separate package barcode must never stand in for the base piece.
                $pieceWithPackages = ($item['ИспользоватьУпаковки'] ?? null) === true
                    && $ck === OneCReferences::ZERO
                    && ($item['ИспользованиеХарактеристик'] ?? null) === 'НеИспользовать'
                    && ($pack['ТипИзмеряемойВеличины'] ?? null) === 'КоличествоШтук'
                    && data_get($task->payload, 'label_barcode_schema.unit_field') === 'Упаковка_Key'
                    && count($matches) === 1 && filled($matches[0]['Штрихкод'] ?? null);
                if ((($item['ИспользоватьУпаковки'] ?? null) !== false && ! $pieceWithPackages) || ! is_array($pack) || ($pack['Ref_Key'] ?? null) !== ($item['ЕдиницаИзмерения_Key'] ?? null) || ! Str::isUuid($pack['Ref_Key'] ?? '') || $pack['Ref_Key'] === OneCReferences::ZERO || ! is_numeric($row['КоличествоУпаковок'] ?? null) || (float) $row['КоличествоУпаковок'] !== (float) ($row['Количество'] ?? -1)) {
                    throw new \DomainException('Пустая упаковка: не подтверждены основная единица, штучный учёт и количество 1:1.');
                }
                // A base unit is not a conversion package; its numerator/denominator may both be zero in 1C.
                // Keep the ZERO package key for exact barcode identity, do not replace it by the base unit GUID.
            } else {
                $pack = $packages->get($pk);
                if (! $pack || ! is_numeric($pack['Числитель'] ?? null) || ! is_numeric($pack['Знаменатель'] ?? null) || (float) $pack['Знаменатель'] <= 0 || (float) $pack['Числитель'] / (float) $pack['Знаменатель'] !== 1.0) {
                    throw new \DomainException('Не подтверждены упаковка по 1 штуке и коэффициент 1.');
                }
            }
            if (! str_starts_with($item['Артикул'] ?? '', 'TS.') || ($pack['DeletionMark'] ?? true) !== false || ! in_array(mb_strtolower(trim($pack['Description'] ?? '', ' .')), ['шт', 'штука', 'штуки'], true)) {
                throw new \DomainException('Не подтверждены категория Теплов и Сухов и штучная единица.');
            }
            $barcode = null;
            if (count($matches) === 1) {
                $b = $matches[0];
                $type = match ($b['ТипШтрихкода'] ?? null) {
                    'EAN13','EAN-13' => 'EAN13','EAN8','EAN-8' => 'EAN8',default => null
                };
                $templateType = $template['ТипШтрихкода'] ?? null;
                if ($templateType && filled($b['ТипШтрихкода'] ?? null) && $type !== $templateType) {
                    throw new \DomainException('Тип регистра штрихкодов противоречит выбранному шаблону 1С.');
                }
                $type ??= $templateType;
                $barcode = ['code' => (string) ($b['Штрихкод'] ?? ''), 'type' => $type, 'item_key' => $ik, 'characteristic_key' => $ck, 'package_key' => $pk, 'origin' => 'onec_exact', 'evidence' => 'OneCBridge #'.$task->id.' · '.($task->finished_at ?? now())->toIso8601String().($template ? ' · тип из шаблона 1С '.$template['Ref_Key'] : '')];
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
            $idx = array_key_last($lines);
            if ($binding = $parties->forLine($profile, $lines[$idx])) {
                $lines[$idx] = $parties->supplement($binding, $lines[$idx], $item, $doc['Организация_Key'],
                    fn ($name) => $this->completeRows(ODataReadTaskHandler::part($task, $name)));
            }
        }

        if (! $lines) {
            throw new \DomainException('В документе нет действующих строк для печати: строки отменены либо состав не получен. Проверьте документ 1С; отменённые позиции не печатаются.');
        }

        return ['version' => 1, 'document_key' => $doc['Ref_Key'], 'number' => $doc['Number'], 'date' => $doc['Date'], 'exported_at' => ($task->finished_at ?? now())->toIso8601String(), 'organization_key' => $doc['Организация_Key'], 'organization' => OneCReference::where('kind', 'organization')->where('ref_key', $doc['Организация_Key'])->value('description') ?? '1С', 'source' => 'Полное чтение OneCBridge #'.$task->id.'; обязательная маркировка требует паспорта производителя', 'lines' => $lines];
    }
}
