<?php

namespace App\Services\Orders;

use App\Models\IntegrationProduct;
use App\Models\OneCItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCStock;
use App\Services\StaffCatalogWorkspace;
use App\Services\Suppliers\SupplierOrderRules;
use Illuminate\Auth\Access\AuthorizationException;

/** Task 6, phase 1: exact ordered model, existing suppliers, current read-only evidence. */
final class OrderItemRecommendation
{
    private const EXACT = ['manual', 'manual_search', 'manual_user_confirmed', 'manual_price_list', 'manual_onec_catalog', 'onec_bridge', 'sku', 'exact_sku', 'manufacturer_sku', 'supplier_article', 'exact_article', 'created_from_offer'];

    public function allowed(?User $actor, Order $order): bool
    {
        return $actor && StaffCatalogWorkspace::canViewProcurement($actor) && app(OrderManagerAccess::class)->allows($actor, $order);
    }

    public function preview(int $itemId, User $actor): array
    {
        $actor = $actor->fresh();
        if (! $actor?->is_active || ! StaffCatalogWorkspace::canViewProcurement($actor)) {
            throw new AuthorizationException;
        }
        $item = OrderItem::with('order')->findOrFail($itemId);
        if (! $this->allowed($actor, $item->order)) {
            throw new AuthorizationException;
        }
        $result = ['item_id' => $item->id, 'quantity' => $item->quantity, 'model' => $item->product_name, 'sku' => $item->product_sku, 'offers' => [], 'recommended' => null, 'alternative' => null, 'excluded' => [], 'question' => null, 'client_draft' => null, 'external' => ['status' => 'not_requested', 'results' => []], 'checked_at' => now()->toIso8601String()];
        $product = $item->product()->first();
        if (! $product || ! $product->is_active || $product->is_archived || ! $item->product_sku || $item->product_sku !== $product->sku) {
            $result['question'] = 'Какой точный артикул и модификация подтверждены клиентом? Карточка позиции не даёт однозначной связи.';

            return $result;
        }
        $qty = (float) $item->quantity;
        if (! is_finite($qty) || $qty <= 0) {
            $result['question'] = 'Какое количество этой позиции подтвердил клиент?';

            return $result;
        }
        $result['model'] = $product->name;
        $result['unit'] = $product->unit ?: 'шт.';
        if ($question = $this->requirements($item, $product)) {
            $result['question'] = $question;

            return $result;
        }
        // B2bAnalogs is deliberately not called: +/-30% is not evidence for replacing an exact model.
        foreach ($product->analogProducts()->limit(8)->get() as $other) {
            $result['excluded'][] = ['model' => $other->name, 'reason' => 'Другая модель/модификация: разрешение клиента и подтверждение совместимости отсутствуют. Цена не является основанием замены.'];
        }
        foreach ($product->operationalIntegrationProducts() as $offer) {
            $supplier = $offer->source->supplier;
            if (! $this->verified($offer->match_status, $offer->match_method) || ! filled($offer->external_sku)) {
                $result['excluded'][] = ['model' => $supplier->name, 'reason' => 'Нет проверенной привязки артикула; совпадение названия не используется.'];

                continue;
            }
            $probe = $this->probe($item, $offer, null);
            $context = app(OrderItemSupplyContextResolver::class)->resolveCurrent($probe);
            $own = $offer->source->code === 'onec';
            $stockAt = $offer->stock_confirmed_at;
            $fresh = $offer->hasFreshStock() && $stockAt && ! $stockAt->isFuture();
            $quantity = $fresh ? (float) $offer->stock_quantity : null;
            $costAt = $offer->last_offer_seen_at;
            $cost = $costAt && ! $costAt->isFuture() && $costAt->gte(now()->subDay()) && in_array($offer->price_tax_mode, ['inclusive', 'exclusive'], true) && $offer->effectivePriceCurrency() === 'BYN' && $offer->source->b2bPriceRole() === 'purchase'
                ? $offer->normalizedPriceByn() : null;
            if ($own) {
                $links = $product->integrationProducts()->where('match_status', 'matched')->whereHas('source', fn ($q) => $q->where('code', 'onec')->where('is_active', true))->get();
                $one = $links->count() === 1 && ! str_contains($offer->external_id, '#') ? OneCItem::where('ref_key', strtolower($offer->external_id))->where('deletion_mark', false)->where('is_folder', false)->where(fn ($q) => $q->whereNull('product_id')->orWhere('product_id', $product->id))->first() : null;
                $fresh = OneCStock::fresh($one) && ! $one->stock_synced_at->isFuture();
                $quantity = $fresh ? OneCStock::free($one) : null;
                $stockAt = $one?->stock_synced_at;
                $cost = $one?->cost_date && $one->cost_date->gte(today()->subDay()) && ! $one->cost_date->isFuture() ? $one->cost_gross : null;
                $costAt = $one?->cost_date;
            }
            $result['offers'][] = $this->row($item, $supplier, $own, $quantity, $fresh, $stockAt, $cost, $costAt, $context['source_label'] ?? $offer->source->name, '/admin/integration-sources/'.$offer->source->id.'/edit', $offer->external_sku, null, '');
        }
        foreach ($product->operationalSupplierProducts() as $offer) {
            if (! $this->verified($offer->match_status, $offer->match_confidence) || $offer->product_sku !== $product->sku || ! filled($offer->supplier_article)) {
                $result['excluded'][] = ['model' => $offer->supplier->name, 'reason' => 'Нет проверенной связи точного артикула; автоматическое совпадение названия исключено.'];

                continue;
            }
            $context = app(OrderItemSupplyContextResolver::class)->resolveCurrent($this->probe($item, null, $offer));
            $at = $offer->last_stock_synced_at; // updated_at or a price update alone never confirms stock.
            $fresh = $at && ! $at->isFuture() && $at->gte(now()->subHours(SupplierProduct::STALE_AFTER_HOURS)) && $offer->hasFreshStockQuantity() && $context['is_available'] !== null;
            $costAt = $offer->last_synced_at;
            // Legacy price tax basis is unknown in the existing resolver: show no comparable cost.
            $cost = null;
            $result['offers'][] = $this->row($item, $offer->supplier, false, $fresh ? (float) $offer->stock_quantity : null, $fresh, $at, $cost, $costAt, $context['source_label'], '/admin/suppliers/'.$offer->supplier_id.'?relation=0', $offer->supplier_article, $fresh ? $offer->delivery_days : null, SupplierOrderRules::warning(SupplierOrderRules::fromOffer($offer), $qty));
        }
        // A manager's explicit current confirmation is separate from a price-list stock indication.
        $supplier = $item->fulfillmentSupplier;
        $at = $item->fulfillment_confirmed_at;
        if ($supplier?->is_active && $item->fulfillment_route === 'supplier_purchase' && $at) {
            $fresh = ! $at->isFuture() && $at->gte(now()->subDay()) && $item->fulfillmentConfirmedBy?->is_active && $item->fulfillmentConfirmedBy?->isManager();
            $available = in_array($item->fulfillment_availability_status, ['available', 'reserved'], true);
            $row = $this->row($item, $supplier, false, $fresh && $available && $item->fulfillment_available_quantity !== null ? (float) $item->fulfillment_available_quantity : null, $fresh, $at, null, $at, 'Подтверждение менеджера по этой позиции', '/admin/orders/'.$item->order_id, $product->sku, null, '');
            $row['evidence_type'] = 'Подтверждено менеджером';
            $row['expected_date'] = $fresh && $item->fulfillment_expected_date?->gte(today()) ? $item->fulfillment_expected_date->format('d.m.Y') : null;
            $result['offers'][] = $row;
        }
        $eligible = collect($result['offers'])->where('sufficient', true)->sortBy(fn ($r) => [$r['own'] ? 0 : 1, $r['purchase_price'] === null ? 1 : 0, $r['purchase_price'] ?? PHP_FLOAT_MAX, $r['supplier_id'], $r['source_url']])->unique('supplier_id')->values();
        $result['recommended'] = $eligible->get(0);
        $result['alternative'] = $eligible->get(1);
        if ($result['recommended']) {
            $result['recommended']['reason'] = $result['recommended']['own'] ? 'Точная модель; свежий свободный остаток нашего склада покрывает всё количество.' : 'Точная модель; подтверждённое количество покрывает позицию. Среди сопоставимых источников приоритет свежему известному условию закупки.';
            if ($result['alternative']) {
                $result['alternative']['reason'] = 'Другой активный поставщик той же точной модели с достаточным свежим количеством; запасной источник, не замена товара.';
            }
            $result['question'] = ($result['recommended']['delivery_days'] === null && ! $result['recommended']['own'] && ! $result['recommended']['expected_date']) ? 'Какой срок поставки этой точной модели подтвердил выбранный поставщик?' : null;
            $result['client_draft'] = 'По вашему заказу: '.$product->name.' ['.$product->sku.'] — '.$item->quantity.' '.($product->unit ?: 'шт.').'.'.((float) $item->price > 0 ? ' Цена товара по заказу — '.number_format((float) $item->price, 2, ',', ' ').' BYN за единицу.' : ' Цену уточнит менеджер.').' Дату и условия получения согласуем отдельно.';
        } else {
            $result['question'] = 'Кто из действующих поставщиков подтвердит наличие '.$item->quantity.' '.($product->unit ?: 'шт.').' именно '.$product->sku.' и срок поставки?';
            $result['external'] = app(OrderItemPublicSources::class)->search($product);
        }
        $result['limitations'] = ['Проверяется точная модель из заказа. Разрешение на аналог не предполагается.', 'Доставка, комплектующие и гарантия не придуманы; итоговая стоимость заказа и срок требуют отдельного подтверждения.', 'Никаких изменений заказа, резерва, закупки или отправки.'];

        return $result;
    }

    private function verified(?string $status, ?string $method): bool
    {
        return $status === 'matched' && in_array($method, self::EXACT, true);
    }

    private function probe(OrderItem $item, ?IntegrationProduct $integration, ?SupplierProduct $legacy): OrderItem
    {
        $probe = clone $item;
        $probe->supply_captured_at = null;
        $probe->integration_product_id = $integration?->id;
        $probe->supplier_product_id = $legacy?->id;
        $probe->setRelation('integrationProduct', $integration);
        $probe->setRelation('supplierProduct', $legacy);

        return $probe;
    }

    private function row(OrderItem $item, $supplier, bool $own, ?float $quantity, bool $fresh, $at, ?float $cost, $costAt, string $source, string $url, string $article, ?int $days, string $warning): array
    {
        $cost = $cost !== null && is_finite($cost) && $cost > 0 ? $cost : null;
        $quantity = $quantity !== null && is_finite($quantity) && $quantity >= 0 ? $quantity : null;
        $days = $days !== null && $days >= 0 ? $days : null;
        $margin = $cost !== null && (float) $item->price > 0 ? round(((float) $item->price - $cost) / (float) $item->price * 100, 2) : null;
        $enough = $fresh && $quantity !== null && $quantity >= (float) $item->quantity && $warning === '';
        if ($margin !== null && $margin < (float) config('shop.order_management.minimum_margin_percent', 10)) {
            $enough = false;
            $warning = 'Маржа ниже допустимого порога — требуется решение менеджера.';
        }

        return ['supplier_id' => $supplier->id, 'supplier' => $supplier->name, 'supplier_url' => '/admin/suppliers/'.$supplier->id, 'own' => $own, 'quantity' => $quantity, 'fresh' => $fresh, 'sufficient' => $enough, 'stock_at' => $at?->toIso8601String(), 'source' => $source, 'source_url' => $url, 'article' => $article, 'purchase_price' => $cost, 'price_at' => $costAt?->toIso8601String(), 'margin_percent' => $margin, 'delivery_days' => $days, 'expected_date' => null, 'evidence_type' => $own ? 'Свободно на складе 1С' : 'По свежим данным поставщика', 'warning' => $warning, 'reason' => null];
    }

    private function requirements(OrderItem $item, Product $product): ?string
    {
        $request = $item->product_name.' '.mb_substr((string) $item->order->comment, 0, 5000);
        $catalog = $product->name.' '.json_encode($product->specs, JSON_UNESCAPED_UNICODE);
        if (preg_match('/кот[её]л/iu', $catalog) && preg_match('/площад|м[²2]/iu', $request) && ! preg_match('/кВт|kW/iu', $request)) {
            return 'Какая требуемая мощность котла подтверждена проектом? Одной площади для проверки пригодности недостаточно.';
        }
        preg_match_all('/\b(?:DN|Ду|PN|D)\s*\d+(?:[.,]\d+)?|\b(?:PTFE|EPDM|NBR|FKM)\b|(?:двойного|одинарного)\s+действия|\d+(?:[.,]\d+)?\s*(?:°\s*[CcСс]|мм|кВт|kW)\b/iu', $request, $tokens);
        $normal = fn ($s) => mb_strtolower(preg_replace('/\s+/u', '', $s));
        preg_match_all('/\b(?:DN|Ду|PN|D)\s*\d+(?:[.,]\d+)?|\b(?:PTFE|EPDM|NBR|FKM)\b|(?:двойного|одинарного)\s+действия|\d+(?:[.,]\d+)?\s*(?:°\s*[CcСс]|мм|кВт|kW)\b/iu', $catalog, $catalogTokens);
        $confirmed = array_map($normal, $catalogTokens[0]);
        foreach (array_unique($tokens[0]) as $token) {
            if (! in_array($normal($token), $confirmed, true)) {
                return 'Подтвердите требование «'.$token.'» для модели '.$product->sku.': в карточке нет однозначного подтверждения.';
            }
        }

        return null;
    }
}
