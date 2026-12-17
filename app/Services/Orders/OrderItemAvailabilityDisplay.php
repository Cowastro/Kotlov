<?php

namespace App\Services\Orders;

use App\Models\OrderItem;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderExport;
use App\Services\Suppliers\SupplierPriceFileStatus;
use Illuminate\Support\Carbon;

/** Present current stock separately from order history and the manager's fulfillment decision. */
class OrderItemAvailabilityDisplay
{
    private function current(OrderItem $item): array
    {
        return $item->currentAvailabilityForDisplay() ?: app(OrderItemSupplyContextResolver::class)->resolveCurrent($item);
    }

    public function ordered(OrderItem $item): bool
    {
        return $item->fulfillment_confirmed_at !== null
            && $item->fulfillment_supplier_id
            && in_array($item->fulfillment_route, OneCSupplierOrderExport::ROUTES, true)
            && $item->fulfillment_availability_status === 'ordered';
    }

    public function label(OrderItem $item): string
    {
        if ($this->ordered($item)) {
            return OrderItem::FULFILLMENT_AVAILABILITY_STATUSES['ordered'];
        }

        $current = $this->current($item);
        if (($current['stock_source'] ?? null) === 'onec' && ($current['stock_quantity'] ?? null) !== null) {
            $quantity = rtrim(rtrim(number_format((float) $current['stock_quantity'], 3, '.', ' '), '0'), '.');

            return 'Свободно: '.$quantity.' шт. · 1С, склад Основной';
        }

        return $current['stock_label'] ?? 'Актуальное наличие неизвестно';
    }

    public function details(OrderItem $item): string
    {
        if ($this->ordered($item)) {
            return collect([
                $item->fulfillment_expected_date ? 'Ожидаем '.$item->fulfillment_expected_date->format('d.m.Y') : 'Ожидаем поступление',
                $item->fulfillment_confirmed_at->timezone('Europe/Minsk')->format('d.m.Y H:i'),
            ])->implode(' · ');
        }

        $current = $this->current($item);
        $at = $current['source_updated_at'] ?? $current['stock_updated_at'] ?? null;
        $decision = $item->fulfillment_confirmed_at
            ? 'Исполнение: '.($item->fulfillmentAvailabilityLabel() ?: 'подтверждено').' · '
                .($item->fulfillmentConfirmedBy?->name ?: 'система').' · '.$item->fulfillment_confirmed_at->timezone('Europe/Minsk')->format('d.m.Y H:i')
            : 'Исполнение менеджером ещё не подтверждено';

        return collect([
            $at ? 'Данные склада: '.Carbon::parse($at)->timezone('Europe/Minsk')->format('d.m.Y H:i') : null,
            ! empty($current['newer_than_check']) ? 'новее последней проверки наличия' : null,
            ! empty($current['newer_unconfirmed_row']) ? 'у поставщика есть данные от '.Carbon::parse($current['newer_source_updated_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i').', но не по проверенной строке или каналу · проверьте наличие заново' : null,
            ($current['stock_source'] ?? null) === 'onec' ? null : app(SupplierPriceFileStatus::class)->orderNote(isset($current['supplier_id']) ? (int) $current['supplier_id'] : null, $at),
            $decision,
        ])->filter()->implode(' · ');
    }

    public function moscowStockNote(OrderItem $item): ?string
    {
        $stock = $item->product?->ecokaminMoscowStock;

        if ($stock?->available_quantity === null) {
            return null;
        }

        $date = ($stock->as_of_date ?? $stock->last_synced_at)?->format('d.m.Y');
        $quantity = $stock->formattedAvailableQuantity();
        $datedQuantity = $quantity.($date ? ' на '.$date : '');

        return $stock->isFresh()
            ? 'ЭкоКамин, Москва — '.$datedQuantity
            : 'ЭкоКамин, Москва — наличие уточняется (последний остаток: '.$datedQuantity.')';
    }

    public function ownStockLabel(OrderItem $item): string
    {
        $current = $this->current($item);
        if (($current['stock_source'] ?? null) !== 'onec' || ($current['stock_quantity'] ?? null) === null) {
            return 'Актуальный остаток уточняется';
        }

        $free = rtrim(rtrim(number_format((float) $current['stock_quantity'], 3, '.', ' '), '0'), '.');

        return 'Свободно: '.$free.' шт.';
    }

    public function moscowSupplierSuggestion(OrderItem $item): ?int
    {
        $stock = $item->product?->ecokaminMoscowStock;
        if (! $stock?->hasFreshPositiveStock() || (float) $stock->available_quantity < (float) $item->quantity
            || ! $stock->supplier?->is_active) {
            return null;
        }

        $current = $this->current($item);

        if (($current['stock_source'] ?? null) !== 'onec' || ! isset($current['stock_quantity'])
            || (float) $current['stock_quantity'] !== 0.0) {
            return null;
        }

        return (int) $stock->supplier_id;
    }

    public function ownStockShortage(OrderItem $item): ?string
    {
        if ($item->fulfillment_route !== 'own_stock' || ! $item->fulfillment_confirmed_at
            || $item->fulfillment_availability_status !== 'available') {
            return null;
        }

        $current = $this->current($item);
        $quantity = $current['stock_quantity'] ?? null;
        if (($current['stock_source'] ?? null) !== 'onec' || $quantity === null
            || (float) $quantity >= (float) $item->quantity) {
            return null;
        }

        $free = rtrim(rtrim(number_format((float) $quantity, 3, '.', ' '), '0'), '.');

        return 'На нашем складе свободно '.$free.' шт. из '.$item->quantity.' шт. по заказу. Проверьте резерв и источник исполнения.';
    }

    public function color(OrderItem $item): string
    {
        if ($this->ordered($item)) {
            return 'info';
        }

        $current = $this->current($item);
        if (($current['is_available'] ?? null) === true) {
            return isset($current['stock_quantity']) && (float) $current['stock_quantity'] < (float) $item->quantity ? 'warning' : 'success';
        }

        return ($current['is_available'] ?? null) === false ? 'danger' : 'warning';
    }

    public function history(OrderItem $item): ?string
    {
        if ($this->ordered($item)) {
            $stock = $this->current($item);

            return isset($stock['stock_quantity']) ? 'По данным склада: '.$stock['stock_quantity'].' шт.' : null;
        }

        return $item->supply_captured_at ? 'При оформлении заказа: '.$item->supplyContext()['stock_label'] : null;
    }
}
