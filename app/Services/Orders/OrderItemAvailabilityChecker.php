<?php

namespace App\Services\Orders;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonInterface;

class OrderItemAvailabilityChecker
{
    public function __construct(private readonly OrderItemSupplyContextResolver $resolver) {}

    /** @return array<string, mixed> */
    public function check(OrderItem $item, ?User $user = null): array
    {
        $item->load([
            'integrationProduct.source.supplier',
            'product.purchasePriceSources.supplier',
            'product.integrationProducts.source.supplier.latestChannelTransition',
            'product.supplierProducts.supplier.latestChannelTransition',
        ]);

        $context = $this->resolver->resolveCurrent($item);

        if ($item->product?->manual_stock_management && ($context['stock_source'] ?? null) !== 'onec') {
            $available = $item->product->effectiveAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK;
            $context['is_available'] = $available;
            $context['stock_quantity'] = $available ? (float) $item->product->stock_qty : 0.0;
            $context['stock_label'] = $available
                ? $this->formatQuantity((float) $item->product->stock_qty)
                : 'Сейчас нет в наличии';
            $context['stock_updated_at'] = $item->product->updated_at;
            $context['source_label'] = 'Ручное наличие карточки';

            if (! $context['supplier_id']) {
                $supplier = Supplier::query()
                    ->where('code', 'sanbusinessgroup')
                    ->orWhere('name', 'like', '%СанБизнесГруп%')
                    ->first();
                $context['status'] = 'own_stock';
                $context['route_label'] = 'Наш склад';
                $context['supplier_id'] = $supplier?->id;
                $context['supplier_name'] = $supplier?->name ?? 'ООО «СанБизнесГруп»';
                $context['supplier_contact'] = $supplier?->contactSummary();
            }
        }

        $check = [
            'status' => $context['status'],
            'supplier_id' => $context['supplier_id'],
            'supplier_name' => $context['supplier_name'],
            'supplier_contact' => $context['supplier_contact'],
            'source_label' => $context['source_label'],
            'stock_source' => $context['stock_source'] ?? null,
            // Which row and channel were checked: newer data of another row must not replace this result.
            'channel' => $context['channel'] ?? null,
            'supplier_product_id' => $context['supplier_product_id'] ?? null,
            'integration_product_id' => $context['integration_product_id'] ?? null,
            'supplier_article' => $context['supplier_article'] ?? null,
            'stock_source_label' => $context['stock_source_label'] ?? null,
            'stock_quantity' => $context['stock_quantity'],
            'stock_label' => $context['stock_label'],
            'is_available' => $context['is_available'],
            'source_updated_at' => $this->dateString($context['stock_updated_at'] ?? null),
        ];

        $item->forceFill([
            'current_availability' => $check,
            'current_availability_checked_at' => now(),
            'current_availability_checked_by' => $user?->id,
        ])->saveQuietly();

        return $check;
    }

    private function dateString(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }

    private function formatQuantity(float $quantity): string
    {
        $formatted = abs($quantity - round($quantity)) < 0.0005
            ? number_format($quantity, 0, '.', ' ')
            : rtrim(rtrim(number_format($quantity, 3, '.', ' '), '0'), '.');

        return $formatted.' шт.';
    }
}
