<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OneCItem;
use App\Models\Product;
use App\Services\Integrations\OneCBridge\OneCStock;

/** What of our own 1C warehouse may be sold on Ozon. Suppliers' stock never counts. */
class OzonStock
{
    public function __construct(private readonly OzonHolds $holds) {}

    /**
     * @param  array<string, mixed>  $entry
     * @param  int  $ozonReserved  sold on Ozon and not shipped yet: 1C may not know about these orders
     * @return array{stock: int, reason: string, ozon_held: int, site_held: int}
     */
    public function available(string $offerId, array $entry, int $ozonReserved = 0): array
    {
        $productId = Product::query()->where('slug', (string) ($entry['slug'] ?? ''))->value('id');
        $items = $productId ? OneCItem::query()->where('product_id', $productId)->where('is_folder', false)->where('deletion_mark', false)->get() : collect();
        $held = [
            'ozon_held' => $this->holds->ozon($offerId, max(0, $ozonReserved), $items->min('stock_synced_at')),
            'site_held' => $productId ? $this->holds->site((int) $productId) : 0,
        ];
        if ($items->isEmpty()) {
            return ['stock' => 0, 'reason' => 'no_1c_item'] + $held;
        }
        if ($items->contains(fn (OneCItem $item): bool => (bool) $item->link_conflict)) {
            return ['stock' => 0, 'reason' => 'link_conflict'] + $held;
        }
        $oldest = now()->subHours((int) config('services.ozon.stock_max_age_hours', 18));
        if ($items->contains(fn (OneCItem $item): bool => $item->stock_synced_at === null || $item->stock_synced_at->lt($oldest))) {
            return ['stock' => 0, 'reason' => 'stale'] + $held;
        }
        $free = (int) floor($items->sum(fn (OneCItem $item): float => OneCStock::free($item)) + 0.0001) - array_sum($held);
        $limit = (int) ($entry['stock_limit'] ?? 0);

        return ['stock' => max(0, min($free, $limit)), 'reason' => $free > $limit ? 'limited' : 'ok'] + $held;
    }
}
