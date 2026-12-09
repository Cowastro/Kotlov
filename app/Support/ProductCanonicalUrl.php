<?php

namespace App\Support;

use App\Models\Product;

final class ProductCanonicalUrl
{
    public const BASE = 'https://kotlov.by';

    public static function path(Product $product): ?string
    {
        $product->loadMissing('category');

        return filled($product->category?->slug) && filled($product->slug)
            ? '/'.$product->category->slug.'/'.$product->slug
            : null;
    }

    /** A public catalog link, never an admin preview or an offer publication. */
    public static function publicUrl(Product $product): ?string
    {
        $seen = [];
        while ($product->merged_into_product_id) {
            if (isset($seen[$product->id])) {
                return null;
            }
            $seen[$product->id] = true;
            $product = Product::find($product->merged_into_product_id);
            if (! $product) {
                return null;
            }
        }

        // Archived products remain public in ProductController.
        if (! $product->is_active && ! $product->is_archived) {
            return null;
        }

        $path = self::path($product);

        return $path ? self::BASE.$path : null;
    }
}
