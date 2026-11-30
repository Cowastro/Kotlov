<x-filament::badge :color="\App\Services\Orders\FinshopOrderQueue::statusColor($order)" icon="heroicon-m-credit-card"
    size="sm" title="Текущий статус Finshop">
    Рассрочка · {{ \App\Services\Orders\FinshopOrderQueue::status($order) }}
</x-filament::badge>
