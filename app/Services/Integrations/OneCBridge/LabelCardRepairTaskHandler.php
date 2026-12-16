<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;

final class LabelCardRepairTaskHandler implements OneCAgentTaskHandler
{
    public const TYPE = 'onec_label_card_repair';

    public const MIN_VERSION = 22;

    public function label(): string
    {
        return 'Подтверждённые реквизиты → карточка 1С (без заказа)';
    }

    public function authorize(OneCAgentTask $task): void
    {
        $p = $task->payload;
        $u = User::find($task->created_by);
        $source = OneCAgentTask::find($p['source_task'] ?? 0);
        if (! $u?->is_active || ! $u->isAdmin() || ($p['approved_by'] ?? null) !== $u->id || ! $source || $source->created_by !== $u->id || ! data_get($source->payload, 'label_card') || $source->status !== OneCAgentTask::DONE || data_get($source->payload, 'keys.item') !== data_get($p, 'plan.item_key') || empty($p['approved_at']) || Carbon::parse($p['approved_at'])->lt(now()->subMinutes(30))) {
            throw new DomainException('Подтверждение записи утратило силу. Перечитайте карточку и подтвердите заново.');
        }
    }

    public function lines(OneCAgentTask $task): array
    {
        $this->authorize($task);

        return ['label_card_plan|'.base64_encode(json_encode($task->payload['plan'], JSON_UNESCAPED_UNICODE))];
    }

    public function claimed(OneCAgentTask $task): void
    {
        try {
            $this->authorize($task);
        } catch (DomainException $e) {
            $task->update(['status' => OneCAgentTask::FAILED, 'error' => $e->getMessage(), 'finished_at' => now()]);
        }
    }

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        if (! $result['ok']) {
            return null;
        }
        $p = ODataReadTaskHandler::part($task->fresh(), 'label_item_readback');
        $rows = $p['json']['value'] ?? [];
        if ($p['code'] !== 200 || count($rows) !== 1 || isset($p['json']['odata.nextLink']) || isset($p['json']['@odata.nextLink'])) {
            throw new DomainException('Нет полного обратного чтения карточки 1С.');
        }
        self::verify($rows[0], $task->payload['plan']);

        return 'Реквизиты подтверждены обратным чтением 1С. Перед PDF перечитайте карточку и штрихкод.';
    }

    public static function verify(array $item, array $plan): void
    {
        if (($item['Ref_Key'] ?? '') !== $plan['item_key'] || ($item['Артикул'] ?? '') !== $plan['article'] || ($item['DeletionMark'] ?? true) !== false) {
            throw new DomainException('Обратный ответ относится к другой/удалённой карточке.');
        }
        foreach ($plan['references'] as $r) {
            if (($item[$r['field']] ?? '') !== $r['key']) {
                throw new DomainException('Не подтверждена ссылка: '.$r['field']);
            }
        }
        foreach ($plan['properties'] as $p) {
            $r = array_values(array_filter($item['ДополнительныеРеквизиты'] ?? [], fn ($r) => ($r['Свойство_Key'] ?? '') === $p['key']));
            if (count($r) !== 1 || ($r[0]['Значение_Type'] ?? '') !== 'Edm.String' || ($r[0]['Значение'] ?? null) !== $p['value']) {
                throw new DomainException('Не подтверждён реквизит: '.$p['field']);
            }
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
        return ProductLabels::getUrl(['task' => $task->id]);
    }
}
