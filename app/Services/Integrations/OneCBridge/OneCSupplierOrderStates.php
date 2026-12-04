<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCSupplierOrder;
use App\Models\Order;
use Carbon\CarbonInterface;

/** Read the supplier order list's actual state independently of document posting. */
final class OneCSupplierOrderStates
{
    public const ENTITY = 'InformationRegister_СостоянияЗаказовПоставщикам';

    public function queries(?Order $order = null): array
    {
        $records = OneCSupplierOrder::query()->whereNotNull('onec_order_guid')->where('onec_deleted', false);
        if ($order) {
            $records->where('order_id', $order->id);
        } else {
            $records->where('created_at', '>', now()->subDays(60))
                ->where(fn ($q) => $q->whereNull('onec_state')->orWhere('onec_state', '!=', 'Закрыт'))
                ->whereHas('order', fn ($q) => $q->where('status', '!=', 'cancelled')->whereNull('archived_at'));
        }
        $queries = [];
        $keys = $records->orderBy('id')->pluck('onec_order_guid')->map(fn ($key) => strtolower($key))->unique()->values();
        foreach ($keys->chunk(5)->values() as $index => $chunk) {
            $queries['supplier_states_'.($index + 1)] = ODataReadTaskHandler::path(self::ENTITY, [
                '$filter' => $chunk->map(fn (string $key): string => "Заказ eq cast(guid'".$key."', 'Document_ЗаказПоставщику')")->implode(' or '),
            ]);
        }

        return $queries;
    }

    public function apply(array $rows, CarbonInterface $observedAt): void
    {
        foreach ($rows as $row) {
            $key = strtolower((string) ($row['Заказ'] ?? $row['Заказ_Key'] ?? ''));
            $state = trim((string) ($row['Состояние'] ?? ''));
            if ($key === '' || $state === '') {
                continue;
            }
            OneCSupplierOrder::query()->where('onec_order_guid', $key)->where('onec_deleted', false)
                ->where(fn ($q) => $q->whereNull('onec_state_checked_at')->orWhere('onec_state_checked_at', '<=', $observedAt))
                ->update(['onec_state' => $state, 'onec_state_checked_at' => $observedAt]);
        }
    }
}
