<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Resources\OneCItems\OneCItemResource;
use App\Models\OneCAgentTask;
use App\Models\User;
use App\Services\ProductLabels\LabelOneCFields;
use DomainException;

final class ItemRequisitesTaskHandler implements OneCAgentTaskHandler
{
    public const TYPE = 'onec_item_requisites';

    public const MIN_VERSION = 24;

    public function label(): string
    {
        return 'Изготовитель → штатное поле номенклатуры 1С';
    }

    public function lines(OneCAgentTask $task): array
    {
        app(OneCItemRequisites::class)->authorizeTask($task);
        $p = $task->payload;

        return ['label_contract|2', 'label_item|'.$p['item_key'], 'label_version|'.base64_encode($p['data_version']), 'label_changes|'.base64_encode(json_encode($p['changes'], JSON_UNESCAPED_UNICODE))];
    }

    public function claimed(OneCAgentTask $task): void
    {
        try {
            app(OneCItemRequisites::class)->authorizeTask($task);
        } catch (\Throwable $e) {
            $task->update(['status' => OneCAgentTask::FAILED, 'finished_at' => now(), 'error' => 'Подтверждение записи утратило силу. Перечитайте выбор и подтвердите заново.']);
        }
    }

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        if (! $result['ok']) {
            return 'Изготовитель не подтверждён: смотрите точную ошибку, повторной записи нет.';
        }
        $part = ODataReadTaskHandler::part($task, 'label_item_readback');
        $j = $part['json'];
        $rows = $j['value'] ?? [];
        if ($part['code'] !== 200 || count($rows) !== 1 || isset($j['odata.nextLink']) || isset($j['@odata.nextLink']) || ($rows[0]['Ref_Key'] ?? '') !== $task->payload['item_key'] || ($rows[0]['DeletionMark'] ?? true) !== false || ($rows[0]['IsFolder'] ?? true) !== false) {
            throw new DomainException('Нет точного обратного чтения карточки 1С.');
        }
        LabelOneCFields::checkReadback($rows[0], $task->payload['changes']);
        $source = OneCAgentTask::findOrFail($task->payload['source_task_id']);
        $old = collect(ODataReadTaskHandler::part($source, 'requisite_items')['json']['value'] ?? [])->firstWhere('Ref_Key', $task->payload['item_key']);
        foreach (['СтранаПроисхождения_Key', 'ПроизводительИмпортерКонтрагент_Key'] as $field) {
            if (! array_key_exists($field, $rows[0]) || $rows[0][$field] !== ($old[$field] ?? null)) {
                throw new DomainException('Другой реквизит 1С изменился: нужна сверка.');
            }
        }
        try {
            $next = app(OneCItemRequisites::class)->read([$task->payload['item_key']], User::findOrFail($task->created_by), (string) $task->id);
            $p = $task->payload;
            $p['refresh_task_id'] = $next->id;
            $task->update(['payload' => $p]);

            return 'Изготовитель записан и подтверждён GET; перечитываются штатные реквизиты для таблицы.';
        } catch (DomainException $e) {
            return 'Изготовитель подтверждён GET. Нажмите «Прочитать реквизиты из 1С» для обновления таблицы.';
        }
    }

    public function requeued(OneCAgentTask $task): void
    {
        $p = $task->payload;
        unset($p['parts']);
        $task->update(['payload' => $p]);
    }

    public function cancelled(OneCAgentTask $task): void {}

    public function url(OneCAgentTask $task): ?string
    {
        return OneCItemResource::getUrl('index');
    }
}
