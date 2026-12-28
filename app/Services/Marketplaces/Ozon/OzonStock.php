<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OneCItem;
use App\Models\Product;
use App\Services\Integrations\OneCBridge\OneCStock;

/** What of our own 1C warehouse may be sold on Ozon. Suppliers' stock never counts. */
class OzonStock
{
    /**
     * @param  array<string, mixed>  $entry
     * @param  int  $ozonReserved  sold on Ozon and not shipped yet: 1C may not know about these orders
     * @return array{stock: int, reason: string}
     */
    public function available(array $entry, int $ozonReserved = 0): array
    {
        $productId = Product::query()->where('slug', (string) ($entry['slug'] ?? ''))->value('id');
        $items = $productId ? OneCItem::query()->where('product_id', $productId)->where('is_folder', false)->where('deletion_mark', false)->get() : collect();
        if ($items->isEmpty()) {
            return ['stock' => 0, 'reason' => 'no_1c_item'];
        }
        if ($items->contains(fn (OneCItem $item): bool => (bool) $item->link_conflict)) {
            return ['stock' => 0, 'reason' => 'link_conflict'];
        }
        $oldest = now()->subHours((int) config('services.ozon.stock_max_age_hours', 18));
        if ($items->contains(fn (OneCItem $item): bool => $item->stock_synced_at === null || $item->stock_synced_at->lt($oldest))) {
            return ['stock' => 0, 'reason' => 'stale'];
        }
        $free = (int) floor($items->sum(fn (OneCItem $item): float => OneCStock::free($item)) + 0.0001) - max(0, $ozonReserved);
        $limit = (int) ($entry['stock_limit'] ?? 0);

        return ['stock' => max(0, min($free, $limit)), 'reason' => $free > $limit ? 'limited' : 'ok'];
    }
}
