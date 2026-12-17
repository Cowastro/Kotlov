<?php

namespace App\Services\Orders;

use App\Filament\Resources\OneCAgentTasks\OneCAgentTaskResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\FinshopApplication;
use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SupplierOrderRequest;
use App\Services\Integrations\OneCBridge\ItemTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCItemCreator;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderExport;
use App\Services\Integrations\OneCBridge\OrderTaskHandler;
use App\Services\Shipping\Evropochta;

class OrderNextStep
{
    /** @return list<string> */
    public function actionCandidates(Order $order): array
    {
        if (! OrderResource::canEdit($order) || in_array($order->status, ['delivered', 'completed', 'cancelled'], true)) {
            return [];
        }

        return match (true) {
            $order->usesGuidedFulfillment() && $order->needsFulfillmentConfirmation() => ['confirmFulfillment', 'confirmItemFulfillment'],
            $this->catalogIssue($order) !== null => [],
            $this->pendingSupplierReply($order) !== null => ['recordSupplierEmailResponse'],
            FinshopApplication::supports($order) && $order->payment_status === 'pending'
                && in_array($order->status, ['checking', 'confirmed', 'processing'], true)
                && app(FinshopPortal::class)->enabled() => $order->finshop_send_attempted_at
                    ? ['manageFinshopApplication', 'createFinshopApplication']
                    : ['createFinshopApplication', 'manageFinshopApplication'],
            app(OrderProcurement::class)->blocker($order) !== null => app(OneCSupplierOrderExport::class)->pendingCount($order) > 0
                ? ['onecSupplierOrders'] : [],
            $order->needsEvropochtaShipment() => ['createEvropochtaShipment', 'prepareEvropochtaShipment'],
            app(OrderDeliveryPreparation::class)->needsPreparation($order) => ['prepareOrderDelivery'],
            $order->status === 'processing' && blank($order->onec_order_guid) => ['advanceWorkflow', 'onecOrder'],
            default => ['advanceWorkflow'],
        };
    }

    /** @return array{item: OrderItem, message: ?string, count: int}|null */
    public function fulfillmentIssue(Order $order): ?array
    {
        if (! OrderResource::canEdit($order) || ! in_array($order->status, ['new', 'checking', 'confirmed', 'processing'], true)) {
            return null;
        }

        $unassigned = $order->items->filter(fn (OrderItem $item): bool => blank($item->fulfillment_supplier_id)
            && in_array($item->fulfillment_route ?: $item->supplyContext()['status'], ['supplier_purchase', 'direct_supplier'], true));
        $canReviewOwnStock = $order->status !== 'new'
            && ! (filled($order->onec_order_guid) && ! $order->onec_deleted && $order->onec_posted);
        $shortages = [];
        if ($order->status !== 'new') {
            $display = app(OrderItemAvailabilityDisplay::class);
            foreach ($order->items as $item) {
                $message = OrderProcurement::waitsForOwnStock($item)
                    ? 'Подтвердите резерв на нашем складе или выберите поставщика для закупки.'
                    : ($canReviewOwnStock ? $display->ownStockShortage($item) : null);
                if ($message) {
                    $shortages[] = ['item' => $item, 'message' => $message];
                }
            }
        }

        $next = $shortages[0] ?? ['item' => $unassigned->first(), 'message' => null];

        return $next['item'] ? $next + ['count' => count($shortages) + $unassigned->count()] : null;
    }

    /** @return array{item: OrderItem, count: int, waiting: bool}|null */
    public function catalogIssue(Order $order): ?array
    {
        if (! OrderResource::canEdit($order)
            || ! in_array($order->status, ['new', 'checking', 'confirmed', 'processing'], true)
            || $order->items->isEmpty()
            || ! $order->items->every(fn (OrderItem $item): bool => $item->isOrderedFromSupplier()
                || ($item->fulfillment_confirmed_at && in_array($item->fulfillment_route, ['own_stock', 'supplier_purchase', 'direct_supplier'], true)
                    && in_array($item->fulfillment_availability_status, ['available', 'reserved'], true)))
            || (FinshopApplication::supports($order) && $order->payment_status === 'pending'
                && in_array($order->status, ['checking', 'confirmed', 'processing'], true)
                && app(FinshopPortal::class)->enabled())) {
            return null;
        }

        $creator = app(OneCItemCreator::class);
        if (! $creator->source()) {
            return null;
        }
        $missing = $order->items->filter(fn (OrderItem $item): bool => $item->product && ! $creator->linked($item->product));

        if ($missing->isEmpty()) {
            return null;
        }
        $item = $missing->first();
        $tasks = app(OneCAgentTasks::class);
        $waiting = $tasks->activeFor($item->product, ODataReadTaskHandler::TYPE)
            || $tasks->activeFor($item->product, ItemTaskHandler::TYPE);

        return ['item' => $item, 'count' => $missing->count(), 'waiting' => (bool) $waiting];
    }

    public function pendingSupplierReply(Order $order): ?SupplierOrderRequest
    {
        if (! OrderResource::canEdit($order) || ! in_array($order->status, ['confirmed', 'processing'], true)) {
            return null;
        }

        return $order->supplierOrderRequests->first(fn (SupplierOrderRequest $request): bool => $request->awaitsReply());
    }

    /** @return list<array{label: string, action: string, url?: string, link?: string}> */
    public function queueWaitReasons(Order $order, bool $includeLabel = true): array
    {
        $reasons = OrderCarrierAttention::reasons($order);
        $task = $order->latestOnecOrderTask;
        if ($task?->status === OneCAgentTask::FAILED
            && ($task->type !== OrderTaskHandler::TYPE || blank($order->onec_order_guid) || $order->onec_deleted)) {
            $reasons[] = ['label' => 'Ошибка 1С', 'action' => 'Посмотреть ошибку и устранить причину сбоя'] + (OneCAgentTaskResource::canViewAny() && OneCAgentTaskResource::canView($task) ? [
                'url' => OneCAgentTaskResource::getUrl('view', ['record' => $task]),
                'link' => 'Задача №'.$task->id,
            ] : []);
        }

        if ($request = $this->pendingSupplierReply($order)) {
            $reasons[] = [
                'label' => 'Ждём ответ поставщика · '.$request->supplier_name.' · '.$request->number,
                'action' => 'Уточнить ответ у поставщика и зафиксировать его в заказе',
                'url' => OrderResource::getUrl('view', ['record' => $order]),
                'link' => 'Открыть заказ',
            ];
        }

        if ($includeLabel && $order->delivery_type === 'evropochta' && preg_match('/^BY\d{12}$/D', (string) $order->evropochta_tracking_number)) {
            $status = app(Evropochta::class)->labelStatus($order->evropochta_tracking_number, 'thermal');
            if ($status !== Evropochta::LABEL_READY) {
                $reasons[] = [
                    'label' => match ($status) {
                        Evropochta::LABEL_PENDING => 'Этикетка Европочты ещё готовится',
                        Evropochta::LABEL_UNAVAILABLE => 'Этикетка Европочты временно недоступна',
                        default => 'Готовность этикетки Европочты не проверена',
                    },
                    'action' => $status === Evropochta::LABEL_PENDING
                        ? 'Дождаться этикетки и распечатать её'
                        : 'Проверить готовность этикетки в заказе',
                    'url' => OrderResource::getUrl('view', ['record' => $order]),
                    'link' => 'Открыть заказ',
                ];
            }
        }

        return $reasons;
    }

    /** @return list<array{label: string, action: string, url?: string, link?: string, items?: list<array<string, mixed>>}> */
    public function queueAttentionReasons(Order $order): array
    {
        $reasons = $this->queueWaitReasons($order, includeLabel: false);
        $orderUrl = OrderResource::getUrl('view', ['record' => $order]);
        $summary = $order->managementSummary();
        $problems = $summary['problems'];
        if ($order->status === 'shipped') {
            $problems = $problems->whereNotIn('code', ['no_stock', 'availability_unknown']);
        }
        $itemDetails = [];
        $mixedItems = $order->items->whereNotNull('supply_captured_at')->whereNotNull('supply_supplier_id');
        if ($mixedItems->pluck('supply_supplier_id')->unique()->count() > 1) {
            $problems = $problems->concat([['code' => 'mixed_suppliers', 'label' => 'Несколько поставщиков']]);
        }
        if (config('onec.order_queue_enabled', false) && $order->integrationIssues->isNotEmpty()
            && ! $problems->contains('code', 'sync_problem')) {
            $problems = $problems->concat([['code' => 'sync_problem', 'label' => 'Проблема обмена с 1С']]);
        }

        foreach ($problems as $problem) {
            $action = match ($problem['code']) {
                'missing_supplier' => 'Назначить поставщика по позиции',
                'missing_price' => 'Уточнить входную цену по позиции',
                'no_stock', 'availability_unknown' => 'Подтвердить остаток или выбрать другой источник',
                'mixed_suppliers' => 'Сверить позиции и сроки у каждого поставщика',
                'unassigned' => 'Назначить ответственного менеджера',
                'sync_problem' => 'Проверить обмен с 1С в заказе',
                'supplier_request_rejected' => 'Уточнить отказ и подобрать другой источник',
                'payment_failed' => 'Проверить платёж и способ оплаты',
            };
            $itemIds = match ($problem['code']) {
                'mixed_suppliers' => $mixedItems->modelKeys(),
                'supplier_request_rejected' => $order->supplierOrderRequests->where('status', 'rejected')
                    ->loadMissing('items:id,supplier_order_request_id,order_item_id')->pluck('items')->flatten(1)->pluck('order_item_id')->all(),
                default => $summary['problem_item_ids'][$problem['code']] ?? [],
            };
            $items = $order->items->whereIn('id', $itemIds)
                ->map(function (OrderItem $item) use (&$itemDetails, $orderUrl): array {
                    return $itemDetails[$item->id] ??= $this->attentionItemDetails($item, $orderUrl);
                })->values()->all();
            $reasons[] = ['label' => $problem['label'], 'action' => $action, 'items' => $items];
        }

        return $reasons ?: [[
            'label' => 'Заказ требует проверки',
            'action' => 'Сверить позиции и историю заказа',
            'url' => $orderUrl,
            'link' => 'Открыть заказ',
        ]];
    }

    private function attentionItemDetails(OrderItem $item, string $orderUrl): array
    {
        $supply = $item->supplyContext();
        $checked = $item->currentAvailabilityForDisplay();
        $supplyStock = $this->attentionStockDetails($supply);
        $checkedStock = $checked === [] ? null : $this->attentionStockDetails($checked);
        $stock = $checkedStock ? ['Последняя проверка' => $checkedStock] : [];
        if ($checkedStock === null || ($supply['is_snapshot'] && $supplyStock !== $checkedStock)) {
            $stock[$supply['is_snapshot'] ? 'При заказе' : 'По данным источника'] = $supplyStock;
        }

        return [
            'label' => $item->product_name.($item->product_sku ? ' · '.$item->product_sku : ''),
            'url' => $orderUrl.'#'.$item->adminAnchor(),
            'stock' => $stock,
            'balance' => ($checkedStock ?? $supplyStock)['short'],
        ];
    }

    /** @return array{quantity: string, source: string, short: string} */
    private function attentionStockDetails(array $data): array
    {
        $quantity = $data['stock_quantity'] ?? null;
        if ($quantity === null) {
            $balance = $data['stock_label'] ?? 'Остаток неизвестен';
            $short = 'Уточнить';
        } else {
            $balance = rtrim(rtrim(number_format((float) $quantity, 3, ',', ' '), '0'), ',').' шт.';
            $short = $balance;
            if ($quantity > 0 && ($data['is_available'] ?? null) !== true) {
                $balance .= ' · наличие не подтверждено';
                $short = 'Уточнить';
            }
        }

        return [
            'quantity' => $balance,
            'source' => $data['stock_source_label'] ?? $data['source_label'] ?? $data['supplier_name'] ?? 'Источник не указан',
            'short' => $short,
        ];
    }

    /** @return array{label: string, url: string, count: int}|null */
    public function queueShortcut(Order $order): ?array
    {
        if ($issue = $this->fulfillmentIssue($order)) {
            return [
                'label' => $issue['message'] ? 'Проверить исполнение' : 'Назначить поставщика',
                'url' => OrderResource::getUrl('view', ['record' => $order, 'next-step' => 'fulfillment']),
                'count' => $issue['count'],
            ];
        }

        if ($order->status === 'processing' && ($this->actionCandidates($order)[0] ?? null) === 'prepareOrderDelivery') {
            return [
                'label' => 'Подготовить '.app(OrderDeliveryPreparation::class)->handoverLabel($order),
                'url' => OrderResource::getUrl('view', ['record' => $order, 'next-step' => 'delivery']),
                'count' => 0,
            ];
        }

        return null;
    }
}
