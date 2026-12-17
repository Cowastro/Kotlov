<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCAgentTask;

class PurchaseDraftHandler extends SupplierOrderTaskHandler
{
    public const TYPE = 'purchase_draft';

    public function label(): string
    {
        return 'Поступление по накладной';
    }

    public function lines(OneCAgentTask $task): array
    {
        return ['entity|'.OneCPurchaseCosts::ENTITY, 'find|'.$task->payload['find'], 'body|'.base64_encode(json_encode($task->payload['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))];
    }

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        if (! $result['ok']) {
            return null;
        }

        return 'Поступление 1С '.($result['data']['document_number'] ?? '').' · проверьте документ в 1С';
    }

    public function requeued(OneCAgentTask $task): void {}

    public function cancelled(OneCAgentTask $task): void {}

    public function url(OneCAgentTask $task): ?string
    {
        return null;
    }
}
