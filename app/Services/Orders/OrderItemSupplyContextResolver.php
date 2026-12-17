<?php

namespace App\Services\Orders;

use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductPurchasePriceSource;
use App\Models\SupplierProduct;
use App\Services\Integrations\OneCBridge\OneCStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OrderItemSupplyContextResolver
{
    /**
     * Resolve a current operational recommendation without changing the order.
     * Historical orders do not contain a supplier snapshot yet, so every value
     * returned here is explicitly a current recommendation.
     *
     * @return array<string, mixed>
     */
    public function resolve(OrderItem $item): array
    {
        if ($item->supply_captured_at) {
            return $this->fromSnapshot($item);
        }

        return $this->resolveCurrent($item);
    }

    /**
     * Resolve availability from the latest imported database state while keeping
     * the supplier/source that was captured with the order whenever possible.
     *
     * @return array<string, mixed>
     */
    public function resolveCurrent(OrderItem $item): array
    {
        return $this->withOneCStock($item, $this->resolveCurrentSource($item));
    }

    private function resolveCurrentSource(OrderItem $item): array
    {

        $item->loadMissing([
            'integrationProduct.source.supplier',
            'supplierProduct.supplier',
            'product.purchasePriceSources.supplier',
            'product.integrationProducts.source.supplier.latestChannelTransition',
            'product.supplierProducts.supplier.latestChannelTransition',
        ]);

        if ($item->supply_captured_at && $item->supply_channel === 'integration') {
            $offer = collect($item->product?->integrationProducts)
                ->first(fn (IntegrationProduct $offer): bool => (int) $offer->integration_source_id === (int) $item->supply_integration_source_id);

            if ($offer) {
                return $this->fromIntegrationProduct($item, $offer, true);
            }

            return $this->missingCapturedSourceContext($item);
        }

        if ($item->supply_captured_at && $item->supply_channel === 'legacy') {
            $offer = collect($item->product?->supplierProducts)
                ->first(fn (SupplierProduct $offer): bool => (int) $offer->supplier_id === (int) $item->supply_supplier_id);

            if ($offer) {
                return $this->fromSupplierProduct($item, $offer, 1);
            }

            return $this->missingCapturedSourceContext($item);
        }

        if ($item->integrationProduct) {
            return $this->fromIntegrationProduct($item, $item->integrationProduct, true);
        }

        if ($item->supplierProduct) {
            return $this->fromSupplierProduct($item, $item->supplierProduct, 1);
        }

        $confirmedSources = $this->confirmedPurchasePriceSources($item);
        $integrationOffers = $this->integrationOffers($item);
        $legacyOffers = $this->legacyOffers($item);
        $candidateCount = $confirmedSources->count() + $integrationOffers->count() + $legacyOffers->count();

        $confirmedSource = $confirmedSources->first();
        if ($confirmedSource) {
            return $this->fromConfirmedPurchasePriceSource($item, $confirmedSource, $candidateCount);
        }

        $recommendedIntegration = $integrationOffers->first();
        if ($recommendedIntegration) {
            return $this->fromIntegrationProduct($item, $recommendedIntegration, false, $candidateCount);
        }

        $recommendedLegacy = $legacyOffers->first();
        if ($recommendedLegacy) {
            return $this->fromSupplierProduct($item, $recommendedLegacy, $candidateCount);
        }

        if ((float) ($item->product?->manual_purchase_price_byn ?? 0) > 0) {
            return $this->pricedContext($item, (float) $item->product->manual_purchase_price_byn, [
                'status' => 'manual',
                'route_label' => 'Ручной режим — поставщик не указан',
                'supplier_id' => null,
                'supplier_name' => null,
                'supplier_contact' => null,
                'source_label' => 'Цена введена вручную',
                'integration_source_id' => null,
                'channel' => 'manual',
                'wholesale_price_label' => 'Закупочная цена введена вручную',
                'price_tax_mode' => 'unknown',
                'vat_rate' => null,
                'stock_quantity' => null,
                'stock_label' => 'Наличие уточняется вручную',
                'is_available' => null,
                'candidate_count' => 0,
                'is_explicit' => true,
                'is_current_recommendation' => true,
                'is_snapshot' => false,
            ]);
        }

        return [
            'status' => 'unresolved',
            'route_label' => 'Поставщик не определён',
            'supplier_id' => null,
            'supplier_name' => null,
            'supplier_contact' => null,
            'source_label' => null,
            'integration_source_id' => null,
            'channel' => 'unresolved',
            'wholesale_price' => null,
            'wholesale_price_label' => 'Нет закупочной цены',
            'price_tax_mode' => null,
            'vat_rate' => null,
            'stock_quantity' => null,
            'margin_unit' => null,
            'margin_total' => null,
            'margin_percent' => null,
            'stock_label' => 'Наличие неизвестно',
            'is_available' => null,
            'has_purchase_price' => false,
            'quantity' => (int) $item->quantity,
            'sale_total' => round((float) $item->price * (int) $item->quantity, 2),
            'candidate_count' => 0,
            'is_explicit' => false,
            'is_current_recommendation' => true,
            'is_snapshot' => false,
        ];
    }

    /**
     * @return array{
     *     supplier_names: Collection<int, string>, unresolved_count: int,
     *     missing_price_count: int, unavailable_count: int,
     *     negative_margin_count: int, low_margin_count: int,
     *     minimum_margin_percent: float, sale_total: float, purchase_total: float,
     *     priced_sale_total: float, margin_total: float, margin_percent: float|null,
     *     items_count: int, priced_items_count: int, unknown_availability_count: int,
     *     problem_item_ids: array<string, list<int>>
     * }
     */
    public function summarize(Order $order): array
    {
        $order->loadMissing([
            'items.integrationProduct.source.supplier.latestChannelTransition',
            'items.supplierProduct.supplier.latestChannelTransition',
            'items.product.purchasePriceSources.supplier',
            'items.product.integrationProducts.source.supplier.latestChannelTransition',
            'items.product.supplierProducts.supplier.latestChannelTransition',
        ]);

        $contexts = $order->items->map(fn (OrderItem $item): array => $this->managementContext($item));

        $pricedContexts = $contexts->where('has_purchase_price', true);
        $saleTotal = round((float) $order->items->sum(
            fn (OrderItem $item): float => (float) ($item->total ?? ((float) $item->price * (int) $item->quantity)),
        ), 2);
        $purchaseTotal = round((float) $pricedContexts->sum(
            fn (array $context): float => (float) $context['wholesale_price'] * (int) $context['quantity'],
        ), 2);
        $pricedSaleTotal = round((float) $pricedContexts->sum('sale_total'), 2);
        $marginTotal = round((float) $pricedContexts->sum('margin_total'), 2);
        $minimumMarginPercent = (float) config('shop.order_management.minimum_margin_percent', 10);
        // A confirmed external purchase supersedes the captured catalogue stock.
        // Own-stock shortages still need a physical reservation and remain visible.
        $availabilityContexts = $contexts->reject(fn (array $context, int $key): bool =>
            $order->items[$key]->isOrderedFromSupplier()
        )->map(function (array $context, int $key) use ($order): array {
            $item = $order->items[$key];
            if ($item->fulfillment_confirmed_at
                && in_array($item->fulfillment_route, ['supplier_purchase', 'direct_supplier'], true)
                && in_array($item->fulfillment_availability_status, ['available', 'reserved'], true)) {
                $context['is_available'] = true;
            }

            return $context;
        });
        $problemContexts = [
            'missing_supplier' => $contexts->where('status', 'unresolved'),
            'missing_price' => $contexts->where('has_purchase_price', false),
            'no_stock' => $availabilityContexts->whereStrict('is_available', false),
            'availability_unknown' => $availabilityContexts->whereStrict('is_available', null),
            'negative_margin' => $pricedContexts->filter(fn (array $context): bool => (float) $context['margin_total'] < 0),
            'low_margin' => $pricedContexts->filter(
                fn (array $context): bool => (float) $context['margin_total'] >= 0
                    && $context['margin_percent'] !== null
                    && (float) $context['margin_percent'] < $minimumMarginPercent,
            ),
        ];

        return [
            'supplier_names' => $contexts->pluck('supplier_name')->filter()->unique()->values(),
            'unresolved_count' => $problemContexts['missing_supplier']->count(),
            'missing_price_count' => $problemContexts['missing_price']->count(),
            'unavailable_count' => $problemContexts['no_stock']->count(),
            'unknown_availability_count' => $problemContexts['availability_unknown']->count(),
            'negative_margin_count' => $problemContexts['negative_margin']->count(),
            'low_margin_count' => $problemContexts['low_margin']->count(),
            'problem_item_ids' => array_map(fn (Collection $matching): array => $matching->keys()
                ->map(fn ($key) => $order->items[$key]->getKey())->filter()->values()->all(), $problemContexts),
            'minimum_margin_percent' => $minimumMarginPercent,
            'sale_total' => $saleTotal,
            'purchase_total' => $purchaseTotal,
            'priced_sale_total' => $pricedSaleTotal,
            'margin_total' => $marginTotal,
            'margin_percent' => $pricedSaleTotal > 0
                ? round($marginTotal / $pricedSaleTotal * 100, 1)
                : null,
            'items_count' => $contexts->count(),
            'priced_items_count' => $pricedContexts->count(),
        ];
    }

    /** Use the accounting cost for confirmed own-stock execution without rewriting its historical snapshot. */
    private function managementContext(OrderItem $item): array
    {
        $context = $this->resolve($item);
        if ($item->fulfillment_route !== 'own_stock' || ! $item->fulfillment_confirmed_at) {
            return $context;
        }
        $links = collect($item->product?->integrationProducts)->filter(fn (IntegrationProduct $link): bool =>
            $link->source?->code === 'onec' && $link->source->is_active && $link->match_status === 'matched');
        if ($links->count() !== 1 || str_contains($links->first()->external_id, '#')) {
            return $context;
        }
        $accounting = OneCItem::fromExchangeKey($links->first()->external_id);
        if (! $accounting || $accounting->deletion_mark || $accounting->is_folder || ! ($accounting->cost_gross > 0)) {
            return $context;
        }
        foreach (['wholesale_price', 'has_purchase_price', 'margin_unit', 'margin_total', 'margin_percent'] as $key) {
            unset($context[$key]);
        }
        $context['wholesale_price_label'] = 'Себестоимость 1С с НДС';

        return $this->pricedContext($item, $accounting->cost_gross, $context);
    }

    /** @return Collection<int, ProductPurchasePriceSource> */
    private function confirmedPurchasePriceSources(OrderItem $item): Collection
    {
        return collect($item->product?->purchasePriceSources)
            ->filter(fn (ProductPurchasePriceSource $source): bool => $source->isUsable())
            ->sortByDesc(fn (ProductPurchasePriceSource $source): int => $source->confirmed_at?->getTimestamp() ?? 0)
            ->values();
    }

    /** @return Collection<int, IntegrationProduct> */
    private function integrationOffers(OrderItem $item): Collection
    {
        return collect($item->product?->integrationProducts)
            ->filter(fn (IntegrationProduct $offer): bool => $offer->match_status === 'matched'
                && $offer->source?->is_active === true)
            ->sortBy([
                fn (IntegrationProduct $offer): int => (float) $offer->stock_quantity > 0 ? 0 : 1,
                fn (IntegrationProduct $offer): int => $offer->normalizedPriceByn() !== null ? 0 : 1,
                fn (IntegrationProduct $offer): int => $offer->source?->code === 'onec' ? 0 : 1,
                fn (IntegrationProduct $offer): float => $this->integrationWholesalePrice($offer),
            ])
            ->values();
    }

    /** @return Collection<int, SupplierProduct> */
    private function legacyOffers(OrderItem $item): Collection
    {
        return collect($item->product?->supplierProducts)
            ->filter(fn (SupplierProduct $offer): bool => $offer->supplier?->is_active === true
                && $offer->supplier->usesLegacyChannel())
            ->sortBy([
                fn (SupplierProduct $offer): int => $this->legacyOfferAvailable($offer) ? 0 : 1,
                fn (SupplierProduct $offer): int => (float) $offer->price_byn > 0 ? 0 : 1,
                fn (SupplierProduct $offer): float => (float) $offer->price_byn,
            ])
            ->values();
    }

    /** @return array<string, mixed> */
    private function fromIntegrationProduct(
        OrderItem $item,
        IntegrationProduct $offer,
        bool $explicit,
        int $candidateCount = 1,
    ): array {
        $source = $offer->source;
        $supplier = $source?->supplier;
        $wholesalePrice = $this->integrationWholesalePrice($offer);
        $isOwnStock = $source?->code === 'onec' || $supplier?->code === 'sanbusinessgroup';
        $stockFresh = $offer->hasFreshStock();

        return $this->pricedContext($item, $wholesalePrice, [
            'status' => $isOwnStock ? 'own_stock' : 'supplier_purchase',
            'route_label' => $isOwnStock ? 'Наш склад / 1С' : 'Закупка у поставщика',
            'supplier_id' => $supplier?->id,
            'supplier_name' => $supplier?->name ?? $source?->partnerName(),
            'supplier_contact' => $supplier?->contactSummary(),
            'source_label' => $source?->name,
            'integration_source_id' => $source?->id,
            'channel' => 'integration',
            'integration_product_id' => $offer->id,
            'wholesale_price_label' => 'Оптовая цена с НДС',
            'price_tax_mode' => $offer->effectivePriceTaxMode(),
            'vat_rate' => $offer->effectiveVatRate(),
            'stock_quantity' => $stockFresh ? (float) $offer->stock_quantity : null,
            'stock_updated_at' => $offer->stock_confirmed_at
                ?? $offer->last_offer_seen_at
                ?? $offer->last_seen_at
                ?? $offer->updated_at,
            'stock_label' => ! $stockFresh ? 'Остаток устарел · уточнить' : ((float) $offer->stock_quantity > 0
                ? $offer->formattedStockQuantity()
                : 'Сейчас нет в наличии'),
            'is_available' => $stockFresh ? (float) $offer->stock_quantity > 0 : null,
            'candidate_count' => $candidateCount,
            'is_explicit' => $explicit,
            'is_current_recommendation' => ! $explicit,
            'is_snapshot' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function fromSupplierProduct(OrderItem $item, SupplierProduct $offer, int $candidateCount): array
    {
        $missing = $offer->isMissingFromFeed();
        // The integer column rounds a fractional «Свободно»; the file sync keeps the exact value and unit in stock_text.
        $exact = $missing ? null : $offer->exactFileStock();
        $stock = $missing ? null : ($exact['quantity'] ?? ($offer->stock_quantity !== null ? (float) $offer->stock_quantity : null));
        $unit = $exact['unit'] ?? 'шт.';
        // A row that left the supplier's file is not an explicit 0: unknown, to be clarified.
        $available = $missing ? null : $this->legacyAvailability($offer, $stock);
        $quantity = $stock !== null ? $this->stockQuantity($stock).' '.$unit : null;
        $label = $missing ? 'Нет строки в последнем файле поставщика · уточнить' : match ($available) {
            true => $quantity ?? 'Есть в наличии по данным поставщика',
            false => 'Сейчас нет в наличии',
            default => $quantity !== null
                ? 'По загрузке: '.$quantity.' · наличие требует уточнения'
                : 'Наличие у поставщика требует уточнения',
        };

        return $this->pricedContext($item, (float) $offer->price_byn, [
            'status' => 'supplier_purchase',
            'route_label' => 'Закупка у поставщика',
            'supplier_id' => $offer->supplier?->id,
            'supplier_name' => $offer->supplier?->name,
            'supplier_contact' => $offer->supplier?->contactSummary(),
            'source_label' => 'Старый канал поставщика',
            'integration_source_id' => null,
            'channel' => 'legacy',
            'supplier_product_id' => $offer->id,
            'supplier_article' => $offer->supplier_article,
            'stock_unit' => $unit,
            'wholesale_price_label' => 'Закупочная цена · НДС не указан',
            'price_tax_mode' => 'unknown',
            'vat_rate' => null,
            'stock_quantity' => $stock,
            'stock_updated_at' => $offer->last_stock_synced_at
                ?? $offer->last_synced_at
                ?? $offer->updated_at,
            'stock_label' => $label,
            'is_available' => $available,
            'candidate_count' => $candidateCount,
            'is_explicit' => false,
            'is_current_recommendation' => true,
            'is_snapshot' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function fromConfirmedPurchasePriceSource(
        OrderItem $item,
        ProductPurchasePriceSource $source,
        int $candidateCount,
    ): array {
        $taxLabel = $source->price_tax_mode === IntegrationSource::PRICE_TAX_EXCLUSIVE
            ? 'цена без НДС пересчитана с НДС '.number_format((float) $source->vat_rate, 0).'%'
            : 'цена с НДС';

        return $this->pricedContext($item, (float) $source->price_byn, [
            'status' => 'supplier_purchase',
            'route_label' => 'Закупка по подтверждённому счёту',
            'supplier_id' => $source->supplier_id,
            'supplier_name' => $source->supplierDisplayName(),
            'supplier_contact' => $source->supplier?->contactSummary(),
            'source_label' => $source->documentLabel(),
            'integration_source_id' => null,
            'channel' => 'supplier_invoice',
            'wholesale_price_label' => 'Подтверждено документом · '.$taxLabel,
            'price_tax_mode' => $source->price_tax_mode,
            'vat_rate' => (float) $source->vat_rate,
            'stock_quantity' => null,
            'stock_updated_at' => $source->confirmed_at,
            'stock_label' => 'Наличие уточняется по счёту',
            'is_available' => null,
            'candidate_count' => $candidateCount,
            'is_explicit' => true,
            'is_current_recommendation' => true,
            'is_snapshot' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function fromSnapshot(OrderItem $item): array
    {
        $taxLabel = match ($item->supply_price_tax_mode) {
            IntegrationSource::PRICE_TAX_EXCLUSIVE => 'Источник без НДС → +'.number_format((float) $item->supply_vat_rate, 0).'%',
            IntegrationSource::PRICE_TAX_INCLUSIVE => 'Источник передал цену с НДС',
            'unknown' => 'НДС источника не указан',
            default => 'Правило НДС не зафиксировано',
        };

        return $this->pricedContext($item, (float) $item->supply_purchase_price, [
            'status' => $item->supply_status ?? 'unresolved',
            'route_label' => $item->supply_route_label ?? 'Поставщик не определён',
            'supplier_id' => $item->supply_supplier_id,
            'supplier_name' => $item->supply_supplier_name,
            'supplier_contact' => $item->supply_supplier_contact,
            'source_label' => $item->supply_source_label,
            'integration_source_id' => $item->supply_integration_source_id,
            'channel' => $item->supply_channel ?? 'unresolved',
            'wholesale_price_label' => 'Зафиксировано при заказе · '.$taxLabel,
            'price_tax_mode' => $item->supply_price_tax_mode,
            'vat_rate' => $item->supply_vat_rate !== null ? (float) $item->supply_vat_rate : null,
            'stock_quantity' => $item->supply_stock_quantity !== null ? (float) $item->supply_stock_quantity : null,
            'stock_updated_at' => $item->supply_captured_at,
            'stock_label' => $this->snapshotStockLabel($item),
            'is_available' => $this->snapshotAvailability($item),
            'candidate_count' => (int) $item->supply_candidate_count,
            'is_explicit' => true,
            'is_current_recommendation' => false,
            'is_snapshot' => true,
        ]);
    }

    private function snapshotStockLabel(OrderItem $item): string
    {
        if ($this->snapshotAvailability($item) === null) {
            if ((float) $item->supply_stock_quantity > 0) {
                return 'При заказе: по загрузке '.$this->stockQuantity((float) $item->supply_stock_quantity).' шт. · наличие не подтверждено';
            }

            return 'Наличие не было известно';
        }

        if (! $item->supply_is_available) {
            return 'Не было в наличии при заказе';
        }

        if ($item->supply_stock_quantity === null) {
            return 'Было в наличии при заказе';
        }

        $quantity = (float) $item->supply_stock_quantity;
        $formatted = abs($quantity - round($quantity)) < 0.0005
            ? number_format($quantity, 0, '.', ' ')
            : rtrim(rtrim(number_format($quantity, 3, '.', ' '), '0'), '.');

        return $formatted.' шт. при заказе';
    }

    /** @return array<string, mixed> */
    private function missingCapturedSourceContext(OrderItem $item): array
    {
        return $this->pricedContext($item, (float) $item->supply_purchase_price, [
            'status' => $item->supply_status ?? 'unresolved',
            'route_label' => $item->supply_route_label ?? 'Поставщик не определён',
            'supplier_id' => $item->supply_supplier_id,
            'supplier_name' => $item->supply_supplier_name,
            'supplier_contact' => $item->supply_supplier_contact,
            'source_label' => $item->supply_source_label,
            'integration_source_id' => $item->supply_integration_source_id,
            'channel' => $item->supply_channel ?? 'unresolved',
            'wholesale_price_label' => 'Зафиксировано при заказе',
            'price_tax_mode' => $item->supply_price_tax_mode,
            'vat_rate' => $item->supply_vat_rate !== null ? (float) $item->supply_vat_rate : null,
            'stock_quantity' => null,
            'stock_updated_at' => null,
            'stock_label' => 'Позиция отсутствует в последнем обновлении',
            'is_available' => false,
            'candidate_count' => 0,
            'is_explicit' => true,
            'is_current_recommendation' => true,
            'is_snapshot' => false,
        ]);
    }

    /** @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function pricedContext(OrderItem $item, float $wholesalePrice, array $context): array
    {
        $salePrice = (float) $item->price;
        $quantity = (int) $item->quantity;
        $hasPurchasePrice = $wholesalePrice > 0;
        $marginUnit = round($salePrice - $wholesalePrice, 2);

        return $context + [
            'wholesale_price' => $hasPurchasePrice ? round($wholesalePrice, 2) : null,
            'wholesale_price_label' => $hasPurchasePrice
                ? $context['wholesale_price_label']
                : 'Нет закупочной цены',
            'has_purchase_price' => $hasPurchasePrice,
            'quantity' => $quantity,
            'sale_total' => round($salePrice * $quantity, 2),
            'margin_unit' => $hasPurchasePrice ? $marginUnit : null,
            'margin_total' => $hasPurchasePrice ? round($marginUnit * $quantity, 2) : null,
            'margin_percent' => $hasPurchasePrice && $salePrice > 0
                ? round($marginUnit / $salePrice * 100, 1)
                : null,
        ];
    }

    private function integrationWholesalePrice(IntegrationProduct $offer): float
    {
        return $offer->normalizedPriceByn() ?? 0.0;
    }

    /** A missing/faded confirmation is unknown, never evidence of zero stock. */
    private function legacyAvailability(SupplierProduct $offer, ?float $quantity = null): ?bool
    {
        $quantity ??= $offer->stock_quantity !== null ? (float) $offer->stock_quantity : null;
        if (! $offer->supplier?->is_active || ! $offer->supplier->usesLegacyChannel()) {
            return null;
        }
        if ($offer->in_stock && $offer->stock_status === SupplierProduct::STOCK_STATUS_ALWAYS_AVAILABLE) {
            return true;
        }
        $updatedAt = $offer->last_stock_synced_at ?? $offer->last_synced_at ?? $offer->updated_at;
        if (! $updatedAt || $updatedAt->lt(now()->subHours(SupplierProduct::STALE_AFTER_HOURS)) || $quantity === null) {
            return null;
        }
        if ($quantity <= 0 && $offer->in_stock) {
            return null; // Conflicting flags (e.g. a fraction rounded to 0) need clarification too.
        }

        return $quantity > 0;
    }

    private function snapshotAvailability(OrderItem $item): ?bool
    {
        // Older legacy snapshots incorrectly recorded stale positive balances as false.
        // Preserve the stored historical values; correct their read-only interpretation.
        return $item->supplyAvailabilityForDisplay();
    }

    public function currentAvailabilityForDisplay(OrderItem $item): array
    {
        $check = $this->withNewerSupplierStock($item, $item->current_availability ?? []);
        if ($item->supply_channel === 'legacy' && ($check['is_available'] ?? null) === false && (float) ($check['stock_quantity'] ?? 0) > 0) {
            $check['is_available'] = null;
            $check['stock_label'] = 'По загрузке: '.$this->stockQuantity((float) $check['stock_quantity']).' шт. · наличие требует уточнения';
        }

        return $this->withOneCStock($item, $check);
    }

    /**
     * A saved «Проверить наличие» result is a point-in-time check. When the same supplier's stock was updated
     * after it, show the newer supplier data (read-only, nothing is saved) and keep the check's date as history.
     */
    private function withNewerSupplierStock(OrderItem $item, array $check): array
    {
        if ($check === [] || empty($check['supplier_id'])) {
            return $check;
        }
        $item->loadMissing(['integrationProduct.source.supplier', 'supplierProduct.supplier', 'product.purchasePriceSources.supplier',
            'product.integrationProducts.source.supplier.latestChannelTransition', 'product.supplierProducts.supplier.latestChannelTransition']);
        if ($item->product?->manual_stock_management) {
            return $check;
        }
        $live = $this->resolveCurrentSource($item);
        $liveAt = $live['stock_updated_at'] ?? null;
        $savedAt = $check['source_updated_at'] ?? $item->current_availability_checked_at;
        if (! $liveAt || (int) ($live['supplier_id'] ?? 0) !== (int) $check['supplier_id']
            || ($savedAt && ! Carbon::parse($liveAt)->gt(Carbon::parse($savedAt)))) {
            return $check;
        }
        if (! $this->sameStockRow($item, $check, $live)) {
            // Newer data exists, but not provably for the row that was checked: keep the check, say so.
            return $check + ['newer_unconfirmed_row' => true, 'newer_source_updated_at' => Carbon::parse($liveAt)->toIso8601String()];
        }

        return array_replace($check, [
            'source_label' => $live['source_label'] ?? $check['source_label'] ?? null,
            'stock_quantity' => $live['stock_quantity'] ?? null,
            'stock_label' => $live['stock_label'] ?? null,
            'is_available' => $live['is_available'] ?? null,
            'source_updated_at' => Carbon::parse($liveAt)->toIso8601String(),
            'checked_source_updated_at' => $check['source_updated_at'] ?? null,
            'newer_than_check' => true,
        ]);
    }

    /**
     * The newer data must be for the same row and channel the check was made on: same channel and offer id
     * when the check recorded them; for older checks without them, only the offer the order line itself is bound to.
     */
    private function sameStockRow(OrderItem $item, array $check, array $live): bool
    {
        $channel = $live['channel'] ?? null;
        $key = match ($channel) {
            'legacy' => 'supplier_product_id',
            'integration' => 'integration_product_id',
            default => null,
        };
        if (! $key || empty($live[$key])) {
            return false;
        }
        if (array_key_exists('channel', $check) || array_key_exists($key, $check)) {
            return ($check['channel'] ?? null) === $channel && (int) ($check[$key] ?? 0) === (int) $live[$key];
        }

        return ($check['stock_source'] ?? null) === null
            && (int) ($channel === 'legacy' ? $item->supplier_product_id : $item->integration_product_id) === (int) $live[$key];
    }

    /** Keep the captured purchasing source and price; own availability comes from the exact 1C link. */
    private function withOneCStock(OrderItem $item, array $context): array
    {
        $item->loadMissing('product.integrationProducts.source.supplier');
        $links = collect($item->product?->integrationProducts)->filter(fn ($link): bool => $link->source?->code === 'onec'
            && $link->source->is_active && $link->match_status === 'matched');
        if ($links->isEmpty()) {
            return $context;
        }
        $link = $links->first();
        // An explicitly chosen external supplier still has its own availability.
        if (filled($context['supplier_id'] ?? null) && (int) $context['supplier_id'] !== (int) $link->source->supplier_id) {
            return $context;
        }
        if ($links->count() !== 1 || str_contains($link->external_id, '#')) {
            return array_replace($context, ['stock_source' => 'onec', 'stock_source_label' => '1С',
                'stock_supplier_id' => $link->source->supplier_id, 'stock_quantity' => null, 'stock_updated_at' => null,
                'source_updated_at' => null, 'stock_label' => 'Привязка 1С неоднозначна · уточнить', 'is_available' => null]);
        }
        $stock = OneCItem::where('ref_key', strtolower($link->external_id))->first();
        $fresh = OneCStock::fresh($stock);
        $quantity = $fresh ? OneCStock::free($stock) : ($link->stock_quantity !== null && $link->hasFreshStock() ? (float) $link->stock_quantity : null);
        $at = $fresh ? $stock->stock_synced_at : $link->stock_confirmed_at;
        if ($quantity === null) {
            $at = collect([$stock?->stock_synced_at, $link->stock_confirmed_at])->filter()
                ->sortByDesc(fn ($value) => $value->getTimestamp())->first();
        }

        return array_replace($context, [
            'stock_source' => 'onec', 'stock_source_label' => '1С, склад Основной',
            'stock_supplier_id' => $link->source->supplier_id,
            'stock_quantity' => $quantity, 'stock_updated_at' => $at, 'source_updated_at' => $at?->toIso8601String(),
            'stock_label' => $quantity === null ? 'Остаток 1С устарел · требуется обновление'
                : ($quantity > 0 ? $this->stockQuantity($quantity).' шт. · 1С, склад Основной' : 'Сейчас нет в наличии · 1С'),
            'is_available' => $quantity === null ? null : $quantity > 0,
        ]);
    }

    private function stockQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ' '), '0'), '.');
    }

    private function legacyOfferAvailable(SupplierProduct $offer): bool
    {
        return $offer->hasFreshPositiveStock();
    }
}
