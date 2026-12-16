<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Services\ProductLabels\LabelOneCFields;
use App\Services\ProductLabels\LabelSync;
use DomainException;

final class LabelItemUpdateTaskHandler implements OneCAgentTaskHandler
{
    public const TYPE = 'onec_label_item_update';

    public const MIN_VERSION = 21;

    public function label(): string
    {
        return 'Реквизиты этикетки → существующая номенклатура 1С';
    }

    public function lines(OneCAgentTask $task): array
    {
        app(LabelSync::class)->authorizeUpdateTask($task);
        $p = $task->payload;
        if (($p['approved_by'] ?? null) !== $task->created_by || empty($p['approved_at'])) {
            throw new DomainException('Нет подтверждения человека на запись реквизитов.');
        }

        return ['label_contract|1', 'label_item|'.$p['item_key'], 'label_version|'.base64_encode($p['data_version']), 'label_changes|'.base64_encode(json_encode($p['changes'], JSON_UNESCAPED_UNICODE)),
            'get|label_item_readback|'.$p['queries']['label_item_readback']];
    }

    public function claimed(OneCAgentTask $task): void
    {
        try {
            app(LabelSync::class)->authorizeUpdateTask($task);
        } catch (\Throwable $e) {
            $task->update(['status' => OneCAgentTask::FAILED, 'finished_at' => now(), 'error' => 'Права/подтверждение записи утратили силу. Перечитайте 1С и подтвердите заново.']);
        }
    }

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        if (! $result['ok']) {
            return 'Запись реквизитов не подтверждена; печать остаётся заблокированной.';
        }
        $part = ODataReadTaskHandler::part($task, 'label_item_readback');
        $json = $part['json'];
        $rows = $json['value'] ?? [];
        $item = count($rows) === 1 && ! isset($json['odata.nextLink']) && ! isset($json['@odata.nextLink']) ? $rows[0] : null;
        if ($part['code'] !== 200 || ! is_array($item) || ($item['Ref_Key'] ?? null) !== $task->payload['item_key'] || ($item['DeletionMark'] ?? true) !== false) {
            throw new DomainException('Нет точного обратного ответа номенклатуры 1С.');
        }
        LabelOneCFields::checkReadback($item, $task->payload['changes']);
        app(LabelSync::class)->afterUpdate($task);

        return 'Реквизиты записаны и подтверждены обратным GET. Запрошено свежее чтение заказа перед предпросмотром.';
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
        return ProductLabels::getUrl(['task' => $task->id, 'document' => $task->payload['document_id'] ?? null]);
    }
}
