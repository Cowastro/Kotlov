<?php

namespace App\Services\Orders;

use App\Models\IntegrationSource;
use App\Models\OneCSupplierOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderExport;
use App\Services\Integrations\OneCBridge\OneCReferences;

final class OrderProcurement
{
    public function __construct(private readonly OneCSupplierOrderExport $supplierOrders) {}

    public static function waitsForOwnStock(OrderItem $item): bool
    {
        if ($item->fulfillment_route !== 'own_stock' || ! in_array($item->fulfillment_availability_status,
            ['partial', 'awaiting_supply', 'clarifying', 'unavailable'], true)) {
            return false;
        }

        return collect(app(OrderItemFulfillmentPicker::class)->offers($item))
            ->contains(fn (array $offer): bool => ! $offer['own'] && $offer['quantity'] >= $item->quantity);
    }

    public function blocker(Order $order, bool $fromOneC = false): ?string
    {
        if ($order->is_internal || ! $order->usesGuidedFulfillment()
            || ! in_array($order->status, $fromOneC ? ['new', 'checking', 'confirmed', 'processing'] : ['confirmed', 'processing'], true)) {
            return null;
        }

        $items = $order->items;
        if ($item = $items->first(self::waitsForOwnStock(...))) {
            return '«'.$item->product_name.'»: подтвердите резерв на нашем складе или выберите поставщика для закупки.';
        }
        $purchased = $items->whereIn('fulfillment_route', OneCSupplierOrderExport::ROUTES);
        if ($purchased->isEmpty() || ! IntegrationSource::query()->where('code', 'onec')->where('is_active', true)->exists()) {
            return null;
        }
        if ($item = $purchased->first(fn (OrderItem $item): bool => ! $item->fulfillment_supplier_id
            || ! $item->fulfillmentSupplier || $item->fulfillmentSupplier->code === 'sanbusinessgroup')) {
            return '«'.$item->product_name.'»: выберите поставщика для закупки.';
        }

        foreach ($this->supplierOrders->groups($order) as $group) {
            $supplier = $group['supplier']->name;
            $document = $group['record'];
            if ($document?->status === OneCSupplierOrder::QUEUED) {
                return $supplier.' — ждём создания заказа поставщику в 1С.';
            }
            if (! $document?->onec_order_guid || $document->onec_deleted || $document->status !== OneCSupplierOrder::CREATED) {
                return $supplier.' — создайте заказ поставщику в 1С.';
            }
            if (! $document->onec_posted) {
                return $supplier.' — проведите заказ поставщику '.$document->onec_order_number.' в 1С.';
            }
            if ($document->onec_verified_goods === null) {
                return $supplier.' — ждём проверки состава документа '.$document->onec_order_number.' в 1С.';
            }
            if (! $this->coversCurrentLines($document, $group['lines'])) {
                return $supplier.' — сверьте позиции и количество в заказе поставщику '.$document->onec_order_number.' в 1С.';
            }
        }

        return null;
    }

    private function coversCurrentLines(OneCSupplierOrder $document, array $lines): bool
    {
        $quantities = collect($document->onec_verified_goods);

        foreach ($lines as $line) {
            if (! $line['key']) {
                return false;
            }
            $key = $line['key'].'|'.($line['characteristic'] ?: OneCReferences::ZERO);
            $remaining = $quantities->get($key, 0) - $line['qty'];
            if ($remaining < -0.0001) {
                return false;
            }
            $quantities->put($key, $remaining);
        }

        return $lines !== [];
    }
}
