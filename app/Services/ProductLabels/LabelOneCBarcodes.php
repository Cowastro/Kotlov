<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LabelOneCBarcodes
{
    public function request(string $itemKey, OneCAgentTask $metadata): OneCAgentTask
    {
        app(LabelPreview::class)->authorize();
        abort_unless($metadata->created_by === auth()->id() && data_get($metadata->payload, 'product_labels') === true, 403);
        if (! Str::isUuid($itemKey)) {
            throw new DomainException('Нужен точный GUID номенклатуры 1С, не название или штрихкод из XLS.');
        }
        if ($metadata->status !== OneCAgentTask::DONE || ! $metadata->finished_at || $metadata->finished_at->lt(now()->subHours(2))) {
            throw new DomainException('Сначала получите свежие метаданные 1С.');
        }
        $part = ODataReadTaskHandler::part($metadata, 'label_metadata');
        if ($part['code'] !== 200 || ! is_string($part['raw']) || $part['raw'] === '') {
            throw new DomainException('Не получены метаданные 1С.');
        }
        $schema = app(LabelOneCSchema::class)->discover($part['raw'])['barcode_schema'];
        $itemKey = strtolower($itemKey);
        $title = 'Этикетки · штрихкоды '.substr(hash('sha256', auth()->id().'|'.$itemKey.'|'.$metadata->id), 0, 24);

        return DB::transaction(function () use ($metadata, $itemKey, $title, $schema): OneCAgentTask {
            // Serialize repeated clicks for the same metadata snapshot without locking business data.
            OneCAgentTask::query()->whereKey($metadata->id)->lockForUpdate()->firstOrFail();
            $existing = OneCAgentTask::where('title', $title)->where('created_by', auth()->id())->where('type', 'odata_read')->whereIn('status', OneCAgentTask::ACTIVE)->first();
            if ($existing) {
                return $existing;
            }

            return app(OneCAgentTasks::class)->enqueue('odata_read', null, $title, auth()->user(), ['product_labels' => true, 'label_barcode_check' => true, 'label_item_key' => $itemKey, 'label_barcode_schema' => $schema, 'metadata_task_id' => $metadata->id, 'queries' => [
                'label_items' => ODataReadTaskHandler::path('Catalog_Номенклатура', ['$filter' => "Ref_Key eq guid'".$itemKey."'", '$top' => '2']),
                'label_barcodes' => ODataReadTaskHandler::path($schema['entity'], ['$filter' => "Номенклатура_Key eq guid'".$itemKey."'", '$top' => '1001'])]]);
        });
    }

    public function normalize(array $json, array $schema): array
    {
        $rows = $this->rows($json);
        $unit = $schema['unit_field'] ?? 'Упаковка_Key';
        $type = $schema['type_field'] ?? null;
        if (! in_array($unit, ['Упаковка_Key', 'ЕдиницаИзмерения_Key'], true) || ($type !== null && $type !== 'ТипШтрихкода')) {
            throw new DomainException('Неизвестный контракт регистра штрихкодов.');
        }
        $out = [];
        $owners = [];
        foreach ($rows as $r) {
            if (! is_array($r)) {
                throw new DomainException('Неверная строка регистра 1С.');
            }
            if ($type && isset($r[$type]) && ! is_string($r[$type])) {
                throw new DomainException('Неверный тип поля кодировки штрихкода.');
            }
            foreach (['Номенклатура_Key', 'Характеристика_Key', $unit] as $k) {
                if (! is_string($r[$k] ?? null) || ! Str::isUuid($r[$k])) {
                    throw new DomainException('Регистр не вернул точную связку товара, характеристики и единицы/упаковки.');
                }
            }
            $code = $r['Штрихкод'] ?? null;
            if (! is_string($code) || $code === '' || strlen($code) > 128 || preg_match('/[\x00-\x1f\x7f]/', $code)) {
                throw new DomainException('Регистр вернул пустой или нестроковый штрихкод. Код не восстанавливается из артикула/GTIN/XLS.');
            }
            $owner = strtolower($r['Номенклатура_Key'].'|'.$r['Характеристика_Key'].'|'.$r[$unit]);
            $owners[$code][$owner] = true;
            $out[] = ['Номенклатура_Key' => strtolower($r['Номенклатура_Key']), 'Характеристика_Key' => strtolower($r['Характеристика_Key']), 'Упаковка_Key' => strtolower($r[$unit]), 'Штрихкод' => $code, 'ТипШтрихкода' => $type ? ($r[$type] ?? null) : null, 'source_unit_field' => $unit];
        }
        foreach ($owners as $o) {
            if (count($o) > 1) {
                throw new DomainException('Один штрихкод привязан к разным товарам, характеристикам или упаковкам. Нужна проверка регистра 1С.');
            }
        }

        return $out;
    }

    private function rows(array $json): array
    {
        if (! isset($json['value']) || ! is_array($json['value']) || ! array_is_list($json['value']) || count($json['value']) >= 1001 || isset($json['odata.nextLink']) || isset($json['@odata.nextLink']) || isset($json['__next'])) {
            throw new DomainException('Ответ регистра неполный или требует следующую страницу.');
        }

        return $json['value'];
    }

    public function result(OneCAgentTask $task): array
    {
        app(LabelPreview::class)->authorize();
        abort_unless($task->created_by === auth()->id() && data_get($task->payload, 'label_barcode_check') === true, 403);
        if ($task->status !== OneCAgentTask::DONE) {
            throw new DomainException('Чтение регистра ещё не завершено успешно.');
        }
        $item = ODataReadTaskHandler::part($task, 'label_items');
        $barcodes = ODataReadTaskHandler::part($task, 'label_barcodes');
        if ($item['code'] !== 200 || $barcodes['code'] !== 200) {
            throw new DomainException('Не получен успешный полный ответ 1С; снимок/XLS не подставляется.');
        }
        $items = $this->rows($item['json'] ?? []);
        if (count($items) !== 1 || ! is_array($items[0]) || strtolower($items[0]['Ref_Key'] ?? '') !== $task->payload['label_item_key'] || ($items[0]['DeletionMark'] ?? true) !== false) {
            throw new DomainException('Ответ не подтверждает выбранную номенклатуру.');
        }
        $rows = $this->normalize($barcodes['json'] ?? [], $task->payload['label_barcode_schema']);
        $counts = [];
        foreach ($rows as $r) {
            if ($r['Номенклатура_Key'] !== $task->payload['label_item_key']) {
                throw new DomainException('Ответ содержит штрихкод другого товара.');
            }
            $k = $r['Характеристика_Key'].'|'.$r['Упаковка_Key'];
            $counts[$k] = ($counts[$k] ?? 0) + 1;
        }

        return ['item' => $items[0], 'rows' => $rows, 'ambiguous' => collect($counts)->contains(fn ($n) => $n > 1), 'source' => $task->payload['label_barcode_schema']['entity'], 'read_at' => $task->finished_at];
    }
}
