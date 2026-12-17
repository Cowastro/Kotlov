<?php

namespace App\Models;

use App\Services\Orders\OrderItemSupplyContextResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

class OrderItem extends Model
{
    private bool $publicProductResolved = false;

    private ?Product $publicProductCache = null;

    public const FULFILLMENT_ROUTES = [
        'clarifying' => 'Источник уточняется',
        'own_stock' => 'Наш склад',
        'supplier_purchase' => 'Закупить у поставщика',
        'direct_supplier' => 'Передать поставщику напрямую',
    ];

    public const FULFILLMENT_AVAILABILITY_STATUSES = [
        'awaiting_supply' => 'Ожидаем поступление',
        'partial' => 'Доступно частично',
        'clarifying' => 'Уточняем наличие и срок',
        'available' => 'Наличие подтверждено',
        'reserved' => 'Зарезервировано',
        'ordered' => 'Заказано у поставщика',
        'unavailable' => 'Нет в наличии',
    ];

    /** @var array<string, mixed>|null */
    private ?array $supplyContextCache = null;

    protected $fillable = [
        'fulfillment_available_quantity', 'fulfillment_reservation_requested_at', 'fulfillment_expected_date',
        'order_id', 'product_id',
        'product_name', 'product_sku',
        'price', 'quantity', 'total',
        'pricing_type', 'price_tax_mode', 'integration_product_id', 'supplier_product_id', 'warehouse_stock_id',
        'b2b_base_price', 'b2b_price_level_id', 'b2b_price_level_code',
        'b2b_price_level_name', 'b2b_discount_percent', 'b2b_priced_at',
        'supply_status', 'supply_route_label', 'supply_supplier_id',
        'supply_integration_source_id', 'supply_channel', 'supply_supplier_name',
        'supply_supplier_contact', 'supply_source_label', 'supply_warehouse_name',
        'supply_delivery_days', 'supply_purchase_price',
        'supply_price_tax_mode', 'supply_vat_rate', 'supply_stock_quantity',
        'supply_is_available', 'supply_candidate_count', 'supply_captured_at',
        'current_availability', 'current_availability_checked_at', 'current_availability_checked_by',
        'fulfillment_route', 'fulfillment_supplier_id', 'fulfillment_supplier_name',
        'fulfillment_supplier_contact', 'fulfillment_purchase_price', 'fulfillment_confirmed_by',
        'fulfillment_availability_status', 'fulfillment_confirmed_at', 'fulfillment_note',
    ];

    protected $casts = [
        'fulfillment_available_quantity' => 'decimal:3',
        'fulfillment_reservation_requested_at' => 'datetime',
        'fulfillment_expected_date' => 'date',
        'price' => 'decimal:2',
        'total' => 'decimal:2',
        'b2b_base_price' => 'decimal:2',
        'b2b_price_level_id' => 'integer',
        'b2b_discount_percent' => 'decimal:2',
        'b2b_priced_at' => 'datetime',
        'supply_purchase_price' => 'decimal:2',
        'supply_vat_rate' => 'decimal:2',
        'supply_stock_quantity' => 'decimal:3',
        'supply_is_available' => 'boolean',
        'supply_candidate_count' => 'integer',
        'supply_captured_at' => 'datetime',
        'current_availability' => 'array',
        'current_availability_checked_at' => 'datetime',
        'fulfillment_confirmed_at' => 'datetime',
        'fulfillment_purchase_price' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saving(function (OrderItem $item): void {
            $item->quantity = max(1, (int) $item->quantity);
            $item->price = round(max(0, (float) $item->price), 2);
            $item->total = round((float) $item->price * $item->quantity, 2);
        });

        static::creating(function (OrderItem $item): void {
            if ($item->supply_captured_at || ! Schema::hasColumn('order_items', 'supply_captured_at')) {
                return;
            }

            self::captureSupplySnapshot($item);
        });

        static::updating(function (OrderItem $item): void {
            if (! $item->isDirty('product_id') || ! Schema::hasColumn('order_items', 'supply_captured_at')) {
                return;
            }

            // The order editor can replace the product and explicitly select a
            // supplier for the new line in the same save. Preserve that new
            // routing choice while still invalidating the old confirmation.
            $hasReplacementRouting = $item->isDirty('fulfillment_supplier_id')
                || $item->isDirty('fulfillment_route');
            $replacementRoute = $hasReplacementRouting ? $item->fulfillment_route : null;
            $replacementSupplierId = $hasReplacementRouting ? $item->fulfillment_supplier_id : null;
            $replacementSupplierName = $hasReplacementRouting ? $item->fulfillment_supplier_name : null;
            $replacementSupplierContact = $hasReplacementRouting ? $item->fulfillment_supplier_contact : null;

            // A fulfillment decision and supplier snapshot belong to the old
            // product. Never carry them over when a manager replaces a line.
            $item->forceFill([
                'integration_product_id' => null,
                'supplier_product_id' => null,
                'supply_captured_at' => null,
                'fulfillment_route' => $replacementRoute,
                'fulfillment_supplier_id' => $replacementSupplierId,
                'fulfillment_supplier_name' => $replacementSupplierName,
                'fulfillment_supplier_contact' => $replacementSupplierContact,
                'fulfillment_purchase_price' => null,
                'fulfillment_availability_status' => null,
                'fulfillment_confirmed_by' => null,
                'fulfillment_confirmed_at' => null,
                'fulfillment_note' => null,
                'fulfillment_available_quantity' => null,
                'fulfillment_reservation_requested_at' => null,
                'fulfillment_expected_date' => null,
            ]);
            $item->unsetRelation('product');
            $item->unsetRelation('integrationProduct');
            $item->unsetRelation('supplierProduct');

            self::captureSupplySnapshot($item);
        });
    }

    private static function captureSupplySnapshot(OrderItem $item): void
    {
        $context = app(OrderItemSupplyContextResolver::class)->resolve($item);

        if ($item->product?->manual_stock_management) {
            $context['is_available'] = $item->product->effectiveAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK;
            $context['stock_quantity'] = $context['is_available'] ? $item->product->stock_qty : null;
        }

        $item->forceFill([
            'supply_status' => $context['status'],
            'supply_route_label' => $context['route_label'],
            'supply_supplier_id' => $context['supplier_id'],
            'supply_integration_source_id' => $context['integration_source_id'],
            'supply_channel' => $context['channel'],
            'supply_supplier_name' => $context['supplier_name'],
            'supply_supplier_contact' => $context['supplier_contact'],
            'supply_source_label' => $context['source_label'],
            'supply_purchase_price' => $context['wholesale_price'],
            'supply_price_tax_mode' => $context['price_tax_mode'],
            'supply_vat_rate' => $context['vat_rate'],
            'supply_stock_quantity' => $context['stock_quantity'],
            'supply_is_available' => $context['is_available'],
            'supply_candidate_count' => $context['candidate_count'],
            'supply_captured_at' => now(),
        ]);
    }

    /** A stale legacy balance did not prove absence when the order was created. */
    public function supplyAvailabilityForDisplay(): ?bool
    {
        return $this->supply_channel === 'legacy' && $this->supply_is_available === false && (float) $this->supply_stock_quantity > 0
            ? null : $this->supply_is_available;
    }

    /** Historical check presentation, without altering its audit snapshot. */
    public function currentAvailabilityForDisplay(): array
    {
        return app(OrderItemSupplyContextResolver::class)->currentAvailabilityForDisplay($this);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function integrationProduct(): BelongsTo
    {
        return $this->belongsTo(IntegrationProduct::class);
    }

    public function supplierProduct(): BelongsTo
    {
        return $this->belongsTo(SupplierProduct::class);
    }

    public function warehouseStock(): BelongsTo
    {
        return $this->belongsTo(ProductWarehouseStock::class);
    }

    public function fulfillmentSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'fulfillment_supplier_id');
    }

    public function supplySupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supply_supplier_id');
    }

    public function fulfillmentConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fulfillment_confirmed_by');
    }

    public function currentAvailabilityCheckedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'current_availability_checked_by');
    }

    public function fulfillmentHistory(): HasMany
    {
        return $this->hasMany(OrderItemFulfillmentHistory::class)->latest();
    }

    public function supplierOrderRequestItem(): HasOne
    {
        return $this->hasOne(SupplierOrderRequestItem::class);
    }

    public function fulfillmentRouteLabel(): ?string
    {
        return $this->fulfillment_route
            ? (self::FULFILLMENT_ROUTES[$this->fulfillment_route] ?? $this->fulfillment_route)
            : null;
    }

    public function isOrderedFromSupplier(): bool
    {
        return $this->fulfillment_confirmed_at !== null
            && $this->fulfillment_supplier_id
            && in_array($this->fulfillment_route, ['supplier_purchase', 'direct_supplier'], true)
            && $this->fulfillment_availability_status === 'ordered';
    }

    public function fulfillmentAvailabilityLabel(): ?string
    {
        return $this->fulfillment_availability_status
            ? (self::FULFILLMENT_AVAILABILITY_STATUSES[$this->fulfillment_availability_status] ?? $this->fulfillment_availability_status)
            : null;
    }

    /** Customer-safe summary: imported free stock is not a physical reservation. */
    public function customerFulfillmentLabel(?string $orderStatus = null): string
    {
        $quantity = (int) $this->quantity;
        if (in_array($orderStatus, ['shipped', 'delivered'], true)) {
            return $orderStatus === 'delivered' ? 'Получено: '.$quantity.' шт.' : 'Передано в доставку / на выдачу: '.$quantity.' шт.';
        }
        $available = min($quantity, max(0, (float) ($this->fulfillment_available_quantity ?? 0)));
        $status = $this->fulfillment_availability_status;
        $label = match ($status) {
            'reserved' => 'Зарезервировано: '.$quantity.' шт.',
            'available' => $this->fulfillment_reservation_requested_at ? 'При проверке доступно: '.$quantity.' шт. Резерв оформляется.' : 'Наличие подтверждено',
            'partial' => 'При проверке доступно: '.$available.' из '.$quantity.' шт. Ожидаем: '.($quantity - $available).' шт.',
            'awaiting_supply', 'ordered' => 'Ожидаем поступление: '.$quantity.' шт.',
            'unavailable' => 'Пока недоступно. Менеджер согласует дальнейшие действия.',
            default => 'Уточняем наличие и срок: '.$quantity.' шт.',
        };
        if (in_array($status, ['partial', 'awaiting_supply', 'ordered', 'clarifying'], true)) {
            $label .= $this->fulfillment_expected_date && ! $this->fulfillment_expected_date->lt(today()) ? ' Ориентировочно '.$this->fulfillment_expected_date->format('d.m.Y').'.' : ' Срок уточняется.';
        }

        return $label;
    }

    /** @return array<string, mixed> */
    public function supplyContext(): array
    {
        return $this->supplyContextCache ??= app(OrderItemSupplyContextResolver::class)->resolve($this);
    }

    public function adminAnchor(): string
    {
        return 'order-item-'.$this->getKey();
    }

    public function currentSupplyContact(): ?string
    {
        $supplier = $this->fulfillmentSupplier ?: $this->supplySupplier;
        $current = $supplier?->contactSummary();

        return filled($current)
            ? $current
            : ($this->fulfillment_supplier_contact
                ?: data_get($this->current_availability, 'supplier_contact')
                ?: $this->supply_supplier_contact);
    }

    public function publicProductUrl(bool $adminPreview = true): ?string
    {
        if (! $this->publicProductResolved) {
            $this->publicProductCache = $this->product;

            if (! $this->publicProductCache && filled($this->product_sku)) {
                $this->publicProductCache = Product::query()
                    ->with('category')
                    ->where('sku', $this->product_sku)
                    ->first();
            }

            $this->publicProductResolved = true;
        }

        $product = $this->publicProductCache;

        if (! $product?->category || blank($product->slug)) {
            return null;
        }

        $url = url('/'.$product->category->slug.'/'.$product->slug);

        return $adminPreview && (! $product->is_active || $product->is_archived)
            ? $url.'?admin-preview=1'
            : $url;
    }
}
