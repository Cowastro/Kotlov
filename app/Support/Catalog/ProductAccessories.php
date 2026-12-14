<?php

namespace App\Support\Catalog;

use App\Models\Product;
use App\Models\ProductAccessory;
use Illuminate\Support\Collection;

final class ProductAccessories
{
    public static function forProduct(Product $product, bool $inverse = false): Collection
    {
        $relation = $inverse ? 'product' : 'accessory';

        return ProductAccessory::query()->where($inverse ? 'accessory_product_id' : 'product_id', $product->id)
            ->where('is_confirmed', true)->whereNotNull('confirmed_by')->whereNotNull('confirmed_at')->where('confirmed_at', '<=', now())
            ->whereHas($relation, fn ($q) => $q->where('is_active', true)->where('is_archived', false)->where('price', '>', 0)->where('requires_price_confirmation', false)
                ->whereHas('category', fn ($c) => $c->where('is_active', true)))
            ->with([$relation => fn ($q) => $q->with(['category', 'brand'])->withSupplierChannels()])->orderBy('kind')->orderBy('id')->get();
    }
}
