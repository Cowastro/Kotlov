<?php

namespace Tests\Concerns;

use App\Models\OneCAgentTask;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Models\Setting;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\ProductLabels\LabelMarking;
use Illuminate\Support\Facades\Storage;

trait LabelOneCFixture
{
    protected function nativeSource(array $d): OneCAgentTask
    {
        $map = [];
        foreach (array_keys(LabelMarking::FIELDS) as $i => $field) {
            $map[$field] = ['kind' => 'additional', 'property_key' => sprintf('ffffffff-0000-0000-0000-%012d', $i + 1), 'column' => 'Значение'];
        }
        Setting::set('product_label_onec_fields', json_encode($map));
        $rows = [];
        $items = [];
        $chars = [];
        $packs = [];
        $barcodes = [];
        foreach ($d['lines'] as $l) {
            $rows[] = ['LineNumber' => $l['line_key'], 'Номенклатура_Key' => $l['item_key'], 'Характеристика_Key' => $l['characteristic_key'], 'Упаковка_Key' => $l['package_key'], 'Количество' => $l['quantity']];
            $extras = [];
            foreach ($map as $field => $spec) {
                $extras[] = ['Свойство_Key' => $spec['property_key'], 'Значение_Type' => 'Edm.String', 'Значение' => (string) ($l['marking']['fields'][$field] ?? ''), 'ТекстоваяСтрока' => ''];
            }
            $items[] = ['Ref_Key' => $l['item_key'], 'Description' => $l['name'], 'НаименованиеПолное' => $l['name'], 'Артикул' => $l['article'], 'DeletionMark' => false, 'IsFolder' => false, 'DataVersion' => 'AAAAAAAB', 'ДополнительныеРеквизиты' => $extras, 'Производитель_Key' => '00000000-0000-0000-0000-000000000000', 'СтранаПроисхождения_Key' => '00000000-0000-0000-0000-000000000000'];
            $chars[] = ['Ref_Key' => $l['characteristic_key'], 'Description' => $l['variant']];
            $packs[] = ['Ref_Key' => $l['package_key'], 'Description' => 'шт', 'Числитель' => 1, 'Знаменатель' => 1, 'DeletionMark' => false];
            $b = $l['barcode'] ?? null;
            if ($b) {
                $barcodes[] = ['Номенклатура_Key' => $b['item_key'], 'Характеристика_Key' => $b['characteristic_key'], 'Упаковка_Key' => $b['package_key'], 'ТипШтрихкода' => $b['type'], 'Штрихкод' => $b['code']];
            }
        }
        $parts = ['label_orders' => [['Ref_Key' => $d['document_key'], 'Number' => $d['number'], 'Date' => $d['date'], 'Организация_Key' => $d['organization_key'], 'DeletionMark' => false, 'Товары' => $rows]], 'label_items' => $items, 'label_packages' => $packs, 'label_characteristics' => $chars, 'label_barcodes' => $barcodes];
        $queries = [];
        foreach ($parts as $name => $rows) {
            $queries[$name] = ODataReadTaskHandler::path($name === 'label_orders' ? 'Document_ЗаказКлиента' : 'Catalog_Номенклатура', ['$filter' => "Ref_Key eq guid'".$d['document_key']."'", '$top' => '1001']);
        }
        $task = OneCAgentTask::create(['type' => ODataReadTaskHandler::TYPE, 'title' => 'fixture native labels', 'status' => OneCAgentTask::DONE, 'created_by' => auth()->id(), 'finished_at' => now()->subSeconds(10), 'payload' => ['product_labels' => true, 'label_document_key' => $d['document_key'], 'label_field_map' => $map, 'queries' => $queries, 'parts' => array_fill_keys(array_keys($parts), ['code' => 200])]]);
        foreach ($parts as $name => $rows) {
            Storage::disk('local')->put(ODataReadTaskHandler::file($task, $name), json_encode(['value' => $rows], JSON_UNESCAPED_UNICODE));
        }

        return $task;
    }

    protected function completeLabelRead(OneCAgentTask $task, ?array $parts = null): OneCAgentTask
    {
        $doc = ProductLabelDocument::findOrFail($task->payload['label_document_id']);
        $source = OneCAgentTask::findOrFail($doc->source_task_id);
        $p = $task->payload;
        $p['parts'] = [];
        foreach ($p['queries'] as $name => $query) {
            $json = $parts[$name] ?? ODataReadTaskHandler::part($source, $name)['json'];
            $p['parts'][$name] = ['code' => 200];
            Storage::disk('local')->put(ODataReadTaskHandler::file($task, $name), json_encode($json, JSON_UNESCAPED_UNICODE));
        }
        $task->update(['status' => OneCAgentTask::SENDING, 'payload' => $p]);

        return app(OneCAgentTasks::class)->finish($task, ['ok' => true]);
    }

    protected function completeBatch(ProductLabelBatch $batch): void
    {
        $this->completeLabelRead(OneCAgentTask::findOrFail($batch->verification_task_id));
        $batch->refresh();
        $this->assertSame('verified', $batch->verification_status, json_encode($batch->verification_diff, JSON_UNESCAPED_UNICODE));
    }
}
