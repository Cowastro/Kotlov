<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierProduct extends Model
{
    public const STALE_AFTER_HOURS = 24;

    public const STOCK_STATUS_ALWAYS_AVAILABLE = 'always_available';

    public const STOCK_STATUS_MISSING_FROM_FEED = 'missing_from_feed';

    /** Written by file syncs (Чистый берег) for a row that left the supplier's file: the 0 is not the supplier's number. */
    public const STOCK_TEXT_MISSING_FROM_FILE = 'Нет в файле поставщика';

    protected $fillable = [
        'supplier_id',
        'supplier_sync_id',
        'product_id',
        'product_sku',
        'supplier_article',
        'supplier_catalog_code',
        'fulfillment_details',
        'supplier_article_normalized',
        'supplier_article_compact',
        'supplier_name',
        'source_url',
        'source_wp_id',
        'price',
        'currency',
        'currency_rate',
        'price_byn',
        'in_stock',
        'stock_quantity',
        'stock_status',
        'stock_text',
        'warehouse_name',
        'delivery_days',
        'last_stock_synced_at',
        'match_status',
        'match_confidence',
        'b2b_excluded',
        'b2b_exclusion_reason',
        'raw',
        'last_synced_at',
    ];

    protected $casts = [
        'fulfillment_details' => 'array',
        'price' => 'decimal:2',
        'currency_rate' => 'float',
        'price_byn' => 'decimal:2',
        'in_stock' => 'boolean',
        'stock_quantity' => 'integer',
        'delivery_days' => 'integer',
        'b2b_excluded' => 'boolean',
        'raw' => 'array',
        'last_synced_at' => 'datetime',
        'last_stock_synced_at' => 'datetime',
    ];

    /** Informational warehouse breakdown; never used to sum availability again. */
    public function warehouseLines(): array
    {
        return collect($this->fulfillment_details['warehouses'] ?? [])->map(function (array $warehouse): string {
            $value = $warehouse['quantity'] !== null
                ? $warehouse['quantity'].' '.($this->fulfillment_details['unit'] ?? 'шт.')
                : $warehouse['text'];

            return $warehouse['name'].': '.$value;
        })->all();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function supplierSync(): BelongsTo
    {
        return $this->belongsTo(SupplierSync::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeForSupplierIds(Builder $query, iterable $supplierIds): Builder
    {
        return $query->whereIn('supplier_id', collect($supplierIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values());
    }

    public function scopeStale(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $staleBefore = ($now ?? now())->copy()->subHours(self::STALE_AFTER_HOURS);

        return $query->where(fn (Builder $query): Builder => $query
            ->whereNull('last_synced_at')
            ->orWhere('last_synced_at', '<', $staleBefore));
    }

    public function scopeNeedsAttention(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $staleBefore = ($now ?? now())->copy()->subHours(self::STALE_AFTER_HOURS);

        return $query->where(fn (Builder $query): Builder => $query
            ->whereNull('product_id')
            ->orWhereNull('price_byn')
            ->orWhere('price_byn', '<=', 0)
            ->orWhereNull('last_synced_at')
            ->orWhere('last_synced_at', '<', $staleBefore));
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->where('in_stock', true)
            ->orWhere('stock_quantity', '>', 0));
    }

    public function hasFreshPositiveStock(?CarbonInterface $now = null): bool
    {
        return (float) $this->stock_quantity > 0 && $this->hasFreshStockQuantity($now);
    }

    public function hasFreshStockQuantity(?CarbonInterface $now = null): bool
    {
        $confirmedAt = $this->last_stock_synced_at
            ?? $this->last_synced_at
            ?? $this->updated_at;

        return $this->stock_quantity !== null
            && $confirmedAt !== null
            && $confirmedAt->gte(($now ?? now())->copy()->subHours(self::STALE_AFTER_HOURS));
    }

    /**
     * The exact «Свободно» and unit a file sync wrote into stock_text («…: 0.5 тыс шт»), when the integer
     * stock_quantity cannot hold it. Null when the text has no such number or it equals the stored quantity.
     *
     * @return array{quantity: float, unit: string}|null
     */
    public function exactFileStock(): ?array
    {
        // Only the file sync's own wording: other suppliers' texts («…: 3 дня») are not quantities.
        if (! preg_match('/^На складе [^:]+:\s*(\d+(?:[.,]\d+)?)\s*(\S.*)?$/u', (string) $this->stock_text, $m)) {
            return null;
        }
        $quantity = (float) str_replace(',', '.', $m[1]);
        $unit = trim($m[2] ?? '');
        $plainUnit = $unit === '' || in_array(mb_strtolower(rtrim($unit, '.')), ['шт', 'штук'], true);
        if ($this->stock_quantity !== null && abs($quantity - (float) $this->stock_quantity) < 0.0005 && $plainUnit) {
            return null;
        }

        return ['quantity' => $quantity, 'unit' => $plainUnit ? 'шт.' : $unit];
    }

    public function isMissingFromFeed(): bool
    {
        return $this->stock_status === self::STOCK_STATUS_MISSING_FROM_FEED || $this->stock_text === self::STOCK_TEXT_MISSING_FROM_FILE;
    }

    public function confirmsAvailability(?CarbonInterface $now = null): bool
    {
        if ($this->in_stock && $this->stock_status === self::STOCK_STATUS_ALWAYS_AVAILABLE) {
            return true;
        }

        return $this->hasFreshPositiveStock($now);
    }
}
